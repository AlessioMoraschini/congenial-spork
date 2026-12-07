<?php
/*
 * Plugin Name: Release Pulse
 * Description: Anonymous download counter with history (versions, origin, region), per-installation update counter, export, shortcodes and dashboard widget for desktop apps.
 * Version: 0.4.0
 * Requires PHP: 7.0
 * Author: AM-Design-Development
 * License: GPLv2 or later
 */

if (!defined('ABSPATH')) {
	exit;
}

const RP_DB_VERSION = '4';

// Admin links, one per line: "key = https://url/file.zip" (one file) or "key/ = https://url/folder/" (every file of the folder).
// Only these can be counted/redirected.
function rp_links() {
	$links = array('files' => array(), 'folders' => array());
	foreach (preg_split('/\R/', (string) get_option('rp_files', '')) as $line) {
		$parts = array_map('trim', explode('=', $line, 2));
		if (count($parts) !== 2 || !preg_match('#^https?://#i', $parts[1]) || !filter_var($parts[1], FILTER_VALIDATE_URL)) {
			continue;
		}
		$key = strtolower($parts[0]);
		if (preg_match('#^([a-z0-9_-]{1,40})/$#', $key, $m)) {
			$links['folders'][$m[1]] = rtrim($parts[1], '/') . '/';
		} elseif (preg_match('/^[a-z0-9_-]{1,40}$/', $key)) {
			$links['files'][$key] = $parts[1];
		}
	}
	return $links;
}

// Plain file names only (no paths). When the folder is on this server the file must exist, so random names are not counted.
function rp_folder_has_file($folderUrl, $file) {
	if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,119}$/', $file)) {
		return false;
	}
	$path = parse_url($folderUrl, PHP_URL_PATH);
	$root = isset($_SERVER['DOCUMENT_ROOT']) ? rtrim($_SERVER['DOCUMENT_ROOT'], '/\\') : '';
	$dir = ($root !== '' && $path) ? $root . $path : '';
	if (parse_url($folderUrl, PHP_URL_HOST) === parse_url(home_url(), PHP_URL_HOST) && $dir !== '' && is_dir($dir)) {
		return is_file($dir . $file);
	}
	return true;
}

function rp_table($name) {
	global $wpdb;
	return $wpdb->prefix . 'release_pulse_' . $name;
}

register_activation_hook(__FILE__, 'rp_install_schema');

// Plugin updated by upload (no activation): bring the tables to the current version.
add_action('plugins_loaded', function () {
	if (get_option('rp_db_version') !== RP_DB_VERSION) {
		rp_install_schema();
	}
});

function rp_install_schema() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$cs = $wpdb->get_charset_collate();
	dbDelta("CREATE TABLE " . rp_table('downloads') . " (
		file_key VARCHAR(191) NOT NULL,
		hits BIGINT UNSIGNED NOT NULL DEFAULT 0,
		PRIMARY KEY  (file_key)
	) $cs;");
	dbDelta("CREATE TABLE " . rp_table('installs') . " (
		install_id CHAR(36) NOT NULL,
		first_seen DATETIME NOT NULL,
		last_seen DATETIME NOT NULL,
		checks INT UNSIGNED NOT NULL DEFAULT 0,
		updates INT UNSIGNED NOT NULL DEFAULT 0,
		last_version VARCHAR(20) NOT NULL DEFAULT '',
		PRIMARY KEY  (install_id)
	) $cs;");
	// hourly aggregated download history: dims = md5 of the descriptive columns (short primary key)
	dbDelta("CREATE TABLE " . rp_table('hits') . " (
		hour_utc DATETIME NOT NULL,
		dims CHAR(32) NOT NULL,
		file_key VARCHAR(191) NOT NULL,
		tz VARCHAR(64) NOT NULL DEFAULT '',
		lang VARCHAR(16) NOT NULL DEFAULT '',
		os VARCHAR(16) NOT NULL DEFAULT '',
		browser VARCHAR(16) NOT NULL DEFAULT '',
		ref VARCHAR(100) NOT NULL DEFAULT '',
		region VARCHAR(64) NOT NULL DEFAULT '',
		hits INT UNSIGNED NOT NULL DEFAULT 0,
		PRIMARY KEY  (hour_utc,dims)
	) $cs;");
	update_option('rp_db_version', RP_DB_VERSION);
}

add_action('rest_api_init', function () {
	register_rest_route('release-pulse/v1', '/dl/(?P<key>[a-z0-9_-]{1,40})', array(
		'methods' => 'GET', 'callback' => 'rp_download', 'permission_callback' => '__return_true'));
	register_rest_route('release-pulse/v1', '/downloads', array(
		'methods' => 'GET', 'callback' => 'rp_downloads', 'permission_callback' => '__return_true'));
	register_rest_route('release-pulse/v1', '/ping', array(
		'methods' => 'POST', 'callback' => 'rp_ping', 'permission_callback' => '__return_true'));
});

// Counts one download (GET only, no bots) and redirects to the real file.
// One file: /dl/<key>. Folder: /dl/<key>?f=<file name>, counted as "<key>/<file name>".
function rp_download(WP_REST_Request $request) {
	$links = rp_links();
	$key = strtolower($request['key']);
	$file = (string) $request->get_param('f');
	$target = null;
	$counterKey = $key;
	if ($file === '' && isset($links['files'][$key])) {
		$target = $links['files'][$key];
	} elseif ($file !== '' && isset($links['folders'][$key]) && rp_folder_has_file($links['folders'][$key], $file)) {
		$target = $links['folders'][$key] . rawurlencode($file);
		$counterKey = $key . '/' . $file;
	}
	if ($target === null) {
		$response = new WP_REST_Response(array('code' => 'rp_not_found', 'message' => 'Unknown file'), 404);
		$response->header('Cache-Control', 'no-store');
		return $response;
	}
	$ua = isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '';
	$isGet = isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'GET';
	if ($isGet && rp_is_bot($ua)) {
		rp_bump_filtered('bots');
	} elseif ($isGet && rp_is_duplicate($counterKey, $ua)) {
		rp_bump_filtered('dups');
	} elseif ($isGet) {
		global $wpdb;
		$wpdb->query($wpdb->prepare(
			"INSERT INTO " . rp_table('downloads') . " (file_key, hits) VALUES (%s, 1) ON DUPLICATE KEY UPDATE hits = hits + 1",
			$counterKey));
		rp_record_hit($counterKey, $request, $ua);
	}
	$response = new WP_REST_Response(null, 302);
	$response->header('Location', $target);
	$response->header('Cache-Control', 'no-store');
	return $response;
}

