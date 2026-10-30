<?php
/**
 * Runs after every `wp-env start` (lifecycle script, development tool only).
 *
 * Usage: wp eval-file after-start.php <wordpress.org plugin slug>...
 *
 * - Installs the given wordpress.org plugins (latest stable release) and
 *   activates them. WP-CLI is used instead of wp-env's "plugins" key because a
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

foreach ( (array) ( $args ?? array() ) as $sortcapy_slug ) {
	$sortcapy_slug = sanitize_key( (string) $sortcapy_slug );
	$sortcapy_cmd  = is_dir( WP_PLUGIN_DIR . '/' . $sortcapy_slug ) ? 'plugin activate ' : 'plugin install --activate ';
	WP_CLI::runcommand( $sortcapy_cmd . $sortcapy_slug, array( 'exit_error' => true ) );
}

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

WP_CLI::success( 'Environment ready.' );
