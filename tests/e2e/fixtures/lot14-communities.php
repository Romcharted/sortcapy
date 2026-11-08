<?php
/**
 * Lot 14 E2E fixture, run with `wp eval-file`:
 *
 * - `setup` opens registrations, adds BuddyPress' register and activate
 *   pages, creates a forum and a member (lot14member / password) and prints
 *   {forum, forum_url, activity_url, register_url, member};
 * - `teardown` closes registrations, removes those pages (they replace
 *   wp-login.php's registration form, which the lot 6 tests use) and what
 *   the tests created;
 * - `status <post id>` prints the status of a topic or reply;
 * - `latest-topic` prints {id, status} of the newest topic;
 * - `latest-activity <user id>` prints {id, is_spam, held} of the member's
 *   newest activity;
 * - `signup <login>` prints {id, state} of a pending sign-up.
 *
 * No strict_types declaration: `wp eval-file` runs this file through
 * eval(), where a declare() statement is a fatal error.
 *
 * @package SortCapy
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) ) {
	exit;
}

$sortcapy_args = (array) ( $args ?? array() );
$sortcapy_task = (string) ( $sortcapy_args[0] ?? '' );

const SORTCAPY_LOT14_FORUM  = 'Gardening help (lot 14)';
const SORTCAPY_LOT14_MEMBER = 'lot14member';
const SORTCAPY_LOT14_PAGES  = 'sortcapy_e2e_lot14_pages';

/**
 * Prints a JSON answer.
 *
 * @param array<string, mixed> $data Data.
 */
function sortcapy_lot14_print( array $data ): void {
	echo wp_json_encode( $data );
}

if ( 'setup' === $sortcapy_task ) {
	update_option( 'users_can_register', 1 );
	// Pages BuddyPress adds for registration, removed by teardown.
	$sortcapy_before = bp_core_get_directory_page_ids( 'all' );
	bp_core_add_page_mappings( bp_get_option( 'bp-active-components' ), 'keep' );
	$sortcapy_after = bp_core_get_directory_page_ids( 'all' );
	update_option( SORTCAPY_LOT14_PAGES, array_values( array_diff( $sortcapy_after, $sortcapy_before ) ), false );
	flush_rewrite_rules( false );

	$sortcapy_forum = get_posts(
		array(
			'post_type'   => bbp_get_forum_post_type(),
			'title'       => SORTCAPY_LOT14_FORUM,
			'numberposts' => 1,
			'fields'      => 'ids',
		)
	);
	$sortcapy_forum = $sortcapy_forum ? (int) $sortcapy_forum[0] : (int) bbp_insert_forum(
		array(
			'post_title'   => SORTCAPY_LOT14_FORUM,
			'post_content' => 'Questions about vegetables, flowers and compost.',
		)
	);

	$sortcapy_member = get_user_by( 'login', SORTCAPY_LOT14_MEMBER );
	$sortcapy_member = $sortcapy_member ? (int) $sortcapy_member->ID : (int) wp_insert_user(
		array(
			'user_login'   => SORTCAPY_LOT14_MEMBER,
			'user_pass'    => 'password',
			'user_email'   => 'lot14member@example.org',
			'display_name' => 'Jane Gardener',
			'role'         => 'subscriber',
		)
	);
	bbp_set_user_role( $sortcapy_member, bbp_get_participant_role() );

	// Decisions of earlier runs would fill the review queue.
	global $wpdb;
	$wpdb->query( "DELETE FROM {$wpdb->prefix}sortcapy_decisions WHERE source IN ( 'forums', 'activity', 'bp_signups' )" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture.

	sortcapy_lot14_print(
		array(
			'forum'        => $sortcapy_forum,
			'forum_url'    => (string) get_permalink( $sortcapy_forum ),
			'activity_url' => (string) bp_get_activity_directory_permalink(),
			'register_url' => (string) bp_get_signup_page(),
			'member'       => $sortcapy_member,
		)
	);
	return;
}

if ( 'teardown' === $sortcapy_task ) {
	update_option( 'users_can_register', 0 );
	$sortcapy_created = (array) get_option( SORTCAPY_LOT14_PAGES, array() );
	$sortcapy_pages   = (array) bp_get_option( 'bp-pages', array() );
	foreach ( $sortcapy_pages as $sortcapy_component => $sortcapy_page ) {
		if ( in_array( (int) $sortcapy_page, array_map( 'intval', $sortcapy_created ), true ) ) {
			wp_delete_post( (int) $sortcapy_page, true );
			unset( $sortcapy_pages[ $sortcapy_component ] );
		}
	}
	bp_update_option( 'bp-pages', $sortcapy_pages );
	delete_option( SORTCAPY_LOT14_PAGES );
	flush_rewrite_rules( false );

	foreach ( get_posts(
		array(
			'post_type'   => array( bbp_get_forum_post_type(), bbp_get_topic_post_type(), bbp_get_reply_post_type() ),
			'post_status' => array_keys( get_post_stati() ),
			'numberposts' => -1,
			'fields'      => 'ids',
		)
	) as $sortcapy_post ) {
		wp_delete_post( (int) $sortcapy_post, true );
	}
	$sortcapy_member = get_user_by( 'login', SORTCAPY_LOT14_MEMBER );
	if ( $sortcapy_member ) {
		bp_activity_delete( array( 'user_id' => (int) $sortcapy_member->ID ) );
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( (int) $sortcapy_member->ID );
	}
	$sortcapy_signups = BP_Signup::get( array( 'usersearch' => 'lot14' ) );
	BP_Signup::delete( wp_list_pluck( $sortcapy_signups['signups'], 'signup_id' ) );
	sortcapy_lot14_print( array( 'done' => true ) );
	return;
}

if ( 'latest-topic' === $sortcapy_task ) {
	global $wpdb;
	$sortcapy_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(ID) FROM {$wpdb->posts} WHERE post_type = %s", bbp_get_topic_post_type() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture.
	sortcapy_lot14_print(
		array(
			'id'     => $sortcapy_id,
			'status' => (string) get_post_status( $sortcapy_id ),
		)
	);
	return;
}

if ( 'latest-activity' === $sortcapy_task ) {
	$sortcapy_found = bp_activity_get(
		array(
			'filter'   => array( 'user_id' => (int) ( $sortcapy_args[1] ?? 0 ) ),
			'spam'     => 'all',
			'per_page' => 1,
		)
	);
	$sortcapy_activity = $sortcapy_found['activities'][0] ?? null;
	sortcapy_lot14_print(
		array(
			'id'      => $sortcapy_activity ? (int) $sortcapy_activity->id : 0,
			'is_spam' => $sortcapy_activity ? (int) $sortcapy_activity->is_spam : 0,
			'held'    => $sortcapy_activity ? '1' === (string) bp_activity_get_meta( (int) $sortcapy_activity->id, '_sortcapy_held', true ) : false,
		)
	);
	return;
}

if ( 'signup' === $sortcapy_task ) {
	$sortcapy_found  = BP_Signup::get( array( 'user_login' => (string) ( $sortcapy_args[1] ?? '' ) ) );
	$sortcapy_signup = $sortcapy_found['signups'][0] ?? null;
	sortcapy_lot14_print(
		array(
			'id'    => $sortcapy_signup ? (int) $sortcapy_signup->signup_id : 0,
			'state' => $sortcapy_signup && is_array( $sortcapy_signup->meta ) ? (string) ( $sortcapy_signup->meta['sortcapy_state'] ?? '' ) : '',
		)
	);
	return;
}

WP_CLI::error( 'Unknown task.' );
