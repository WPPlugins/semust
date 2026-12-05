<?php
/**
 * SEMUST SEO Plugin Uninstall
 *
 * Cleans up all plugin data when user deletes the plugin.
 * This file is called automatically by WordPress when plugin is deleted.
 *
 * @package SEMUST
 */

// Exit if accessed directly or not called by WordPress uninstall
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// Delete plugin options
delete_option('semust_api_key');
delete_option('semust_settings');

// Delete any transients created by the plugin
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Required for cleanup during uninstall, no caching needed
$wpdb->query(
    $wpdb->prepare(
        "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
        '_transient_semust_%',
        '_transient_timeout_semust_%'
    )
);

// Clear any scheduled cron events
wp_clear_scheduled_hook('semust_daily_cleanup');
wp_clear_scheduled_hook('semust_llms_scheduled_regenerate');

// Delete llms.txt specific options
delete_option('semust_llms_content');
delete_option('semust_llms_full_content');
delete_option('semust_llms_log');
delete_option('semust_llms_last_generated');
delete_option('semust_llms_cron_status');
delete_option('semust_llms_working_urls');
delete_option('semust_llms_working_processed');
delete_option('semust_wizard_completed');

// Heading fixer audit trail
delete_option('semust_heading_changes');

// These two were written by the plugin but missing from this list, so they
// survived uninstall.
delete_option('semust_webhooks');
delete_option('semust_llms_homepage_data');

// 1.8: one-click connect, Sera mode and the change journal.
foreach (['semust_api_key_hash', 'semust_api_key_last4', 'semust_connect_consent', 'semust_sera_mode',
          'semust_sera_key_hash', 'semust_sera_key_last4', 'semust_sera_daily_cap', 'semust_sera_today',
          'semust_sera_permissions', 'semust_sera_permissions_log', 'semust_sera_decisions',
          'semust_sera_panel', 'semust_sera_notify', 'semust_site_changes',
          'semust_redirects', 'semust_site_settings'] as $semust_option) {
    delete_option($semust_option);
}
// The journal only means something to this plugin; the changes themselves stay on the pages.
delete_post_meta_by_key('_semust_changes');
delete_post_meta_by_key('_semust_sera_locked');
delete_post_meta_by_key('_semust_aioseo_row');
delete_post_meta_by_key('_semust_schema');
delete_post_meta_by_key('_semust_sera_article');
delete_metadata('user', 0, 'semust_sera_notice_dismissed', '', true);
delete_metadata('user', 0, 'semust_profiles', '', true);
