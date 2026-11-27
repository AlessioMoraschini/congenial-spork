<?php
/*
 * Plugin Name: Release Pulse
 * Description: Anonymous global download counter and per-installation update counter for desktop apps.
 * Version: 0.1.0
 * Requires PHP: 7.0
 * Author: AM-Design-Development
 * License: GPLv2 or later
 */

if (!defined('ABSPATH')) {
	exit;
}

// Download keys -> real file URLs, set by the admin ("key = url" per line). Only these can be counted/redirected.
function rp_files() {
	$files = array();
	foreach (preg_split('/\R/', (string) get_option('rp_files', '')) as $line) {
		$parts = array_map('trim', explode('=', $line, 2));
		if (count($parts) === 2 && preg_match('/^[a-z0-9_-]{1,40}$/', $parts[0])
			&& preg_match('#^https?://#i', $parts[1]) && filter_var($parts[1], FILTER_VALIDATE_URL)) {
			$files[$parts[0]] = $parts[1];
		}
	}
	return $files;
}

function rp_table($name) {
	global $wpdb;
	return $wpdb->prefix . 'release_pulse_' . $name;
}

register_activation_hook(__FILE__, function () {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$cs = $wpdb->get_charset_collate();
	dbDelta("CREATE TABLE " . rp_table('downloads') . " (
		file_key VARCHAR(40) NOT NULL,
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
});

add_action('rest_api_init', function () {
	register_rest_route('release-pulse/v1', '/dl/(?P<key>[a-z0-9_-]{1,40})', array(
		'methods' => 'GET', 'callback' => 'rp_download', 'permission_callback' => '__return_true'));
	register_rest_route('release-pulse/v1', '/downloads', array(
		'methods' => 'GET', 'callback' => 'rp_downloads', 'permission_callback' => '__return_true'));
	register_rest_route('release-pulse/v1', '/ping', array(
		'methods' => 'POST', 'callback' => 'rp_ping', 'permission_callback' => '__return_true'));
});

// Counts one download (GET only, no bots) and redirects to the real file.
function rp_download(WP_REST_Request $request) {
	$files = rp_files();
	$key = $request['key'];
	if (!isset($files[$key])) {
		return new WP_Error('rp_not_found', 'Unknown file', array('status' => 404));
	}
	$ua = isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '';
	$isGet = isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'GET';
	if ($isGet && $ua !== '' && !preg_match('/bot|crawl|spider|slurp|preview|facebookexternalhit|curl|wget/i', $ua)) {
		global $wpdb;
		$wpdb->query($wpdb->prepare(
			"INSERT INTO " . rp_table('downloads') . " (file_key, hits) VALUES (%s, 1) ON DUPLICATE KEY UPDATE hits = hits + 1",
			$key));
	}
	$response = new WP_REST_Response(null, 302);
	$response->header('Location', $files[$key]);
	$response->header('Cache-Control', 'no-store');
	return $response;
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
	echo '<p>One per line: <code>key = https://full/url/of/the/file.zip</code> (key: a-z, 0-9, - and _).'
		. ' Public counted link: <code>' . esc_html(rest_url('release-pulse/v1/dl/')) . '&lt;key&gt;</code></p>';
	echo '<textarea name="rp_files" rows="6" class="large-text code">' . esc_textarea(get_option('rp_files', '')) . '</textarea>';
	submit_button('Save links');
	echo '</form>';
	printf('<p>Installations: <b>%d</b> &middot; active in 30 days: <b>%d</b> &middot; updates: <b>%d</b></p>',
		$totals->installs, $totals->active30, $totals->updates);
	rp_table_html('Downloads', array('File', 'Hits'), array_map(function ($r) { return array($r->file_key, $r->hits); }, $downloads));
	rp_table_html('Versions', array('Version', 'Installations'), array_map(function ($r) { return array($r->last_version, $r->n); }, $versions));
	rp_table_html('Installations (last 500)', array('Id', 'First seen (UTC)', 'Last seen (UTC)', 'Checks', 'Updates', 'Version'),
		array_map(function ($r) { return array($r->install_id, $r->first_seen, $r->last_seen, $r->checks, $r->updates, $r->last_version); }, $installs));
	echo '</div>';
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