// One hourly aggregated row per combination: no IP, no cookie, nothing that identifies a person.
// tz, lang and ref (referrer host) are sent by the download page; lang falls back to Accept-Language.
function rp_record_hit($fileKey, WP_REST_Request $request, $ua) {
	global $wpdb;
	$tz = (string) $request->get_param('tz');
	$tz = (strlen($tz) <= 64 && preg_match('#^[A-Za-z_]+(/[A-Za-z0-9_+-]+){0,2}$#', $tz)) ? $tz : '';
	$lang = (string) $request->get_param('lang');
	if ($lang === '' && isset($_SERVER['HTTP_ACCEPT_LANGUAGE'])) {
		$lang = (string) strtok($_SERVER['HTTP_ACCEPT_LANGUAGE'], ',;');
	}
	$lang = preg_match('/^[a-zA-Z]{2,3}(-[a-zA-Z0-9]{2,8})?$/', $lang) ? strtolower($lang) : '';
	$ref = strtolower((string) $request->get_param('ref'));
	$ref = (strlen($ref) <= 100 && preg_match('/^[a-z0-9.-]+$/', $ref)) ? preg_replace('/^www\./', '', $ref) : '';
	list($os, $browser) = rp_user_agent($ua);
	$region = rp_geo_region($request);
	$wpdb->query($wpdb->prepare(
		"INSERT INTO " . rp_table('hits') . " (hour_utc, dims, file_key, tz, lang, os, browser, ref, region, hits)
		 VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s, 1) ON DUPLICATE KEY UPDATE hits = hits + 1",
		gmdate('Y-m-d H:00:00'), md5(implode("\n", array($fileKey, $tz, $lang, $os, $browser, $ref, $region))),
		$fileKey, $tz, $lang, $os, $browser, $ref, $region));
}

// Coarse system and browser families (order matters: iOS says "Mac OS X", Android says "Linux", Edge says "Chrome").
function rp_user_agent($ua) {
	$os = 'Other';
	foreach (array('Android' => '/Android/i', 'iOS' => '/iPhone|iPad|iPod/i', 'Windows' => '/Windows/i',
		'macOS' => '/Macintosh|Mac OS X/i', 'Linux' => '/Linux|X11|CrOS/i') as $name => $re) {
		if (preg_match($re, $ua)) {
			$os = $name;
			break;
		}
	}
	$browser = 'Other';
	foreach (array('Edge' => '/Edg\//', 'Opera' => '/OPR\/|Opera/', 'Firefox' => '/Firefox\/|FxiOS/',
		'Chrome' => '/Chrome\/|CriOS/', 'Safari' => '/Safari\//') as $name => $re) {
		if (preg_match($re, $ua)) {
			$browser = $name;
			break;
		}
	}
	return array($os, $browser);
}

// Crawlers, link previews, monitors and scripted clients: not people downloading. Pure function (no WordPress needed).
function rp_is_bot_ua($ua) {
	$ua = (string) $ua;
	if (strlen($ua) < 12) {
		return true;
	}
	return (bool) preg_match('/bot|crawl|spider|slurp|preview|facebookexternalhit|curl|wget|python|java\/|okhttp|go-http|libwww|httpclient|axios|node-fetch|headless|phantom|selenium|lighthouse|monitor|uptime|pingdom|scan|fetch|archive|validator|check_http|ahrefs|semrush|mj12|dotbot|petalbot|yandex|baidu|duckduck|qwant|sogou|exabot|facebot|twitterbot|linkedinbot|whatsapp|telegram|discord|slack|skype/i', $ua);
}

function rp_is_bot($ua) {
	return get_option('rp_filter_bots', '1') === '1' && rp_is_bot_ua($ua);
}

// The same client asking the same file again within the window is one download. Only a salted hash lives (as a transient) for
// the length of the window: the address is never stored. 0 minutes = every request counts.
function rp_is_duplicate($counterKey, $ua) {
	$minutes = (int) get_option('rp_dedupe_minutes', 30);
	if ($minutes <= 0) {
		return false;
	}
	$ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
	$name = 'rp_d_' . md5(wp_salt() . '|' . $ip . '|' . $ua . '|' . $counterKey);
	if (get_transient($name) !== false) {
		return true;
	}
	set_transient($name, 1, $minutes * 60);
	return false;
}

// How many requests were left out of the counters (bots, repeated downloads): shown in the admin page.
function rp_bump_filtered($type) {
	$filtered = get_option('rp_filtered', array());
	if (!is_array($filtered)) {
		$filtered = array();
	}
	$filtered[$type] = (isset($filtered[$type]) ? (int) $filtered[$type] : 0) + 1;
	update_option('rp_filtered', $filtered, false);
}

// "screept/ScreepT_V0.9.105.zip" -> 0.9.105 (up to four numbers); files without a version are grouped apart.
function rp_version_of($fileKey) {
	return preg_match('/(\d+\.\d+(?:\.\d+){0,2})/', (string) $fileKey, $m) ? $m[1] : '(no version)';
}

