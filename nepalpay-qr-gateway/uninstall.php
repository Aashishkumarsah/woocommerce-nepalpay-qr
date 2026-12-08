<?php
/**
 * Uninstall handler for NEPALPAY Dynamic QR Gateway.
 * Removes plugin options and optionally drops custom transaction table if opted in via filter.
 */

defined('WP_UNINSTALL_PLUGIN') || exit;

wp_clear_scheduled_hook('nepalpay_qr_reconcile_pending');

delete_option('nepalpay_qr_settings');
delete_option('nepalpay_qr_db_version');
delete_option('nepalpay_qr_rewrite_version');
delete_option('nepalpay_qr_last_error');
delete_option('nepalpay_qr_recent_errors');
delete_option('woocommerce_nepalpay_qr_settings');

if (apply_filters('nepalpay_qr_drop_table_on_uninstall', false)) {
    global $wpdb;
    $table_name = $wpdb->prefix . 'nepalpay_qr_transactions';
    $wpdb->query("DROP TABLE IF EXISTS {$table_name}"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}
