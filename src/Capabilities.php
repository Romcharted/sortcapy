<?php
/**
 * SortCapy capabilities.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy;

/**
 * Declares the plugin's capabilities and grants them to administrators.
 *
 * - manage_sortcapy: settings, API key, provider.
 * - review_sortcapy: review queue, corrections, bulk actions.
 */
final class Capabilities {

	public const MANAGE = 'manage_sortcapy';
	public const REVIEW = 'review_sortcapy';

	/**
	 * All capabilities owned by the plugin.
	 *
	 * @return list<string>
	 */
	public static function all(): array {
		return array( self::MANAGE, self::REVIEW );
	}

	/**
	 * Grants every capability to the administrator role.
	 */
	public function grant_to_administrators(): void {
		$role = get_role( 'administrator' );
		if ( null === $role ) {
			return;
		}
		foreach ( self::all() as $capability ) {
			$role->add_cap( $capability );
		}
	}

	/**
	 * Removes the capabilities from every role (used on uninstall).
	 */
	public function remove_from_all_roles(): void {
		foreach ( wp_roles()->role_objects as $role ) {
			foreach ( self::all() as $capability ) {
				$role->remove_cap( $capability );
			}
		}
	}
}
