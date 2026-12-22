<?php
/**
 * The weekly summary e-mail.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Digest;

use SortCapy\Admin\Menu;
use SortCapy\Jev\Clock;
use SortCapy\Settings\Settings;
use WP_User;

/**
 * Builds and sends the weekly summary.
 *
 * - One e-mail per recipient, in their language, with their own unsubscribe
 *   link; the figures are read again in that language (Source names).
 * - HTML in the SortCapy design and a plain-text part (`multipart/
 *   alternative`), the logo embedded in the message (`wp_mail()` `$embeds`,
 *   WordPress 6.9+): no remote image, nothing that tells when it is opened.
 * - The From address and name stay the site's (or its SMTP plugin's).
 *
 * @phpstan-import-type Figures from WeeklyFigures
 */
final class WeeklySummary {

	/**
	 * Content-ID of the embedded logo.
	 */
	public const LOGO_CID = 'sortcapy-logo';

	/**
	 * The logo, relative to the plugin folder (the only image of the e-mail).
	 */
	public const LOGO_FILE = 'images/email-logo.png';

	/**
	 * Builds the service.
	 *
	 * @param DigestStore     $store       Setting and last send.
	 * @param DigestScheduler $scheduler   Dates and background send.
	 * @param WeeklyFigures   $figures     Figures.
	 * @param Problems        $problems    Problems.
	 * @param DigestRenderer  $renderer    HTML and text.
	 * @param Unsubscribe     $unsubscribe Unsubscribe links.
	 * @param Settings        $settings    Demo mode.
	 * @param Clock           $clock       Clock.
	 */
	public function __construct(
		private DigestStore $store,
		private DigestScheduler $scheduler,
		private WeeklyFigures $figures,
		private Problems $problems,
		private DigestRenderer $renderer,
		private Unsubscribe $unsubscribe,
		private Settings $settings,
		private Clock $clock,
	) {
	}

	/**
	 * First day of the last finished week (the one the latest send covered,
	 * or would have).
	 */
	public function last_week(): string {
		return $this->scheduler->schedule()->last_week( (int) $this->clock->now() );
	}

	/**
	 * The e-mail for one person, in the current language.
	 *
	 * @param WP_User|null $user  Recipient (their unsubscribe link), or null.
	 * @param bool         $test  A test send.
	 * @param bool         $embed Whether the logo is the embedded image (an e-mail) or its URL (a preview).
	 * @param string|null  $first First day of the week; the last finished week by default.
	 * @return array{subject: string, preheader: string, html: string, text: string, figures: array<string, mixed>}
	 */
	public function compose( ?WP_User $user, bool $test = false, bool $embed = true, ?string $first = null ): array {
		$first   = $first ?? $this->last_week();
		$figures = $this->settings->demo()
			? WeeklyFigures::sample( $first, (int) $this->clock->now() )
			: $this->figures->week( $first );
		$listed  = null !== $user && in_array( (int) $user->ID, $this->store->get()->recipients, true );

		$links = array(
			'site_name'       => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
			'site_url'        => home_url( '/' ),
			'review_url'      => admin_url( 'admin.php?page=' . Menu::REVIEW_SLUG ),
			'dashboard_url'   => admin_url( 'admin.php?page=' . Menu::SLUG ),
			'settings_url'    => admin_url( 'admin.php?page=' . Menu::SETTINGS_SLUG ),
			'manage_url'      => admin_url( 'admin.php?page=' . Menu::SETTINGS_SLUG . '&section=email' ),
			'unsubscribe_url' => $listed ? $this->unsubscribe->url( (int) $user->ID ) : null,
			'logo_src'        => $embed ? 'cid:' . self::LOGO_CID : self::logo_data_uri(),
		);

		return $this->renderer->render( $figures, $this->problems->detect( $figures ), $links, $test ) + array( 'figures' => $figures );
	}

	/**
	 * The logo inline, for previews: the preview frame is sandboxed (an
	 * opaque origin), where browsers may refuse an image of the site itself.
	 */
	private static function logo_data_uri(): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A file of the plugin.
		$png = file_get_contents( SORTCAPY_PATH . self::LOGO_FILE );
		return false === $png ? SORTCAPY_URL . self::LOGO_FILE : 'data:image/png;base64,' . base64_encode( $png ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- An image as a data URI.
	}

