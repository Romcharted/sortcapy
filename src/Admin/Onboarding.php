<?php
/**
 * State of the first-run setup assistant.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Admin;

use SortCapy\Settings\ApiKeyStore;
use SortCapy\Settings\Settings;

/**
 * Whether the setup assistant was finished or skipped, for the whole site:
 * one person usually sets SortCapy up for everyone.
 */
final class Onboarding {

	public const OPTION = 'sortcapy_onboarding';

	public const PENDING = 'pending';
	public const DONE    = 'done';
	public const SKIPPED = 'skipped';

	/**
	 * Builds the state.
	 *
	 * @param ApiKeyStore $keys Keys.
	 */
	public function __construct( private ApiKeyStore $keys ) {
	}

	/**
	 * Stored status.
	 */
	public function status(): string {
		$status = get_option( self::OPTION, self::PENDING );
		return in_array( $status, array( self::DONE, self::SKIPPED ), true ) ? $status : self::PENDING;
	}

	/**
	 * Whether the assistant still has to be offered: never finished nor
	 * skipped, no key set some other way (a constant, WP-CLI), and the
	 * WordPress AI connector not chosen.
	 */
	public function needed(): bool {
		return self::PENDING === $this->status() && ! $this->keys->any() && ! Settings::connector_selected();
	}

	/**
	 * Records the end of the assistant.
	 *
	 * @param string $status done or skipped.
	 * @throws \InvalidArgumentException On another value.
	 */
	public function finish( string $status ): void {
		if ( ! in_array( $status, array( self::DONE, self::SKIPPED, self::PENDING ), true ) ) {
			throw new \InvalidArgumentException( 'Unknown onboarding status.' );
		}
		update_option( self::OPTION, $status, false );
		if ( self::PENDING === $status ) {
			// Offered again (leaving the demo to add a key): so is the notice.
			delete_metadata( 'user', 0, Notices::DISMISSED_META, '', true );
		}
	}
}