// File type from the extension: "screept/ScreepT_V0.9.105.zip" -> zip
function rp_kind_of($fileKey) {
	$name = substr(strrchr('/' . $fileKey, '/'), 1);
	$dot = strrpos($name, '.');
	return $dot === false ? '(none)' : strtolower(substr($name, $dot + 1));
}

// Country code and name of a time zone from the PHP time zone database (Europe/Rome -> IT, Italy (IT)); cached.
function rp_tz_info($tz) {
	static $cache = array();
	if (!isset($cache[$tz])) {
		$cc = '';
		if ($tz !== '') {
			try {
				$location = (new DateTimeZone($tz))->getLocation();
				if ($location && isset($location['country_code']) && $location['country_code'] !== '??') {
					$cc = $location['country_code'];
				}
			} catch (Exception $e) {
				// unknown time zone name
			}
		}
		$name = ($cc !== '' && class_exists('Locale')) ? Locale::getDisplayRegion('-' . $cc, 'en') : '';
		$label = $tz === '' ? '(unknown)' : ($cc === '' ? '(unknown: ' . $tz . ')' : ($name ? $name . ' (' . $cc . ')' : $cc));
		$cache[$tz] = array($cc, $label);
	}
	return $cache[$tz];
}

function rp_country($tz) {
	$info = rp_tz_info($tz);
	return $info[1];
}

// Part of the world from the time zone: Europe, Asia, Africa, North America, South America, Oceania...
function rp_zone($tz) {
	if ($tz === '') {
		return '(unknown)';
	}
	$info = rp_tz_info($tz);
	$cc = $info[0];
	switch (strtok($tz, '/')) {
		case 'Europe':
			return 'Europe';
		case 'Africa':
			return 'Africa';
		case 'Asia':
			return 'Asia';
		case 'Australia':
		case 'Pacific':
			return 'Oceania';
		case 'America':
			return in_array($cc, array('AR', 'BO', 'BR', 'CL', 'CO', 'EC', 'GY', 'PE', 'PY', 'SR', 'UY', 'VE', 'FK', 'GF'), true)
				? 'South America' : 'North America';
		case 'US':
		case 'Canada':
		case 'Mexico':
			return 'North America';
		case 'Brazil':
			return 'South America';
		case 'Atlantic':
			return in_array($cc, array('IS', 'PT', 'ES', 'FO'), true) ? 'Europe' : 'Atlantic';
		case 'Indian':
			return 'Indian Ocean';
		case 'Antarctica':
			return 'Antarctica';
	}
	return 'Other';
}

// Region: the one given by the host (geo headers or a GeoIP plugin) when there is, else the country, with the city of the time
// zone when the country has more than one (America/Chicago -> United States (US) / Chicago).
function rp_region_label($row) {
	if ($row->region !== '') {
		return $row->region;
	}
	$info = rp_tz_info($row->tz);
	if ($row->tz === '' || $info[0] === '') {
		return rp_country($row->tz);
	}
	$zones = DateTimeZone::listIdentifiers(DateTimeZone::PER_COUNTRY, $info[0]);
	if (count($zones) > 1) {
		$parts = explode('/', $row->tz);
		return $info[1] . ' / ' . str_replace('_', ' ', end($parts));
	}
	return $info[1];
}

// Region sent by the host: Cloudflare ("Add visitor location headers") or a geo header; the filter "rp_region" lets a GeoIP plugin
// answer. Only the name of the region is kept (never the address), and only when it is plain text.
function rp_geo_region($request) {
	$region = '';
	foreach (array('HTTP_CF_REGION', 'HTTP_X_GEO_REGION') as $header) {
		if (!empty($_SERVER[$header])) {
			$region = (string) $_SERVER[$header];
			break;
		}
	}
	if ($region !== '' && !empty($_SERVER['HTTP_CF_IPCOUNTRY']) && preg_match('/^[A-Za-z]{2}$/', $_SERVER['HTTP_CF_IPCOUNTRY'])) {
		$region .= ', ' . strtoupper($_SERVER['HTTP_CF_IPCOUNTRY']);
	}
	$region = trim((string) apply_filters('rp_region', $region, $request));
	return (strlen($region) <= 64 && preg_match('/^[\p{L}\p{N} ,.\'()-]+$/u', $region)) ? $region : '';
}

// Start of a period as a UTC date-time: 0 = today (midnight of the site time zone), N = N days back.
function rp_since_utc($days) {
	$d = new DateTime('now', wp_timezone());
	if ($days <= 0) {
		$d->setTime(0, 0, 0);
	} else {
		$d->modify('-' . (int) $days . ' days');
	}
	return $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:00:00');
}

// Downloads of the history since a moment (UTC string), optionally only the files whose name contains $file.
function rp_count_since($sinceUtc, $file = '') {
	global $wpdb;
	$sql = "SELECT COALESCE(SUM(hits), 0) FROM " . rp_table('hits') . " WHERE hour_utc >= %s";
	$args = array($sinceUtc);
	if ($file !== '') {
		$sql .= " AND file_key LIKE %s";
		$args[] = '%' . $wpdb->esc_like($file) . '%';
	}
	return (int) $wpdb->get_var($wpdb->prepare($sql, $args));
}

// Every download ever counted (the totals table), optionally only the files whose name contains $file.
function rp_count_all($file = '') {
	global $wpdb;
	$sql = "SELECT COALESCE(SUM(hits), 0) FROM " . rp_table('downloads');
	if ($file === '') {
		return (int) $wpdb->get_var($sql);
	}
	return (int) $wpdb->get_var($wpdb->prepare($sql . " WHERE file_key LIKE %s", '%' . $wpdb->esc_like($file) . '%'));
}

