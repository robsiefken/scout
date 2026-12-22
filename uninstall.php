<?php
/**
 * Remove the Scout data when the plugin is deleted.
 *
 * @package LiveScraperChatbot
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

// Options.
delete_option( 'lsc_settings' );
delete_option( 'lsc_db_version' );
delete_option( 'lsc_rotate_pos' );

// Feedback table.
$lsc_table = $wpdb->prefix . 'lsc_feedback';
$wpdb->query( "DROP TABLE IF EXISTS $lsc_table" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

// Cached page copies and rate limit counters.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_lsc\\_%' OR option_name LIKE '\\_transient\\_timeout\\_lsc\\_%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
