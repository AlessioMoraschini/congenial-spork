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
delete_option('rp_filter_bots');
delete_option('rp_dedupe_minutes');
delete_option('rp_filtered');
$wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_rp\_d\_%' OR option_name LIKE '\_transient\_timeout\_rp\_d\_%'");
