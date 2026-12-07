<?php
/**
 * Uninstall Woo WhatsApp Cart Recovery.
 * Removes plugin settings, cron job and plugin tables.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

global $wpdb;

delete_option('wacr_settings');
delete_option('wacr_db_version');
wp_clear_scheduled_hook('wacr_process_due');

$recoveries_table = $wpdb->prefix . 'wacr_recoveries';
$logs_table = $wpdb->prefix . 'wacr_logs';
$wpdb->query("DROP TABLE IF EXISTS {$logs_table}");
$wpdb->query("DROP TABLE IF EXISTS {$recoveries_table}");