// Downloads per day of the last $days days (site time zone), zero days included: array("2026-12-07 Mon" => n).
function rp_daily_series($days, $file = '') {
	global $wpdb;
	$tz = wp_timezone();
	$utc = new DateTimeZone('UTC');
	$days = max(1, min(366, (int) $days));
	$first = new DateTime('now', $tz);
	$first->setTime(0, 0, 0);
	$first->modify('-' . ($days - 1) . ' days');
	$series = array();
	$day = clone $first;
	for ($i = 0; $i < $days; $i++) {
		$series[$day->format('Y-m-d D')] = 0;
		$day->modify('+1 day');
	}
	$sql = "SELECT hour_utc, SUM(hits) AS n FROM " . rp_table('hits') . " WHERE hour_utc >= %s";
	$args = array(gmdate('Y-m-d H:i:s', $first->getTimestamp()));
	if ($file !== '') {
		$sql .= " AND file_key LIKE %s";
		$args[] = '%' . $wpdb->esc_like($file) . '%';
	}
	foreach ($wpdb->get_results($wpdb->prepare($sql . " GROUP BY hour_utc", $args)) as $row) {
		$key = (new DateTime($row->hour_utc, $utc))->setTimezone($tz)->format('Y-m-d D');
		if (isset($series[$key])) {
			$series[$key] += (int) $row->n;
		}
	}
	return $series;
}

// Bars as an inline SVG (no script, no library): label => number. First and last label under the bars, the highest value on top.
function rp_svg_bars($totals, $height = 120) {
	if (!$totals) {
		return '';
	}
	$width = 720;
	$n = count($totals);
	$max = max(max($totals), 1);
	$step = $width / $n;
	$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $width . ' ' . ($height + 34) . '" width="100%" role="img" aria-label="Downloads chart" style="max-width:' . $width . 'px">';
	$svg .= '<text x="0" y="12" font-size="11" fill="#646970">max ' . (int) $max . '</text>';
	$i = 0;
	foreach ($totals as $label => $value) {
		$h = (int) round($height * $value / $max);
		$svg .= sprintf('<rect x="%.1f" y="%d" width="%.1f" height="%d" fill="#2271b1"><title>%s: %d</title></rect>',
			$i * $step + 0.5, 18 + $height - $h, max(1, $step - 1), $h, esc_html(preg_replace('/^\d /', '', $label)), $value);
		$i++;
	}
	$labels = array_keys($totals);
	$svg .= '<text x="0" y="' . ($height + 31) . '" font-size="11" fill="#646970">' . esc_html(preg_replace('/^\d /', '', reset($labels))) . '</text>';
	$svg .= '<text x="' . $width . '" y="' . ($height + 31) . '" font-size="11" fill="#646970" text-anchor="end">' . esc_html(preg_replace('/^\d /', '', end($labels))) . '</text>';
	return $svg . '</svg>';
}

// Public read-only totals, nothing personal: {"total", "perFile", "perVersion", "last7", "last30", "days", "daily": [{"day", "hits"}], "perZone"}.
// ?days=N (1-365, default 30) sets the length of "daily" and "perZone".
function rp_downloads(WP_REST_Request $request) {
	global $wpdb;
	$days = (int) $request->get_param('days');
	$days = $days > 0 ? min(365, $days) : 30;
	$out = array('total' => 0, 'perFile' => new stdClass(), 'perVersion' => new stdClass());
	$versions = array();
	foreach ($wpdb->get_results("SELECT file_key, hits FROM " . rp_table('downloads')) as $row) {
		$out['perFile']->{$row->file_key} = (int) $row->hits;
		$out['total'] += (int) $row->hits;
		$version = rp_version_of($row->file_key);
		$versions[$version] = (isset($versions[$version]) ? $versions[$version] : 0) + (int) $row->hits;
	}
	uksort($versions, 'rp_version_desc');
	foreach ($versions as $version => $hits) {
		$out['perVersion']->{$version} = $hits;
	}
	$out['last7'] = rp_count_since(rp_since_utc(7));
	$out['last30'] = rp_count_since(rp_since_utc(30));
	$out['days'] = $days;
	$out['daily'] = array();
	foreach (rp_daily_series($days) as $day => $hits) {
		$out['daily'][] = array('day' => substr($day, 0, 10), 'hits' => $hits);
	}
	$zones = array();
	foreach ($wpdb->get_results($wpdb->prepare("SELECT tz, SUM(hits) AS n FROM " . rp_table('hits') . " WHERE hour_utc >= %s GROUP BY tz",
		rp_since_utc($days))) as $row) {
		$zone = rp_zone($row->tz);
		$zones[$zone] = (isset($zones[$zone]) ? $zones[$zone] : 0) + (int) $row->n;
	}
	arsort($zones);
	$out['perZone'] = (object) $zones;
	$response = new WP_REST_Response($out, 200);
	$response->header('Cache-Control', 'no-store');
	return $response;
}

// Newest version first; the entries without a version go last.
function rp_version_desc($a, $b) {
	$na = $a === '(no version)';
	$nb = $b === '(no version)';
	if ($na || $nb) {
		return $na === $nb ? 0 : ($na ? 1 : -1);
	}
	return version_compare($b, $a);
}

// [release_pulse_downloads file="0.9.105" period="all|today|week|month|year|<days>" label="Downloads:"]
add_shortcode('release_pulse_downloads', function ($atts) {
	$a = shortcode_atts(array('file' => '', 'period' => 'all', 'label' => ''), $atts, 'release_pulse_downloads');
	$periods = array('today' => 0, 'week' => 7, 'month' => 30, 'year' => 365);
	$period = strtolower($a['period']);
	if ($period === 'all' || $period === '') {
		$count = rp_count_all($a['file']);
	} elseif (isset($periods[$period])) {
		$count = rp_count_since(rp_since_utc($periods[$period]), $a['file']);
	} else {
		$count = rp_count_since(rp_since_utc(max(1, min(3650, (int) $period))), $a['file']);
	}
	return '<span class="release-pulse-count">' . ($a['label'] !== '' ? esc_html($a['label']) . ' ' : '') . esc_html(number_format_i18n($count)) . '</span>';
});

