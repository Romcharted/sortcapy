<?php
/**
 * Uninstall routine: removes everything SortCapy stored, unless the site
 * owner chose to keep the data (SortCapy > Settings > Data, "Delete all
 * SortCapy data when the plugin is deleted", on by default).
 *
 * Runs only when the plugin is deleted from wp-admin, after it was
 * deactivated (which already cancelled its Action Scheduler actions). Kept
 * dependency-free on purpose so that it works even if vendor/ is missing: the
 * names below mirror SortCapy\Db\Schema, SortCapy\Db\MetaMirror, the option
 * constants and SortCapy\Settings\Settings::ERASE_ON_UNINSTALL.
 *
 * @package SortCapy
 */

declare(strict_types=1);

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

// Scheduled work goes in every case: nothing may run without the plugin.
foreach ( array( 'sortcapy_classify', 'sortcapy_recheck_pending', 'sortcapy_purge', 'sortcapy_purge_continue', 'sortcapy_bulk_batch', 'sortcapy_bulk_watchdog', 'sortcapy_form_webhook', 'sortcapy_stats_rollup', 'sortcapy_stats_rollup_continue' ) as $sortcapy_hook ) {
	wp_unschedule_hook( $sortcapy_hook );
}
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( '', array(), 'sortcapy' );
}

$sortcapy_settings = get_option( 'sortcapy_settings', array() );
if ( is_array( $sortcapy_settings ) && false === ( $sortcapy_settings['erase_on_uninstall'] ?? true ) ) {
	// The owner keeps the data for a later reinstall.
	return;
}

foreach ( wp_roles()->role_objects as $sortcapy_role ) {
	$sortcapy_role->remove_cap( 'manage_sortcapy' );
	$sortcapy_role->remove_cap( 'review_sortcapy' );
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- The plugin's own tables, options and meta.

// Every option of the plugin, transients included: the sortcapy_ prefix is ours.
$sortcapy_options = $wpdb->get_col(
	$wpdb->prepare(
		"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( 'sortcapy_' ) . '%',
		$wpdb->esc_like( '_transient_sortcapy_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_sortcapy_' ) . '%'
	)
);
foreach ( $sortcapy_options as $sortcapy_option ) {
	delete_option( (string) $sortcapy_option );
}

// Decisions, feedback, bulk jobs and daily statistics tables.
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}sortcapy_decisions" );
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}sortcapy_feedback" );
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}sortcapy_jobs" );
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}sortcapy_stats_daily" );

// Mirror of the latest decision on comments, posts and users, the state
// SortCapy keeps on held posts and accounts, and per-user notices.
foreach ( array( 'comment', 'post', 'user' ) as $sortcapy_meta_type ) {
	$sortcapy_table = _get_meta_table( $sortcapy_meta_type );
	if ( false === $sortcapy_table ) {
		continue;
	}
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core meta table name.
	$sortcapy_keys = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$sortcapy_table} WHERE meta_key LIKE %s OR meta_key LIKE %s", $wpdb->esc_like( '_sortcapy_' ) . '%', $wpdb->esc_like( 'sortcapy_' ) . '%' ) );
	foreach ( $sortcapy_keys as $sortcapy_meta_key ) {
		delete_metadata( $sortcapy_meta_type, 0, (string) $sortcapy_meta_key, '', true );
	}
}

// Action Scheduler keeps the history of finished and cancelled actions.
$sortcapy_groups = $wpdb->prefix . 'actionscheduler_groups';
if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $sortcapy_groups ) ) ) === $sortcapy_groups ) {
	$sortcapy_group_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT group_id FROM {$wpdb->prefix}actionscheduler_groups WHERE slug = %s", 'sortcapy' ) );
	if ( $sortcapy_group_id > 0 ) {
		$wpdb->query( $wpdb->prepare( "DELETE l FROM {$wpdb->prefix}actionscheduler_logs l INNER JOIN {$wpdb->prefix}actionscheduler_actions a ON a.action_id = l.action_id WHERE a.group_id = %d", $sortcapy_group_id ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}actionscheduler_actions WHERE group_id = %d", $sortcapy_group_id ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}actionscheduler_groups WHERE group_id = %d", $sortcapy_group_id ) );
	}
}
// phpcs:enable
