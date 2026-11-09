<?php
/**
 * Runs after `npm run env:multisite:start` (lifecycle script, development
 * tool only): a small network on :8891 to look at SortCapy on multisite.
 *
 * - Activates SortCapy for the whole network.
 * - Creates two more sites: /shop/ and /community/.
 * - Gives the main site and /shop/ a test key that only the E2E Jev mock
 *   accepts (mapped as a must-use plugin: nothing leaves the container),
 *   then classifies a few comments on each, so that Network Admin >
 *   SortCapy has something to count. /community/ stays without a key.
 *
 * Idempotent. No strict_types declaration: `wp eval-file` runs this file
 * through eval(), where a declare() statement is a fatal error.
 *
 * @package SortCapy
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! is_multisite() ) {
	exit;
}

require_once ABSPATH . 'wp-admin/includes/plugin.php';

if ( ! is_plugin_active_for_network( 'sortcapy/sortcapy.php' ) ) {
	WP_CLI::runcommand( 'plugin activate sortcapy --network', array( 'exit_error' => true ) );
}
if ( ! class_exists( \SortCapy\Plugin::class ) ) {
	// Just activated, in another process: run again with SortCapy loaded.
	WP_CLI::runcommand(
		'eval-file wp-content/plugins/sortcapy/tools/wp-env/multisite.php',
		array(
			'exit_error' => true,
			'launch'     => true,
		)
	);
	return;
}

$sortcapy_network = get_network();
$sortcapy_sites   = array( get_main_site_id() );
foreach ( array(
	'shop'      => 'Capy Shop',
	'community' => 'Capy Community',
) as $sortcapy_slug => $sortcapy_title ) {
	$sortcapy_path = '/' . $sortcapy_slug . '/';
	$sortcapy_id   = get_blog_id_from_url( $sortcapy_network->domain, $sortcapy_path );
	if ( 0 === $sortcapy_id ) {
		$sortcapy_id = wp_insert_site(
			array(
				'domain'  => $sortcapy_network->domain,
				'path'    => $sortcapy_path,
				'title'   => $sortcapy_title,
				'user_id' => 1,
			)
		);
		if ( is_wp_error( $sortcapy_id ) ) {
			WP_CLI::error( $sortcapy_id->get_error_message() );
		}
	}
	$sortcapy_sites[] = (int) $sortcapy_id;
}

// A key the E2E mock accepts, never a real one; then a few comments.
$sortcapy_comments = array(
	'Lovely capybara photos, thank you for sharing them.',
	'Cheap watches and pills, visit my site now: spam spam spam.',
	'sortcapy-e2e-unsure I am not sure what to make of this.',
);
foreach ( array_slice( $sortcapy_sites, 0, 2 ) as $sortcapy_site ) {
	switch_to_blog( $sortcapy_site );
	update_option( 'sortcapy_onboarding', 'skipped', false );
	$sortcapy_container = \SortCapy\Plugin::instance()->container();
	$sortcapy_keys      = $sortcapy_container->get( \SortCapy\Settings\ApiKeyStore::class );
	if ( \SortCapy\Settings\KeySource::None === $sortcapy_keys->source( \SortCapy\Jev\ProviderId::OpenRouter ) ) {
		$sortcapy_keys->save( \SortCapy\Jev\ProviderId::OpenRouter, 'sk-e2e-valid-multisite-dev' );
	}
	$sortcapy_url = home_url( '/' );
	$sortcapy_ids = array();
	if ( ! get_option( 'sortcapy_dev_multisite_seeded' ) ) {
		update_option( 'sortcapy_dev_multisite_seeded', 1, false );
		$sortcapy_post = (int) wp_insert_post(
			array(
				'post_title'   => 'Capybaras at the pond',
				'post_content' => 'Notes from a quiet afternoon.',
				'post_status'  => 'publish',
			)
		);
		foreach ( $sortcapy_comments as $sortcapy_text ) {
			$sortcapy_ids[] = (int) wp_insert_comment(
				array(
					'comment_post_ID'      => $sortcapy_post,
					'comment_content'      => $sortcapy_text,
					'comment_author'       => 'Visitor',
					'comment_author_email' => 'visitor@example.org',
					'comment_approved'     => 0,
				)
			);
		}
	}//end if
	restore_current_blog();
	if ( array() !== $sortcapy_ids ) {
		WP_CLI::runcommand(
			'sortcapy classify comments ' . implode( ' ', $sortcapy_ids ) . ' --url=' . $sortcapy_url,
			array(
				'exit_error' => false,
				'launch'     => true,
			)
		);
	}
}//end foreach

WP_CLI::success( 'Network ready: ' . network_admin_url( 'admin.php?page=sortcapy-network' ) );
