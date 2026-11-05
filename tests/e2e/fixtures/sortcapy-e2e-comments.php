<?php
/**
 * Plugin Name: SortCapy E2E comments
 * Description: Test environment only (mapped by .wp-env.test.json). The E2E tests post several comments from the same address within seconds: WordPress' comment flood check is turned off so that each one reaches SortCapy.
 * License: GPL-2.0-or-later
 *
 * @package SortCapy
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// PHPUnit runs on the same site and has its own setup.
if ( defined( 'DIR_TESTDATA' ) ) {
	return;
}

add_filter( 'wp_is_comment_flood', '__return_false', 99 );
