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