// [release_pulse_chart days="30" file="" height="120"]
add_shortcode('release_pulse_chart', function ($atts) {
	$a = shortcode_atts(array('days' => '30', 'file' => '', 'height' => '120'), $atts, 'release_pulse_chart');
	return '<div class="release-pulse-chart">' . rp_svg_bars(rp_daily_series((int) $a['days'], $a['file']), max(40, min(400, (int) $a['height']))) . '</div>';
});

add_action('wp_dashboard_setup', function () {
	if (current_user_can('manage_options')) {
		wp_add_dashboard_widget('rp_dashboard', 'Release Pulse', 'rp_dashboard_widget');
	}
});

function rp_dashboard_widget() {
	global $wpdb;
	printf('<p>Today <b>%s</b> &middot; 7 days <b>%s</b> &middot; 30 days <b>%s</b> &middot; all time <b>%s</b></p>',
		esc_html(number_format_i18n(rp_count_since(rp_since_utc(0)))), esc_html(number_format_i18n(rp_count_since(rp_since_utc(7)))),
		esc_html(number_format_i18n(rp_count_since(rp_since_utc(30)))), esc_html(number_format_i18n(rp_count_all())));
	echo rp_svg_bars(rp_daily_series(30), 60);
	$top = $wpdb->get_results($wpdb->prepare("SELECT file_key, SUM(hits) AS n FROM " . rp_table('hits')
		. " WHERE hour_utc >= %s GROUP BY file_key ORDER BY n DESC LIMIT 5", rp_since_utc(30)));
	if ($top) {
		echo '<p><b>Top files, 30 days</b></p><ul style="margin:0">';
		foreach ($top as $row) {
			printf('<li>%s &mdash; %d</li>', esc_html($row->file_key), (int) $row->n);
		}
		echo '</ul>';
	}
	$filtered = get_option('rp_filtered', array());
	if (is_array($filtered) && $filtered) {
		printf('<p style="color:#646970">Left out: %d bots, %d repeated downloads</p>',
			isset($filtered['bots']) ? (int) $filtered['bots'] : 0, isset($filtered['dups']) ? (int) $filtered['dups'] : 0);
	}
	printf('<p><a href="%s">Open the analysis</a></p>', esc_url(admin_url('tools.php?page=release-pulse')));
}

// App ping: id = random UUID v4 of the installation, version = installed version, event = check|update.
function rp_ping(WP_REST_Request $request) {
	$id = strtolower((string) $request->get_param('id'));
	$version = (string) $request->get_param('version');
	$event = (string) $request->get_param('event');
	if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $id)
		|| !preg_match('/^\d{1,4}(\.\d{1,4}){1,3}$/', $version)
		|| !in_array($event, array('check', 'update'), true)) {
		return new WP_Error('rp_bad_request', 'Invalid ping', array('status' => 400));
	}
	global $wpdb;
	$now = current_time('mysql', true);
	$wpdb->query($wpdb->prepare(
		"INSERT INTO " . rp_table('installs') . " (install_id, first_seen, last_seen, checks, updates, last_version)
		 VALUES (%s, %s, %s, 1, %d, %s)
		 ON DUPLICATE KEY UPDATE checks = checks + 1, updates = updates + VALUES(updates),
		 last_seen = VALUES(last_seen), last_version = VALUES(last_version)",
		$id, $now, $now, $event === 'update' ? 1 : 0, $version));
	return new WP_REST_Response(null, 204);
}

add_action('admin_menu', function () {
	add_management_page('Release Pulse', 'Release Pulse', 'manage_options', 'release-pulse', 'rp_admin_page');
});

