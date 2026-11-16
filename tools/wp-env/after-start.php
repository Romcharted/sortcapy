<?php
/**
 * Runs after every `wp-env start` (lifecycle script, development tool only).
 *
 * Usage: wp eval-file after-start.php <wordpress.org plugin slug>...
 *
 * - Installs the given wordpress.org plugins and activates them: `slug` for
 *   the latest stable release, `slug@1.2.3` for a pinned version (the form
 *   plugins are pinned, so that the hooks SortCapy uses are tested against
 *   the versions docs/sources.md cites). WP-CLI is used instead of wp-env's "plugins" key because a
 *   zip URL names the plugin folder after the file (woocommerce.latest-stable/).
 * - Activates SortCapy.
 * - Silences WooCommerce's first-run onboarding so wp-admin and the E2E tests
 *   land where they are asked to.
 *
 * Idempotent. No strict_types declaration: `wp eval-file` runs this file
 * through eval(), where a declare() statement is a fatal error.
 *
 * @package SortCapy
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) ) {
	exit;
}

require_once ABSPATH . 'wp-admin/includes/plugin.php';

// "skip-sortcapy-setup" (test site only) marks SortCapy's setup assistant as
// skipped, as on a site already set up: the E2E tests of the assistant put
// it back to pending themselves.
$sortcapy_args = (array) ( $args ?? array() );
if ( in_array( 'skip-sortcapy-setup', $sortcapy_args, true ) ) {
	$sortcapy_args = array_values( array_diff( $sortcapy_args, array( 'skip-sortcapy-setup' ) ) );
	update_option( 'sortcapy_onboarding', 'skipped', false );
}

foreach ( $sortcapy_args as $sortcapy_arg ) {
	// "slug" installs the latest stable release, "slug@1.2.3" pins a version
	// (reinstalled when another one is present).
	$sortcapy_parts   = explode( '@', (string) $sortcapy_arg, 2 );
	$sortcapy_slug    = sanitize_key( $sortcapy_parts[0] );
	$sortcapy_version = isset( $sortcapy_parts[1] ) ? (string) preg_replace( '/[^0-9A-Za-z.\-]/', '', $sortcapy_parts[1] ) : '';
	$sortcapy_present = '';
	foreach ( get_plugins( '/' . $sortcapy_slug ) as $sortcapy_data ) {
		$sortcapy_present = (string) $sortcapy_data['Version'];
		break;
	}

	if ( '' === $sortcapy_present ) {
		$sortcapy_cmd = 'plugin install --activate ' . $sortcapy_slug . ( '' === $sortcapy_version ? '' : ' --version=' . $sortcapy_version );
	} elseif ( '' !== $sortcapy_version && $sortcapy_present !== $sortcapy_version ) {
		$sortcapy_cmd = 'plugin install --force --activate ' . $sortcapy_slug . ' --version=' . $sortcapy_version;
	} else {
		$sortcapy_cmd = 'plugin activate ' . $sortcapy_slug;
	}
	WP_CLI::runcommand( $sortcapy_cmd, array( 'exit_error' => true ) );
}//end foreach

if ( ! is_plugin_active( 'sortcapy/sortcapy.php' ) ) {
	WP_CLI::runcommand( 'plugin activate sortcapy', array( 'exit_error' => true ) );
}

if ( is_dir( WP_PLUGIN_DIR . '/woocommerce' ) ) {
	update_option( 'woocommerce_onboarding_profile', array( 'skipped' => true ) );
	update_option( 'woocommerce_task_list_hidden', 'yes' );
	update_option( 'woocommerce_coming_soon', 'no' );
	update_option( 'woocommerce_show_marketplace_suggestions', 'no' );
	delete_transient( '_wc_activation_redirect' );
}

// BuddyPress installed by WP-CLI only has its core and members components
// (its updater runs on the first wp-admin page): turn on the default ones
// plus groups, which create their tables. The register and activate pages
// are left to the community E2E fixture, as they replace wp-login.php's form.
if ( is_dir( WP_PLUGIN_DIR . '/buddypress' ) ) {
	foreach ( array( 'xprofile', 'settings', 'activity', 'notifications', 'groups' ) as $sortcapy_component ) {
		if ( ! function_exists( 'bp_is_active' ) || ! bp_is_active( $sortcapy_component ) ) {
			WP_CLI::runcommand( 'bp component activate ' . $sortcapy_component, array( 'exit_error' => false ) );
		}
	}
	delete_transient( '_bp_activation_redirect' );
	delete_transient( '_bp_is_new_install' );
}

// bbPress opens its welcome page after activation.
delete_transient( '_bbp_activation_redirect' );

// WPForms opens its welcome page after activation (class-welcome.php).
delete_transient( 'wpforms_activation_redirect' );
update_option( 'wpforms_activation_redirect', true );

WP_CLI::success( 'Environment ready.' );
