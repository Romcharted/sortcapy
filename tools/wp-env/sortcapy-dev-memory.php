<?php
/**
 * Plugin Name: SortCapy dev memory
 * Description: Development only (wp-env): raises PHP's memory limit before the plugins load.
 *
 * The wp-env images run PHP with 128 MB. WooCommerce plus the six form
 * plugins the form Sources are tested against (Forminator bundles its own
 * copy of Action Scheduler) need more while WordPress loads, including in the
 * WP-CLI commands wp-env itself runs on `start`. Must-use plugins load before
 * the plugins, which WP_MEMORY_LIMIT in wp-config.php is too late for there.
 *
 * @package SortCapy
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

if ( wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) ) < 512 * MB_IN_BYTES && -1 !== (int) ini_get( 'memory_limit' ) ) {
	ini_set( 'memory_limit', '512M' ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- Development sites only.
}
