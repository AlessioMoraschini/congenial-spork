<?php
// Runs only when the plugin is deleted from the WordPress admin: removes its tables and settings.
if (!defined('WP_UNINSTALL_PLUGIN')) {
	exit;
}
global $wpdb;
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}release_pulse_downloads");
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}release_pulse_installs");
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}release_pulse_hits");
delete_option('rp_files');
delete_option('rp_db_version');
