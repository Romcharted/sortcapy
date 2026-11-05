<?php
/**
 * Admin notices.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Admin;

use SortCapy\Capabilities;
use SortCapy\Settings\ApiKeyStore;
use SortCapy\Settings\Settings;

/**
 * Tells the site owner when the stored key can no longer be decrypted (the
 * WordPress salts changed), instead of failing silently.
 */
final class Notices {

	/**
	 * Builds the notices.
	 *
	 * @param Settings    $settings Settings.
	 * @param ApiKeyStore $keys     Keys.
	 * @param Menu        $menu     Menu (to skip the settings screen, which shows its own alert).
	 */
	public function __construct(
		private Settings $settings,
		private ApiKeyStore $keys,
		private Menu $menu,
	) {
	}

	/**
	 * Prints the notice when needed.
	 */
	public function undecryptable_key(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null !== $screen && $this->menu->is_settings_screen( $screen->id ) ) {
			return;
		}

		$description = $this->keys->describe( $this->settings->provider() );
		if ( 'undecryptable' !== $description['status'] ) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p>%s <a href="%s">%s</a></p></div>',
			esc_html__( 'SortCapy cannot decrypt its saved API key, because the site\'s security keys changed. Classification is paused until you enter the key again.', 'sortcapy' ),
			esc_url( admin_url( 'admin.php?page=' . Menu::SETTINGS_SLUG ) ),
			esc_html__( 'Open SortCapy settings', 'sortcapy' )
		);
	}
}
