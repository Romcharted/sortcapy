<?php
/**
 * Uninstall routine: removes everything SortCapy stored.
 *
 * Runs only when the plugin is deleted from wp-admin, after it was
 * deactivated (which already cancelled its Action Scheduler actions). Kept
 * dependency-free on purpose so that it works even if vendor/ is missing: the
 * names below mirror SortCapy\Db\Schema, SortCapy\Db\MetaMirror and the
 * option constants.
 *
 * @package SortCapy
 */

declare(strict_types=1);

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

foreach ( wp_roles()->role_objects as $sortcapy_role ) {
	$sortcapy_role->remove_cap( 'manage_sortcapy' );
	$sortcapy_role->remove_cap( 'review_sortcapy' );
}

foreach ( array( 'sortcapy_version', 'sortcapy_settings', 'sortcapy_api_keys', 'sortcapy_api_down_until', 'sortcapy_sources', 'sortcapy_db_version', 'sortcapy_db_migrating', 'sortcapy_webhook_secret' ) as $sortcapy_option ) {
	delete_option( $sortcapy_option );
}

// Decisions, feedback and bulk jobs tables.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- The plugin's own tables.
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}sortcapy_decisions" );
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}sortcapy_feedback" );
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}sortcapy_jobs" );
// phpcs:enable

// Mirror of the latest decision on comments, posts and users, and the state
// SortCapy keeps on held posts and accounts.
$sortcapy_meta_keys = array( '_sortcapy_label', '_sortcapy_confidence', '_sortcapy_status', '_sortcapy_decision_id', '_sortcapy_action', '_sortcapy_pending', '_sortcapy_attempts', '_sortcapy_notify_held', '_sortcapy_held', '_sortcapy_account', '_sortcapy_roles_before', '_sortcapy_registration', '_sortcapy_form_id' );
foreach ( array( 'comment', 'post', 'user' ) as $sortcapy_meta_type ) {
	foreach ( $sortcapy_meta_keys as $sortcapy_meta_key ) {
		delete_metadata( $sortcapy_meta_type, 0, $sortcapy_meta_key, '', true );
	}
}

// WP-Cron fallback of the background queue.
wp_unschedule_hook( 'sortcapy_classify' );