function rp_admin_page() {
	if (!current_user_can('manage_options')) {
		return;
	}
	$saved = false;
	if (isset($_POST['rp_files']) && check_admin_referer('rp_save_files')) {
		update_option('rp_files', sanitize_textarea_field(wp_unslash($_POST['rp_files'])));
		$saved = true;
	}
	if (isset($_POST['rp_settings']) && check_admin_referer('rp_save_settings')) {
		update_option('rp_filter_bots', isset($_POST['rp_filter_bots']) ? '1' : '0');
		update_option('rp_dedupe_minutes', max(0, min(1440, isset($_POST['rp_dedupe_minutes']) ? (int) $_POST['rp_dedupe_minutes'] : 30)));
		$saved = true;
	}
	global $wpdb;
	$downloads = $wpdb->get_results("SELECT file_key, hits FROM " . rp_table('downloads') . " ORDER BY file_key");
	$totals = $wpdb->get_row("SELECT COUNT(*) AS installs, COALESCE(SUM(updates), 0) AS updates,
		COALESCE(SUM(last_seen > UTC_TIMESTAMP() - INTERVAL 30 DAY), 0) AS active30 FROM " . rp_table('installs'));
	$versions = $wpdb->get_results("SELECT last_version, COUNT(*) AS n FROM " . rp_table('installs') . " GROUP BY last_version ORDER BY n DESC");
	$installs = $wpdb->get_results("SELECT * FROM " . rp_table('installs') . " ORDER BY last_seen DESC LIMIT 500");

	echo '<div class="wrap"><h1>Release Pulse</h1>';
	if ($saved) {
		echo '<div class="notice notice-success"><p>Saved.</p></div>';
	}
	echo '<h2>Download links</h2><form method="post">';
	wp_nonce_field('rp_save_files');
	echo '<p>One per line (key: a-z, 0-9, - and _):<br>'
		. '<code>key = https://full/url/of/the/file.zip</code> &rarr; counted link <code>' . esc_html(rest_url('release-pulse/v1/dl/')) . '&lt;key&gt;</code><br>'
		. '<code>key/ = https://full/url/of/the/folder/</code> &rarr; every file of the folder, also future ones: <code>'
		. esc_html(rest_url('release-pulse/v1/dl/')) . '&lt;key&gt;?f=&lt;file name&gt;</code></p>';
	echo '<textarea name="rp_files" rows="6" class="large-text code">' . esc_textarea(get_option('rp_files', '')) . '</textarea>';
	submit_button('Save links');
	echo '</form>';
	rp_settings_form();
	rp_analysis_section();
	rp_versions_section();
	printf('<p>Installations: <b>%d</b> &middot; active in 30 days: <b>%d</b> &middot; updates: <b>%d</b></p>',
		$totals->installs, $totals->active30, $totals->updates);
	rp_table_html('Downloads', array('File', 'Hits'), array_map(function ($r) { return array($r->file_key, $r->hits); }, $downloads));
	rp_table_html('Versions', array('Version', 'Installations'), array_map(function ($r) { return array($r->last_version, $r->n); }, $versions));
	rp_table_html('Installations (last 500)', array('Id', 'First seen (UTC)', 'Last seen (UTC)', 'Checks', 'Updates', 'Version'),
		array_map(function ($r) { return array($r->install_id, $r->first_seen, $r->last_seen, $r->checks, $r->updates, $r->last_version); }, $installs));
	echo '</div>';
}

function rp_analysis_groups() {
	return array('day' => 'Day', 'hour' => 'Hour (timeline)', 'month' => 'Month', 'hourofday' => 'Hour of day', 'weekday' => 'Weekday',
		'version' => 'Version', 'file' => 'File', 'kind' => 'File type', 'zone' => 'World zone', 'country' => 'Country',
		'region' => 'Region', 'tz' => 'Time zone', 'lang' => 'Language', 'os' => 'System', 'browser' => 'Browser', 'ref' => 'Coming from');
}

function rp_date_param($name, $default) {
	$value = isset($_GET[$name]) ? sanitize_text_field(wp_unslash($_GET[$name])) : '';
	return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : $default;
}

// Filters of the analysis (from the address of the page, so a view can be bookmarked and exported).
function rp_analysis_params() {
	$groups = rp_analysis_groups();
	$today = new DateTime('now', wp_timezone());
	$p = array('to' => rp_date_param('rp_to', $today->format('Y-m-d')));
	$p['from'] = rp_date_param('rp_from', $today->modify('-29 days')->format('Y-m-d'));
	$group = isset($_GET['rp_group']) ? sanitize_key($_GET['rp_group']) : 'day';
	$p['group'] = isset($groups[$group]) ? $group : 'day';
	foreach (array('file', 'zone', 'country', 'region', 'os', 'browser', 'lang', 'ref') as $name) {
		$p[$name] = isset($_GET['rp_' . $name]) ? sanitize_text_field(wp_unslash($_GET['rp_' . $name])) : '';
	}
	return $p;
}

function rp_group_key($group, $row, DateTime $local) {
	switch ($group) {
		case 'hour': return $local->format('Y-m-d H:00');
		case 'day': return $local->format('Y-m-d D');
		case 'month': return $local->format('Y-m');
		case 'hourofday': return $local->format('H:00');
		case 'weekday': return $local->format('N D');
		case 'file': return $row->file_key;
		case 'version': return rp_version_of($row->file_key);
		case 'kind': return rp_kind_of($row->file_key);
		case 'zone': return rp_zone($row->tz);
		case 'country': return rp_country($row->tz);
		case 'region': return rp_region_label($row);
		case 'ref': return $row->ref !== '' ? $row->ref : '(direct or unknown)';
		default: return $row->{$group} !== '' ? $row->{$group} : '(unknown)';
	}
}

// History rows of the filters, and their totals by the chosen group. Grouped in PHP so hours and days follow the site time zone.
function rp_analysis_data($p) {
	global $wpdb;
	$tz = wp_timezone();
	$utc = new DateTimeZone('UTC');
	$fromUtc = (new DateTime($p['from'] . ' 00:00:00', $tz))->setTimezone($utc)->format('Y-m-d H:i:s');
	$toUtc = (new DateTime($p['to'] . ' 00:00:00', $tz))->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s');
	$sql = "SELECT * FROM " . rp_table('hits') . " WHERE hour_utc >= %s AND hour_utc < %s";
	$args = array($fromUtc, $toUtc);
	foreach (array('file' => 'file_key', 'os' => 'os', 'browser' => 'browser', 'lang' => 'lang', 'ref' => 'ref') as $name => $column) {
		if ($p[$name] !== '') {
			$sql .= " AND $column LIKE %s";
			$args[] = '%' . $wpdb->esc_like($p[$name]) . '%';
		}
	}
	$rows = $wpdb->get_results($wpdb->prepare($sql . " ORDER BY hour_utc LIMIT 200000", $args));

	$kept = array();
	$totals = array();
	$sum = 0;
	foreach ($rows as $row) {
		if (($p['zone'] !== '' && stripos(rp_zone($row->tz), $p['zone']) === false)
			|| ($p['country'] !== '' && stripos(rp_country($row->tz), $p['country']) === false)
			|| ($p['region'] !== '' && stripos(rp_region_label($row), $p['region']) === false)) {
			continue;
		}
		$local = (new DateTime($row->hour_utc, $utc))->setTimezone($tz);
		$key = rp_group_key($p['group'], $row, $local);
		$totals[$key] = (isset($totals[$key]) ? $totals[$key] : 0) + (int) $row->hits;
		$sum += (int) $row->hits;
		$kept[] = $row;
	}
	if (in_array($p['group'], array('day', 'hour', 'month', 'hourofday', 'weekday'), true)) {
		ksort($totals);
	} elseif ($p['group'] === 'version') {
		uksort($totals, 'rp_version_desc');
	} else {
		arsort($totals);
	}
	return array('rows' => $kept, 'totals' => $totals, 'sum' => $sum);
}

// History filtered by local dates, file and origin; table with bars, chart for time groups, CSV/JSON export.
function rp_analysis_section() {
	$groups = rp_analysis_groups();
	$p = rp_analysis_params();
	$data = rp_analysis_data($p);
	$totals = $data['totals'];
	$tz = wp_timezone();
	$utc = new DateTimeZone('UTC');

	echo '<h2>Downloads analysis</h2><form method="get"><input type="hidden" name="page" value="release-pulse">';
	printf('<p>From <input type="date" name="rp_from" value="%s"> to <input type="date" name="rp_to" value="%s"> group by <select name="rp_group">',
		esc_attr($p['from']), esc_attr($p['to']));
	foreach ($groups as $k => $label) {
		printf('<option value="%s"%s>%s</option>', esc_attr($k), selected($p['group'], $k, false), esc_html($label));
	}
	echo '</select></p><p>Only where (text contained): ';
	foreach (array('file' => 'file or version', 'zone' => 'world zone', 'country' => 'country', 'region' => 'region', 'os' => 'system',
		'browser' => 'browser', 'lang' => 'language', 'ref' => 'coming from') as $name => $hint) {
		printf('<input type="text" name="rp_%s" value="%s" placeholder="%s" size="14"> ', esc_attr($name), esc_attr($p[$name]), esc_attr($hint));
	}
	submit_button('Show', 'secondary', '', false);
	echo '</p></form>';
	printf('<p><b>%d</b> downloads &middot; times in %s &middot; country, region, language and origin only for downloads from the page; '
		. 'the region is exact only when the host sends it (see Settings), else it comes from the time zone</p>',
		$data['sum'], esc_html(wp_timezone_string()));

	$query = array('page' => 'release-pulse', 'rp_from' => $p['from'], 'rp_to' => $p['to'], 'rp_group' => $p['group']);
	foreach (array('file', 'zone', 'country', 'region', 'os', 'browser', 'lang', 'ref') as $name) {
		$query['rp_' . $name] = $p[$name];
	}
	$links = array();
	foreach (array(array('grouped', 'csv', 'This table (CSV)'), array('grouped', 'json', 'This table (JSON)'),
		array('raw', 'csv', 'All rows (CSV)'), array('raw', 'json', 'All rows (JSON)')) as $e) {
		$links[] = sprintf('<a href="%s">%s</a>', esc_url(wp_nonce_url(add_query_arg(array_merge($query,
			array('rp_export' => $e[0], 'rp_format' => $e[1])), admin_url('tools.php')), 'rp_export')), esc_html($e[2]));
	}
	echo '<p>Export: ' . implode(' &middot; ', $links) . '</p>';

	if (in_array($p['group'], array('day', 'hour', 'month'), true)) {
		echo rp_svg_bars($totals, 120);
	}
	$max = $totals ? max($totals) : 1;
	echo '<table class="widefat striped"><thead><tr><th>' . esc_html($groups[$p['group']]) . '</th><th>Downloads</th><th>%</th><th style="width:45%"></th></tr></thead><tbody>';
	foreach ($totals as $k => $n) {
		printf('<tr><td>%s</td><td>%d</td><td>%.1f</td><td><div style="background:#2271b1;height:10px;width:%.1f%%"></div></td></tr>',
			esc_html(preg_replace('/^\d /', '', $k)), $n, $data['sum'] ? 100 * $n / $data['sum'] : 0, 100 * $n / $max);
	}
	echo '</tbody></table>';

	global $wpdb;
	$recent = $wpdb->get_results("SELECT * FROM " . rp_table('hits') . " ORDER BY hour_utc DESC LIMIT 50");
	rp_table_html('Latest downloads (grouped per hour)', array('Hour', 'File', 'World zone', 'Region', 'Language', 'System', 'Browser', 'Coming from', 'Downloads'),
		array_map(function ($r) use ($tz, $utc) {
			$local = (new DateTime($r->hour_utc, $utc))->setTimezone($tz);
			return array($local->format('Y-m-d H:00'), $r->file_key, rp_zone($r->tz), rp_region_label($r), $r->lang, $r->os, $r->browser,
				$r->ref !== '' ? $r->ref : '(direct or unknown)', $r->hits);
		}, $recent));
}

// One line per version: all-time counter, then 7 and 30 days, first and last download and the average per day since the first.
function rp_versions_section() {
	global $wpdb;
	$tz = wp_timezone();
	$utc = new DateTimeZone('UTC');
	$all = array();
	foreach ($wpdb->get_results("SELECT file_key, hits FROM " . rp_table('downloads')) as $row) {
		$v = rp_version_of($row->file_key);
		$all[$v] = (isset($all[$v]) ? $all[$v] : 0) + (int) $row->hits;
	}
	$by = array();
	$rows = $wpdb->get_results($wpdb->prepare("SELECT file_key, SUM(hits) AS n, SUM(IF(hour_utc >= %s, hits, 0)) AS d7,
		SUM(IF(hour_utc >= %s, hits, 0)) AS d30, MIN(hour_utc) AS first_hour, MAX(hour_utc) AS last_hour
		FROM " . rp_table('hits') . " GROUP BY file_key", rp_since_utc(7), rp_since_utc(30)));
	foreach ($rows as $r) {
		$v = rp_version_of($r->file_key);
		if (!isset($by[$v])) {
			$by[$v] = array('n' => 0, 'd7' => 0, 'd30' => 0, 'first' => $r->first_hour, 'last' => $r->last_hour);
		}
		$by[$v]['n'] += (int) $r->n;
		$by[$v]['d7'] += (int) $r->d7;
		$by[$v]['d30'] += (int) $r->d30;
		$by[$v]['first'] = min($by[$v]['first'], $r->first_hour);
		$by[$v]['last'] = max($by[$v]['last'], $r->last_hour);
	}
	foreach (array_keys($all) as $v) {
		if (!isset($by[$v])) {
			$by[$v] = array('n' => 0, 'd7' => 0, 'd30' => 0, 'first' => '', 'last' => '');
		}
	}
	uksort($by, 'rp_version_desc');
	$table = array();
	foreach ($by as $v => $d) {
		$days = $d['first'] === '' ? 0 : max(1, (int) ceil((time() - strtotime($d['first'] . ' UTC')) / 86400));
		$table[] = array($v, isset($all[$v]) ? $all[$v] : 0, $d['n'], $d['d7'], $d['d30'],
			$d['first'] === '' ? '-' : (new DateTime($d['first'], $utc))->setTimezone($tz)->format('Y-m-d'),
			$d['last'] === '' ? '-' : (new DateTime($d['last'], $utc))->setTimezone($tz)->format('Y-m-d'),
			$days ? number_format($d['n'] / $days, 1) : '-');
	}
	rp_table_html('Versions compared', array('Version', 'All time (counter)', 'History', '7 days', '30 days', 'First download', 'Last download', 'Per day (history)'), $table);
}

function rp_csv_cell($value) {
	$s = (string) $value;
	return preg_match('/^[=+\-@\t\r]/', $s) ? "'" . $s : $s;
}

// Export of the current view (admins only, with the nonce of the link): grouped table or every row, CSV or JSON.
add_action('admin_init', function () {
	if (!isset($_GET['page'], $_GET['rp_export']) || $_GET['page'] !== 'release-pulse') {
		return;
	}
	$nonce = isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '';
	if (!current_user_can('manage_options') || !wp_verify_nonce($nonce, 'rp_export')) {
		wp_die('Not allowed', 'Release Pulse', array('response' => 403));
	}
	$p = rp_analysis_params();
	$data = rp_analysis_data($p);
	$tz = wp_timezone();
	$utc = new DateTimeZone('UTC');
	if ($_GET['rp_export'] === 'raw') {
		$header = array('hour_local', 'file', 'version', 'zone', 'country', 'region', 'tz', 'lang', 'os', 'browser', 'ref', 'downloads');
		$lines = array();
		foreach ($data['rows'] as $r) {
			$lines[] = array((new DateTime($r->hour_utc, $utc))->setTimezone($tz)->format('Y-m-d H:00'), $r->file_key, rp_version_of($r->file_key),
				rp_zone($r->tz), rp_country($r->tz), rp_region_label($r), $r->tz, $r->lang, $r->os, $r->browser, $r->ref, (int) $r->hits);
		}
		$name = 'release-pulse-rows';
	} else {
		$groups = rp_analysis_groups();
		$header = array($groups[$p['group']], 'downloads');
		$lines = array();
		foreach ($data['totals'] as $k => $n) {
			$lines[] = array(preg_replace('/^\d /', '', $k), $n);
		}
		$name = 'release-pulse-' . $p['group'];
	}
	$name .= '-' . $p['from'] . '_' . $p['to'];
	nocache_headers();
	if (isset($_GET['rp_format']) && $_GET['rp_format'] === 'json') {
		$items = array();
		foreach ($lines as $line) {
			$items[] = array_combine($header, $line);
		}
		header('Content-Type: application/json; charset=utf-8');
		header('Content-Disposition: attachment; filename="' . $name . '.json"');
		echo wp_json_encode(array('from' => $p['from'], 'to' => $p['to'], 'timezone' => wp_timezone_string(), 'total' => $data['sum'], 'rows' => $items), JSON_PRETTY_PRINT);
		exit;
	}
	header('Content-Type: text/csv; charset=utf-8');
	header('Content-Disposition: attachment; filename="' . $name . '.csv"');
	$out = fopen('php://output', 'w');
	fwrite($out, "\xEF\xBB\xBF");
	fputcsv($out, $header);
	foreach ($lines as $line) {
		fputcsv($out, array_map('rp_csv_cell', $line));
	}
	fclose($out);
	exit;
});

// Settings of the counting and where the region comes from.
function rp_settings_form() {
	$filtered = get_option('rp_filtered', array());
	$bots = is_array($filtered) && isset($filtered['bots']) ? (int) $filtered['bots'] : 0;
	$dups = is_array($filtered) && isset($filtered['dups']) ? (int) $filtered['dups'] : 0;
	echo '<h2>Settings</h2><form method="post"><input type="hidden" name="rp_settings" value="1">';
	wp_nonce_field('rp_save_settings');
	printf('<p><label><input type="checkbox" name="rp_filter_bots" value="1"%s> Do not count bots, crawlers, link previews and scripts</label> (%d left out so far)</p>',
		checked(get_option('rp_filter_bots', '1'), '1', false), $bots);
	printf('<p>Count the same visitor once per file within <input type="number" name="rp_dedupe_minutes" min="0" max="1440" value="%d" style="width:5em"> minutes '
		. '(0 = every request counts; %d repeated downloads left out so far). Only a salted hash of the address is kept, as a temporary entry, for this time.</p>',
		(int) get_option('rp_dedupe_minutes', 30), $dups);
	echo '<p class="description">Region: no address is ever stored. The world zone and the country come from the time zone of the browser; '
		. 'the region is the one sent by the host when there is one (Cloudflare with "Add visitor location headers", or a GeoIP plugin through the filter <code>rp_region</code>), '
		. 'else the country with the city of the time zone when the country has more than one.</p>';
	submit_button('Save settings');
	echo '</form>';
}

function rp_table_html($title, $headers, $rows) {
	echo '<h2>' . esc_html($title) . '</h2><table class="widefat striped"><thead><tr>';
	foreach ($headers as $h) {
		echo '<th>' . esc_html($h) . '</th>';
	}
	echo '</tr></thead><tbody>';
	foreach ($rows as $row) {
		echo '<tr>';
		foreach ($row as $cell) {
			echo '<td>' . esc_html($cell) . '</td>';
		}
		echo '</tr>';
	}
	echo '</tbody></table>';
}
