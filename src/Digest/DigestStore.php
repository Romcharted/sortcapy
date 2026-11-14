<?php
/**
 * Storage of the weekly summary.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Digest;

use SortCapy\Capabilities;
use WP_User;

// Exception messages are translated plain text, escaped where rendered.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * The setting (`sortcapy_digest`), the record of the last send
 * (`sortcapy_digest_last`) and the secret of the unsubscribe links
 * (`sortcapy_digest_secret`), all options of the site: uninstall removes them
 * with every other `sortcapy_` option, on every site of a network. Only user
 * IDs are stored, never an address.
 *
 * @phpstan-type LastSend array{week: string, sent_at: int, sent: int, failed: int, skipped: string}
 */
final class DigestStore {

	public const OPTION        = 'sortcapy_digest';
	public const LAST_OPTION   = 'sortcapy_digest_last';
	public const SECRET_OPTION = 'sortcapy_digest_secret';

	/**
	 * The setting.
	 */
	public function get(): DigestSettings {
		$stored = get_option( self::OPTION, array() );
		return DigestSettings::from_array( is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Changes the setting. Every recipient must be able to receive it.
	 *
	 * @param array<string, mixed> $input Fields to change (enabled, day, recipients).
	 * @throws \InvalidArgumentException When the setting is not valid.
	 */
	public function save( array $input ): DigestSettings {
		$settings = $this->get()->with_input( $input );
		foreach ( $settings->recipients as $user_id ) {
			if ( ! self::can_receive( $user_id ) ) {
				throw new \InvalidArgumentException( __( 'The weekly summary only goes to accounts of this site that can review SortCapy decisions.', 'sortcapy' ) );
			}
		}
		update_option( self::OPTION, $settings->to_array(), true );
		return $settings;
	}

	/**
	 * Takes one person off the list (unsubscribe, lost access).
	 *
	 * @param int $user_id User ID.
	 */
	public function remove_recipient( int $user_id ): void {
		$settings = $this->get();
		if ( in_array( $user_id, $settings->recipients, true ) ) {
			update_option( self::OPTION, $settings->without( $user_id )->to_array(), true );
		}
	}

	/**
	 * Whether an account may receive the summary: it exists, belongs to this
	 * site and can review SortCapy decisions.
	 *
	 * @param int $user_id User ID.
	 */
	public static function can_receive( int $user_id ): bool {
		$user = get_userdata( $user_id );
		if ( ! $user instanceof WP_User || '' === $user->user_email ) {
			return false;
		}
		if ( is_multisite() && ! is_user_member_of_blog( $user_id ) ) {
			return false;
		}
		return user_can( $user, Capabilities::REVIEW );
	}

	/**
	 * Accounts that may receive the summary, by display name (at most 100:
	 * a summary goes to a handful of people).
	 *
	 * @return list<array{id: int, name: string}>
	 */
	public function candidates(): array {
		$users = get_users(
			array(
				'capability' => Capabilities::REVIEW,
				'orderby'    => 'display_name',
				'number'     => 100,
				'fields'     => array( 'ID', 'display_name' ),
			)
		);
		$list  = array();
		foreach ( $users as $user ) {
			$list[] = array(
				'id'   => (int) $user->ID,
				'name' => (string) $user->display_name,
			);
		}
		return $list;
	}

	/**
	 * The last send, or null.
	 *
	 * @return array<string, mixed>|null
	 * @phpstan-return LastSend|null
	 */
	public function last(): ?array {
		$last = get_option( self::LAST_OPTION, null );
		if ( ! is_array( $last ) || ! is_string( $last['week'] ?? null ) ) {
			return null;
		}
		return array(
			'week'    => $last['week'],
			'sent_at' => (int) ( $last['sent_at'] ?? 0 ),
			'sent'    => (int) ( $last['sent'] ?? 0 ),
			'failed'  => (int) ( $last['failed'] ?? 0 ),
			'skipped' => (string) ( $last['skipped'] ?? '' ),
		);
	}

	/**
	 * Records a send (or why a week was skipped).
	 *
	 * @param string $week    First day of the week.
	 * @param int    $time    Unix time.
	 * @param int    $sent    E-mails accepted by wp_mail().
	 * @param int    $failed  E-mails wp_mail() refused.
	 * @param string $skipped Why nothing was sent, or ''.
	 */
	public function record( string $week, int $time, int $sent, int $failed, string $skipped = '' ): void {
		update_option(
			self::LAST_OPTION,
			array(
				'week'    => $week,
				'sent_at' => $time,
				'sent'    => $sent,
				'failed'  => $failed,
				'skipped' => $skipped,
			),
			false
		);
	}

	/**
	 * The secret of the unsubscribe links, created on first use.
	 */
	public function secret(): string {
		$secret = get_option( self::SECRET_OPTION, '' );
		if ( is_string( $secret ) && strlen( $secret ) >= 32 ) {
			return $secret;
		}
		$secret = wp_generate_password( 64, false, false );
		update_option( self::SECRET_OPTION, $secret, false );
		return $secret;
	}
}
