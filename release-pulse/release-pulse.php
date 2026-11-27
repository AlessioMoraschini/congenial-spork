<?php
/*
 * Plugin Name: Release Pulse
 * Description: Anonymous global download counter and per-installation update counter for desktop apps.
 * Version: 0.3.0
 * Requires PHP: 7.0
 * Author: AM-Design-Development
 * License: GPLv2 or later
 */

if (!defined('ABSPATH')) {
	exit;
}

const RP_DB_VERSION = '3';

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
	if ($isGet && $ua !== '' && !preg_match('/bot|crawl|spider|slurp|preview|facebookexternalhit|curl|wget/i', $ua)) {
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
	$wpdb->query($wpdb->prepare(
		"INSERT INTO " . rp_table('hits') . " (hour_utc, dims, file_key, tz, lang, os, browser, ref, hits)
		 VALUES (%s, %s, %s, %s, %s, %s, %s, %s, 1) ON DUPLICATE KEY UPDATE hits = hits + 1",
		gmdate('Y-m-d H:00:00'), md5(implode("\n", array($fileKey, $tz, $lang, $os, $browser, $ref))),
		$fileKey, $tz, $lang, $os, $browser, $ref));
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

// Country of a time zone from the PHP time zone database (Europe/Rome -> Italy (IT)).
function rp_country($tz) {
	static $cache = array();
	if ($tz === '') {
		return '(unknown)';
	}
	if (!isset($cache[$tz])) {
		$cc = '';
		try {
			$location = (new DateTimeZone($tz))->getLocation();
			if ($location && isset($location['country_code']) && $location['country_code'] !== '??') {
				$cc = $location['country_code'];
			}
		} catch (Exception $e) {
			// unknown time zone name
		}
		$name = ($cc !== '' && class_exists('Locale')) ? Locale::getDisplayRegion('-' . $cc, 'en') : '';
		$cache[$tz] = $cc === '' ? '(unknown: ' . $tz . ')' : ($name ? $name . ' (' . $cc . ')' : $cc);
	}
	return $cache[$tz];
}

// Public read-only totals: {"total": N, "perFile": {"key": N}}.
function rp_downloads() {
	global $wpdb;
	$out = array('total' => 0, 'perFile' => new stdClass());
	foreach ($wpdb->get_results("SELECT file_key, hits FROM " . rp_table('downloads')) as $row) {
		$out['perFile']->{$row->file_key} = (int) $row->hits;
		$out['total'] += (int) $row->hits;
	}
	$response = new WP_REST_Response($out, 200);
	$response->header('Cache-Control', 'no-store');
	return $response;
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
	global $wpdb;
	$downloads = $wpdb->get_results("SELECT file_key, hits FROM " . rp_table('downloads') . " ORDER BY file_key");
	$totals = $wpdb->get_row("SELECT COUNT(*) AS installs, COALESCE(SUM(updates), 0) AS updates,
		COALESCE(SUM(last_seen > UTC_TIMESTAMP() - INTERVAL 30 DAY), 0) AS active30 FROM " . rp_table('installs'));
	$versions = $wpdb->get_results("SELECT last_version, COUNT(*) AS n FROM " . rp_table('installs') . " GROUP BY last_version ORDER BY n DESC");
	$installs = $wpdb->get_results("SELECT * FROM " . rp_table('installs') . " ORDER BY last_seen DESC LIMIT 500");

	echo '<div class="wrap"><h1>Release Pulse</h1>';
	if ($saved) {
		echo '<div class="notice notice-success"><p>Links saved.</p></div>';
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
	rp_analysis_section();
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
		'file' => 'File', 'country' => 'Country', 'tz' => 'Time zone', 'lang' => 'Language', 'os' => 'System',
		'browser' => 'Browser', 'ref' => 'Coming from');
}

function rp_date_param($name, $default) {
	$value = isset($_GET[$name]) ? sanitize_text_field(wp_unslash($_GET[$name])) : '';
	return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : $default;
}

function rp_group_key($group, $row, DateTime $local) {
	switch ($group) {
		case 'hour': return $local->format('Y-m-d H:00');
		case 'day': return $local->format('Y-m-d D');
		case 'month': return $local->format('Y-m');
		case 'hourofday': return $local->format('H:00');
		case 'weekday': return $local->format('N D');
		case 'file': return $row->file_key;
		case 'country': return rp_country($row->tz);
		case 'ref': return $row->ref !== '' ? $row->ref : '(direct or unknown)';
		default: return $row->{$group} !== '' ? $row->{$group} : '(unknown)';
	}
}

// History filtered by local dates and file, grouped in PHP so hours and days follow the site time zone.
function rp_analysis_section() {
	global $wpdb;
	$groups = rp_analysis_groups();
	$tz = wp_timezone();
	$utc = new DateTimeZone('UTC');
	$today = new DateTime('now', $tz);
	$to = rp_date_param('rp_to', $today->format('Y-m-d'));
	$from = rp_date_param('rp_from', $today->modify('-29 days')->format('Y-m-d'));
	$group = isset($_GET['rp_group']) ? sanitize_key($_GET['rp_group']) : 'day';
	$group = isset($groups[$group]) ? $group : 'day';
	$file = isset($_GET['rp_file']) ? sanitize_text_field(wp_unslash($_GET['rp_file'])) : '';

	$fromUtc = (new DateTime($from . ' 00:00:00', $tz))->setTimezone($utc)->format('Y-m-d H:i:s');
	$toUtc = (new DateTime($to . ' 00:00:00', $tz))->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s');
	$sql = "SELECT * FROM " . rp_table('hits') . " WHERE hour_utc >= %s AND hour_utc < %s";
	$args = array($fromUtc, $toUtc);
	if ($file !== '') {
		$sql .= " AND file_key LIKE %s";
		$args[] = '%' . $wpdb->esc_like($file) . '%';
	}
	$rows = $wpdb->get_results($wpdb->prepare($sql . " ORDER BY hour_utc LIMIT 200000", $args));

	$totals = array();
	$sum = 0;
	foreach ($rows as $row) {
		$local = (new DateTime($row->hour_utc, $utc))->setTimezone($tz);
		$key = rp_group_key($group, $row, $local);
		$totals[$key] = (isset($totals[$key]) ? $totals[$key] : 0) + (int) $row->hits;
		$sum += (int) $row->hits;
	}
	if (in_array($group, array('day', 'hour', 'month', 'hourofday', 'weekday'), true)) {
		ksort($totals);
	} else {
		arsort($totals);
	}

	echo '<h2>Downloads analysis</h2><form method="get"><input type="hidden" name="page" value="release-pulse">';
	printf('From <input type="date" name="rp_from" value="%s"> to <input type="date" name="rp_to" value="%s"> group by <select name="rp_group">',
		esc_attr($from), esc_attr($to));
	foreach ($groups as $k => $label) {
		printf('<option value="%s"%s>%s</option>', esc_attr($k), selected($group, $k, false), esc_html($label));
	}
	printf('</select> file contains <input type="text" name="rp_file" value="%s" placeholder="e.g. 0.9.98"> ', esc_attr($file));
	submit_button('Show', 'secondary', '', false);
	printf('</form><p><b>%d</b> downloads &middot; times in %s &middot; country, language and origin only for downloads from the page</p>',
		$sum, esc_html(wp_timezone_string()));

	$max = $totals ? max($totals) : 1;
	echo '<table class="widefat striped"><thead><tr><th>' . esc_html($groups[$group]) . '</th><th>Downloads</th><th style="width:50%"></th></tr></thead><tbody>';
	foreach ($totals as $k => $n) {
		printf('<tr><td>%s</td><td>%d</td><td><div style="background:#2271b1;height:10px;width:%.1f%%"></div></td></tr>',
			esc_html(preg_replace('/^\d /', '', $k)), $n, 100 * $n / $max);
	}
	echo '</tbody></table>';

	$recent = $wpdb->get_results("SELECT * FROM " . rp_table('hits') . " ORDER BY hour_utc DESC LIMIT 50");
	rp_table_html('Latest downloads (grouped per hour)', array('Hour', 'File', 'Country', 'Language', 'System', 'Browser', 'Coming from', 'Downloads'),
		array_map(function ($r) use ($tz, $utc) {
			$local = (new DateTime($r->hour_utc, $utc))->setTimezone($tz);
			return array($local->format('Y-m-d H:00'), $r->file_key, rp_country($r->tz), $r->lang, $r->os, $r->browser,
				$r->ref !== '' ? $r->ref : '(direct or unknown)', $r->hits);
		}, $recent));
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
