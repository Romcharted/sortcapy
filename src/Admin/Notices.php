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
	 * @param Settings    $settings   Settings.
	 * @param ApiKeyStore $keys       Keys.
	 * @param Menu        $menu       Menu (to skip the settings screen, which shows its own alert).
	 * @param Onboarding  $onboarding Setup assistant state.
	 */
	public function __construct(
		private Settings $settings,
		private ApiKeyStore $keys,
		private Menu $menu,
		private Onboarding $onboarding,
	) {
	}

	/**
	 * The admin-post action that hides the setup notice for the current user.
	 */
	public const DISMISS_ACTION = 'sortcapy_dismiss_setup';

	/**
	 * User meta set when the setup notice was dismissed.
	 */
	public const DISMISSED_META = 'sortcapy_setup_notice_dismissed';

	/**
	 * "Finish setting up SortCapy" on the Plugins screen and the Dashboard,
	 * for managers, until the assistant is finished or skipped. Never on the
	 * SortCapy screens, which show the assistant itself.
	 */
	public function setup(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) || ! $this->onboarding->needed() || '1' === get_user_meta( get_current_user_id(), self::DISMISSED_META, true ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null === $screen || ! in_array( $screen->id, array( 'plugins', 'dashboard' ), true ) ) {
			return;
		}

		printf(
			'<div class="notice notice-info" data-sortcapy-notice="setup"><p><strong>%s</strong> %s</p><p><a class="button button-primary" href="%s">%s</a> <a class="button-link" href="%s">%s</a></p></div>',
			esc_html__( 'Finish setting up SortCapy.', 'sortcapy' ),
			esc_html__( 'Choose a provider and add your API key in two minutes, or explore the demo first.', 'sortcapy' ),
			esc_url( admin_url( 'admin.php?page=' . Menu::SLUG ) ),
			esc_html__( 'Open the setup assistant', 'sortcapy' ),
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::DISMISS_ACTION ), self::DISMISS_ACTION ) ),
			esc_html__( 'Dismiss', 'sortcapy' )
		);
	}

	/**
	 * Hides the setup notice for the current user, then goes back.
	 */
	public function dismiss_setup(): void {
		check_admin_referer( self::DISMISS_ACTION );
		if ( current_user_can( Capabilities::MANAGE ) ) {
			update_user_meta( get_current_user_id(), self::DISMISSED_META, '1' );
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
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
			esc_html__( 'SortCapy cannot decrypt its saved API key, because the site\'s security keys changed. Spam checks and sorting are paused until you enter the key again.', 'sortcapy' ),
			esc_url( admin_url( 'admin.php?page=' . Menu::SETTINGS_SLUG ) ),
			esc_html__( 'Open SortCapy settings', 'sortcapy' )
		);
	}
}
