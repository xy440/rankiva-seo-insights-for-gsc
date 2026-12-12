<?php
/**
 * Uninstall script — runs when the plugin is deleted (not just deactivated).
 *
 * @package Rankiva
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

/**
 * Remove all Rankiva data for the current site.
 */
function scso_uninstall_site() {
    global $wpdb;

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}scso_metrics");
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}scso_keywords");

    $options = [
        'scso_gsc_token', 'scso_gsc_property', 'scso_gsc_email',
        'scso_gsc_account_id', 'scso_gsc_account_email', 'scso_gsc_binding',
        'scso_sync_state', 'scso_activation_redirect', 'scso_last_sync_time',
        'scso_use_proxy', 'scso_oauth_client_id', 'scso_oauth_client_secret',
        'scso_db_version', 'scso_audit_cache', 'scso_digest_enabled',
        'scso_first_sync_time', 'scso_review_dismissed',
    ];
    foreach ($options as $option) {
        delete_option($option);
    }

    delete_transient('scso_sync_lock');
    delete_transient('scso_audit_lock');
    delete_transient('scso_hide_dev_warning');
    delete_transient('scso_sync_error');

    wp_clear_scheduled_hook('scso_run_sync_batch');
    wp_clear_scheduled_hook('scso_auto_sync');
    wp_clear_scheduled_hook('scso_weekly_digest');
}

scso_uninstall_site();

if (is_multisite()) {
    foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $scso_site_id) {
        switch_to_blog($scso_site_id);
        scso_uninstall_site();
        restore_current_blog();
    }
}
