<?php
/**
 * Admin notices.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Admin;

use SortCapy\Capabilities;
use SortCapy\Jev\CircuitBreaker;
use SortCapy\Settings\ApiKeyStore;
use SortCapy\Settings\Settings;

/**
 * Tells the site owner when the stored key can no longer be decrypted (the
 * WordPress salts changed) or when the provider refused it, instead of
 * failing silently.
 */
final class Notices {

	/**
	 * Builds the notices.
	 *
	 * @param Settings       $settings   Settings.
	 * @param ApiKeyStore    $keys       Keys.
	 * @param Menu           $menu       Menu (to skip the settings screen, which shows its own alert).
	 * @param Onboarding     $onboarding Setup assistant state.
	 * @param CircuitBreaker $breaker    Breaker, open after a refused key.
	 */
	public function __construct(
		private Settings $settings,
		private ApiKeyStore $keys,
		private Menu $menu,
		private Onboarding $onboarding,
		private CircuitBreaker $breaker,
	) {
	}

	/**
	 * "The provider refused the key" while the breaker it opened is open, for
	 * managers, on every screen but the settings one.
	 */
	public function key_refused(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) || ! $this->breaker->is_key_refused() ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null !== $screen && $this->menu->is_settings_screen( $screen->id ) ) {
			return;
		}

		printf(
			'<div class="notice notice-error" data-sortcapy-notice="key-refused"><p>%s <a href="%s">%s</a></p></div>',
			esc_html(
				sprintf(
					/* translators: 1: provider name, 2: time of day. */
					__( '%1$s refused the SortCapy API key or account. Spam checks and sorting are paused until %2$s, then SortCapy tries again; new items wait for moderation meanwhile.', 'sortcapy' ),
					$this->breaker->provider() ?? __( 'The provider', 'sortcapy' ),
					(string) wp_date( (string) get_option( 'time_format', 'H:i' ), (int) $this->breaker->until() )
				)
			),
			esc_url( admin_url( 'admin.php?page=' . Menu::SETTINGS_SLUG ) ),
			esc_html__( 'Fix the key in SortCapy settings', 'sortcapy' )
		);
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
	 * "Finish setting up SortCapy" on the Plugins screen and the WordPress Dashboard,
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

		if ( 'network' === $description['source'] ) {
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html__( 'SortCapy cannot decrypt the network\'s API key, because the security keys changed. Spam checks and sorting are paused until a network administrator enters it again in Network Admin > SortCapy, or you save a key of your own.', 'sortcapy' )
			);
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
