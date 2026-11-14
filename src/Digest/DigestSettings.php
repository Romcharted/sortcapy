<?php
/**
 * The weekly summary setting.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Digest;

// Exception messages are translated plain text, escaped where rendered.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Whether the weekly summary is sent, on which day and to whom (lot 20.5).
 * Off by default: the site owner asks for it. Recipients are user IDs of the
 * site; who may still receive it is checked at every send.
 */
final class DigestSettings {

	/**
	 * Day of the week by default (ISO-8601: 1 is Monday, 7 is Sunday).
	 */
	public const DEFAULT_DAY = 1;

	/**
	 * Most recipients.
	 */
	public const MAX_RECIPIENTS = 10;

	/**
	 * Local hour of the send, in the site's time zone.
	 */
	public const HOUR = 8;

	/**
	 * Builds the setting.
	 *
	 * @param bool  $enabled    Whether the summary is sent.
	 * @param int   $day        Day of the week, 1 (Monday) to 7 (Sunday).
	 * @param int[] $recipients User IDs.
	 *
	 * @phpstan-param list<int> $recipients
	 */
	public function __construct(
		public readonly bool $enabled = false,
		public readonly int $day = self::DEFAULT_DAY,
		public readonly array $recipients = array(),
	) {
	}

	/**
	 * Reads the stored value, falling back to the defaults on anything
	 * unexpected.
	 *
	 * @param array<mixed> $data Stored value.
	 */
	public static function from_array( array $data ): self {
		$day = $data['day'] ?? null;
		return new self(
			true === ( $data['enabled'] ?? false ),
			is_int( $day ) && $day >= 1 && $day <= 7 ? $day : self::DEFAULT_DAY,
			self::ids( is_array( $data['recipients'] ?? null ) ? $data['recipients'] : array() ),
		);
	}

	/**
	 * Applies a partial update from the REST API or WP-CLI, after checking
	 * every field (whether each user may receive it is checked by the store).
	 *
	 * @param array<string, mixed> $input Fields to change.
	 * @throws \InvalidArgumentException When a value is out of bounds.
	 */
	public function with_input( array $input ): self {
		$enabled    = $this->enabled;
		$day        = $this->day;
		$recipients = $this->recipients;

		if ( array_key_exists( 'enabled', $input ) ) {
			$enabled = true === $input['enabled'];
		}
		if ( array_key_exists( 'day', $input ) ) {
			$value = $input['day'];
			$whole = is_int( $value ) || ( is_string( $value ) && 1 === preg_match( '/^\d$/', $value ) );
			if ( ! $whole || (int) $value < 1 || (int) $value > 7 ) {
				throw new \InvalidArgumentException( __( 'The day is a day of the week, from 1 (Monday) to 7 (Sunday).', 'sortcapy' ) );
			}
			$day = (int) $value;
		}
		if ( array_key_exists( 'recipients', $input ) ) {
			if ( ! is_array( $input['recipients'] ) ) {
				throw new \InvalidArgumentException( __( 'The recipients are a list of user accounts.', 'sortcapy' ) );
			}
			$recipients = self::ids( $input['recipients'] );
			if ( count( $recipients ) > self::MAX_RECIPIENTS ) {
				throw new \InvalidArgumentException(
					sprintf(
						/* translators: %d: most recipients. */
						__( 'The weekly summary goes to %d people at most.', 'sortcapy' ),
						self::MAX_RECIPIENTS
					)
				);
			}
		}
		if ( $enabled && array() === $recipients ) {
			throw new \InvalidArgumentException( __( 'Choose at least one person to receive the weekly summary.', 'sortcapy' ) );
		}

		return new self( $enabled, $day, $recipients );
	}

	/**
	 * The same setting without one recipient (unsubscribe, lost access).
	 * The summary stops when nobody is left.
	 *
	 * @param int $user_id User ID.
	 */
	public function without( int $user_id ): self {
		$recipients = array_values( array_filter( $this->recipients, static fn ( int $id ): bool => $id !== $user_id ) );
		return new self( $this->enabled && array() !== $recipients, $this->day, $recipients );
	}

	/**
	 * Stored form.
	 *
	 * @return array{enabled: bool, day: int, recipients: list<int>}
	 */
	public function to_array(): array {
		return array(
			'enabled'    => $this->enabled,
			'day'        => $this->day,
			'recipients' => $this->recipients,
		);
	}

	/**
	 * Positive, unique user IDs, in the given order.
	 *
	 * @param array<mixed> $values Values.
	 * @return list<int>
	 */
	private static function ids( array $values ): array {
		$ids = array();
		foreach ( $values as $value ) {
			if ( ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ) && (int) $value > 0 ) {
				$ids[] = (int) $value;
			}
		}
		return array_values( array_unique( $ids ) );
	}
}
