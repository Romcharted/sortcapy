<?php
/**
 * Uninstall routine: removes SortCapy's capabilities and options.
 *
 * Runs only when the plugin is deleted from wp-admin. Kept dependency-free on
 * purpose so that it works even if vendor/ is missing.
 *
 * @package SortCapy
 */

declare(strict_types=1);

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

foreach ( wp_roles()->role_objects as $sortcapy_role ) {
	$sortcapy_role->remove_cap( 'manage_sortcapy' );
	$sortcapy_role->remove_cap( 'review_sortcapy' );
}

delete_option( 'sortcapy_version' );
delete_option( 'sortcapy_settings' );
delete_option( 'sortcapy_api_keys' );
delete_option( 'sortcapy_api_down_until' );
