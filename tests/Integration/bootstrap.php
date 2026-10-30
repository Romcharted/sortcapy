<?php
/**
 * Integration test bootstrap: loads the WordPress test suite shipped by wp-env
 * (WP_TESTS_DIR) through yoast/wp-test-utils, with SortCapy loaded as a
 * must-use plugin so that every test starts from a known state.
 *
 * Run with `npm run test:integration` (inside the wp-env test environment).
 *
 * @package SortCapy
 */

declare(strict_types=1);

use Yoast\WPTestUtils\WPIntegration;

$sortcapy_root = dirname( __DIR__, 2 );

require_once $sortcapy_root . '/vendor/yoast/wp-test-utils/src/WPIntegration/bootstrap-functions.php';

$sortcapy_tests_dir = WPIntegration\get_path_to_wp_test_dir();
if ( false === $sortcapy_tests_dir ) {
	echo 'WP_TESTS_DIR is not set: run the integration tests with `npm run test:integration`.' . PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI output.
	exit( 1 );
}

require_once $sortcapy_tests_dir . 'includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function () use ( $sortcapy_root ): void {
		require $sortcapy_root . '/sortcapy.php';
	}
);

WPIntegration\bootstrap_it();
