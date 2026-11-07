<?php
/**
 * Refuses writes to real content in demo mode.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Rest;

use SortCapy\Settings\Settings;
use WP_Error;

/**
 * In demo mode the admin answers its own requests with sample data (an
 * apiFetch middleware). This guard is the server-side safety net: should a
 * request get through anyway, the routes that act on real content (review
 * actions, bulk jobs) answer 409 and change nothing.
 */
final class DemoGuard {

	/**
	 * Builds the guard.
	 *
	 * @param Settings $settings Settings (demo mode).
	 */
	public function __construct( private Settings $settings ) {
	}

	/**
	 * The error to return in demo mode, or null.
	 */
	public function refusal(): ?WP_Error {
		if ( ! $this->settings->demo() ) {
			return null;
		}
		return new WP_Error(
			'sortcapy_demo_mode',
			__( 'SortCapy is in demo mode: nothing on your site is changed. Add an API key to sort real content.', 'sortcapy' ),
			array( 'status' => 409 )
		);
	}
}
