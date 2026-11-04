<?php
/**
 * Plugin Name: SortCapy E2E fixture
 * Description: Test environment only (mapped by .wp-env.test.json). Prints a standard admin notice when ?sortcapy-e2e-notice=1, so the E2E tests can check that SortCapy's styles leave wp-admin notices untouched.
 * License: GPL-2.0-or-later
 *
 * @package SortCapy
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

add_action(
	'admin_notices',
	static function (): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only test switch.
		if ( ! isset( $_GET['sortcapy-e2e-notice'] ) ) {
			return;
		}
		echo '<div class="notice notice-warning is-dismissible" id="sortcapy-e2e-notice"><p>SortCapy E2E notice.</p></div>';
	}
);