	/**
	 * Sends the summary of a week to one person, in their language.
	 *
	 * @param WP_User     $user  Recipient.
	 * @param bool        $test  A test send.
	 * @param string|null $first First day of the week; the last finished week by default.
	 * @return bool Whether wp_mail() accepted it.
	 */
	public function send_to( WP_User $user, bool $test = false, ?string $first = null ): bool {
		$switched = switch_to_user_locale( (int) $user->ID );
		try {
			$mail = $this->compose( $user, $test, true, $first );
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}

		$headers     = array(
			'Content-Type: text/html; charset=UTF-8',
			'Auto-Submitted: auto-generated',
			'X-Auto-Response-Suppress: All',
		);
		$unsubscribe = ! $test && in_array( (int) $user->ID, $this->store->get()->recipients, true )
			? '<' . esc_url_raw( $this->unsubscribe->url( (int) $user->ID ) ) . '>'
			: null;

		// The plain-text part (wp_mail() has no parameter for it) and the
		// one-click unsubscribe. PHPMailer encodes a header longer than a line
		// (RFC 2047), which happens with PHP's mail() and a long site address;
		// mail clients do not read an encoded List-Unsubscribe, so it is left
		// out then (the link stays in the message).
		$text = $mail['text'];
		$alt  = static function ( $mailer ) use ( $text, $unsubscribe ): void {
			if ( ! $mailer instanceof \PHPMailer\PHPMailer\PHPMailer ) {
				return;
			}
			$mailer->AltBody = $text; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer's property.
			if ( null !== $unsubscribe && $mailer->encodeHeader( $unsubscribe ) === $unsubscribe ) {
				$mailer->addCustomHeader( 'List-Unsubscribe', $unsubscribe );
				$mailer->addCustomHeader( 'List-Unsubscribe-Post', 'List-Unsubscribe=One-Click' );
			}
		};
		add_action( 'phpmailer_init', $alt );
		try {
			return wp_mail( $user->user_email, $mail['subject'], $mail['html'], $headers, array(), array( self::LOGO_CID => SORTCAPY_PATH . self::LOGO_FILE ) );
		} finally {
			remove_action( 'phpmailer_init', $alt );
		}
	}

	/**
	 * The scheduled send: the week the latest planned send covers, to every
	 * recipient who may still receive it, once.
	 */
	public function run(): void {
		$settings = $this->store->get();
		if ( ! $settings->enabled ) {
			return;
		}
		$now      = (int) $this->clock->now();
		$schedule = $this->scheduler->schedule();
		$send     = $schedule->previous( $now );
		$week     = $schedule->week_of( $send );

		// Plan the next one first: a failure below must not stop the summary.
		$this->scheduler->plan();

		$last = $this->store->last();
		if ( null !== $last && $last['week'] >= $week ) {
			return;
		}
		if ( $now - $send > Schedule::GRACE ) {
			$this->store->record( $week, $now, 0, 0, 'late' );
			return;
		}
		if ( $this->settings->demo() ) {
			$this->store->record( $week, $now, 0, 0, 'demo' );
			return;
		}

		// Claim the week before sending: a second worker sends nothing.
		$this->store->record( $week, $now, 0, 0, 'sending' );
		$sent   = 0;
		$failed = 0;
		foreach ( $settings->recipients as $user_id ) {
			$user = get_userdata( $user_id );
			if ( ! $user instanceof WP_User || ! DigestStore::can_receive( $user_id ) ) {
				$this->store->remove_recipient( $user_id );
				continue;
			}
			if ( $this->send_to( $user, false, $week ) ) {
				++$sent;
			} else {
				++$failed;
			}
		}
		$this->store->record( $week, $now, $sent, $failed );
	}

	/**
	 * Status for the settings card and WP-CLI.
	 *
	 * Dates come in UTC (ISO 8601) and as labels in the site's time zone,
	 * the one the send follows (not the browser's).
	 *
	 * @return array{next: string|null, next_label: string|null, last: array{week: string, sent_at: string, sent_label: string, sent: int, failed: int, skipped: string}|null}
	 */
	public function status(): array {
		$next   = $this->scheduler->next();
		$last   = $this->store->last();
		$format = get_option( 'date_format', 'F j, Y' ) . ' ' . get_option( 'time_format', 'g:i a' );
		return array(
			'next'       => null === $next ? null : gmdate( 'c', $next ),
			'next_label' => null === $next ? null : (string) wp_date( $format, $next ),
			'last'       => null === $last ? null : array(
				'week'       => $last['week'],
				'sent_at'    => gmdate( 'c', $last['sent_at'] ),
				'sent_label' => (string) wp_date( $format, $last['sent_at'] ),
				'sent'       => $last['sent'],
				'failed'     => $last['failed'],
				'skipped'    => $last['skipped'],
			),
		);
	}
}
