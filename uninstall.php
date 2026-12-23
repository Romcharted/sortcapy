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
 * On a multisite network, every site is handled in turn, with its own choice
 * to keep its data. User meta and the network options (network key, network
 * bulk runs) are shared by the whole network: they go only when no site
 * keeps its data.
 *
 * @package SortCapy
 */

declare(strict_types=1);

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Removes SortCapy from the current site.
 *
 * Closures rather than functions: the tests include this file more than once.
 *
 * @return bool Whether the data was erased (false: the owner keeps it).
 */
$sortcapy_uninstall_site = static function (): bool {
	global $wpdb;

	// Scheduled work goes in every case: nothing may run without the plugin.
	foreach ( array( 'sortcapy_classify', 'sortcapy_recheck_pending', 'sortcapy_purge', 'sortcapy_purge_continue', 'sortcapy_bulk_batch', 'sortcapy_bulk_watchdog', 'sortcapy_form_webhook', 'sortcapy_stats_rollup', 'sortcapy_stats_rollup_continue', 'sortcapy_digest_send', 'sortcapy_usage_send' ) as $hook ) {
		wp_unschedule_hook( $hook );
	}
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( '', array(), 'sortcapy' );
	}

	$settings = get_option( 'sortcapy_settings', array() );
	if ( is_array( $settings ) && false === ( $settings['erase_on_uninstall'] ?? true ) ) {
		// The owner keeps the data for a later reinstall.
		return false;
	}

	// The integration role; its users keep their account and
	// lose its capabilities.
	remove_role( 'sortcapy_integration' );
	foreach ( wp_roles()->role_objects as $role ) {
		$role->remove_cap( 'manage_sortcapy' );
		$role->remove_cap( 'review_sortcapy' );
		$role->remove_cap( 'classify_sortcapy' );
	}

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- The plugin's own tables, options and meta.

	// Every option of the plugin, transients included: the sortcapy_ prefix is ours.
	$options = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( 'sortcapy_' ) . '%',
			$wpdb->esc_like( '_transient_sortcapy_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_sortcapy_' ) . '%'
		)
	);
	foreach ( $options as $option ) {
		delete_option( (string) $option );
	}

	// Decisions, feedback, bulk jobs, daily statistics, custom Source items
	// and the shadow model's answers.
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}sortcapy_shadow" );
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}sortcapy_decisions" );
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}sortcapy_feedback" );
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}sortcapy_jobs" );
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}sortcapy_stats_daily" );
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}sortcapy_items" );
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}sortcapy_itemmeta" );

	// Mirror of the latest decision on comments and posts, and the state
	// SortCapy keeps on held posts.
	foreach ( array( 'comment', 'post' ) as $meta_type ) {
		$table = _get_meta_table( $meta_type );
		if ( false === $table ) {
			continue;
		}
		$keys = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT meta_key FROM %i WHERE meta_key LIKE %s OR meta_key LIKE %s', $table, $wpdb->esc_like( '_sortcapy_' ) . '%', $wpdb->esc_like( 'sortcapy_' ) . '%' ) );
		foreach ( $keys as $meta_key ) {
			delete_metadata( $meta_type, 0, (string) $meta_key, '', true );
		}
	}

	// Action Scheduler keeps the history of finished and cancelled actions.
	$groups = $wpdb->prefix . 'actionscheduler_groups';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $groups ) ) ) === $groups ) {
		$group_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT group_id FROM {$wpdb->prefix}actionscheduler_groups WHERE slug = %s", 'sortcapy' ) );
		if ( $group_id > 0 ) {
			$wpdb->query( $wpdb->prepare( "DELETE l FROM {$wpdb->prefix}actionscheduler_logs l INNER JOIN {$wpdb->prefix}actionscheduler_actions a ON a.action_id = l.action_id WHERE a.group_id = %d", $group_id ) );
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}actionscheduler_actions WHERE group_id = %d", $group_id ) );
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}actionscheduler_groups WHERE group_id = %d", $group_id ) );
		}
	}
	// phpcs:enable

	return true;
};

/**
 * Removes the user meta of SortCapy: the state it keeps on held accounts, the
 * mirror of the latest decision and the per-user notices.
 */
$sortcapy_uninstall_users = static function (): void {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own meta.
	$keys = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s OR meta_key LIKE %s", $wpdb->esc_like( '_sortcapy_' ) . '%', $wpdb->esc_like( 'sortcapy_' ) . '%' ) );
	foreach ( $keys as $meta_key ) {
		delete_metadata( 'user', 0, (string) $meta_key, '', true );
	}
};

if ( ! is_multisite() ) {
	if ( $sortcapy_uninstall_site() ) {
		$sortcapy_uninstall_users();
	}
	return;
}

// Every site of every network, by pages of 100.
$sortcapy_kept   = false;
$sortcapy_offset = 0;
do {
	$sortcapy_sites = get_sites(
		array(
			'fields'  => 'ids',
			'number'  => 100,
			'offset'  => $sortcapy_offset,
			'orderby' => 'id',
		)
	);
	foreach ( $sortcapy_sites as $sortcapy_site ) {
		switch_to_blog( (int) $sortcapy_site );
		if ( ! $sortcapy_uninstall_site() ) {
			$sortcapy_kept = true;
		}
		restore_current_blog();
	}
	$sortcapy_offset += 100;
	$sortcapy_more    = count( $sortcapy_sites ) === 100;
} while ( $sortcapy_more );

if ( ! $sortcapy_kept ) {
	$sortcapy_uninstall_users();

	// The network key, its provider and the network bulk runs, shared by
	// every site like the user meta.
	$sortcapy_networks = get_networks( array( 'fields' => 'ids' ) );
	foreach ( is_array( $sortcapy_networks ) ? $sortcapy_networks : array() as $sortcapy_network ) {
		foreach ( array( 'sortcapy_network_api_keys', 'sortcapy_network_settings', 'sortcapy_network_bulk_runs' ) as $sortcapy_option ) {
			delete_network_option( (int) $sortcapy_network, $sortcapy_option );
		}
	}
}
