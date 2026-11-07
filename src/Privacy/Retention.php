<?php
/**
 * How long SortCapy keeps what it stores.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Privacy;

// Exception messages are translated plain text, escaped where rendered.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Retention periods, in days. The defaults follow the architecture: the raw
 * answers of the provider for 15 days, the decisions (and finished bulk jobs)
 * for 90 days, the feedback (no text, no person) without limit.
 */
final class Retention {

	public const RAW       = 15;
	public const DECISIONS = 90;
	public const FEEDBACK  = 0;

	/**
	 * Longest period accepted: ten years.
	 */
	public const MAX_DAYS = 3650;

	/**
	 * Builds the periods.
	 *
	 * @param int $raw_days      Days before the raw answers of a decision are removed.
	 * @param int $decision_days Days before a decision and a finished job are deleted.
	 * @param int $feedback_days Days before a feedback row is deleted, 0 for never.
	 */
	public function __construct(
		public readonly int $raw_days = self::RAW,
		public readonly int $decision_days = self::DECISIONS,
		public readonly int $feedback_days = self::FEEDBACK,
	) {
	}

	/**
	 * Stored values, each falling back to its default when missing or out of
	 * range.
	 *
	 * @param array<mixed> $data Stored values.
	 */
	public static function from_array( array $data ): self {
		return new self(
			self::stored( $data['raw_days'] ?? null, 1, self::RAW ),
			self::stored( $data['decision_days'] ?? null, 1, self::DECISIONS ),
			self::stored( $data['feedback_days'] ?? null, 0, self::FEEDBACK ),
		);
	}

	/**
	 * Validated input: a partial update over the current periods.
	 *
	 * @param array<mixed> $data    Input (raw_days, decision_days, feedback_days).
	 * @param self         $current Current periods.
	 * @throws \InvalidArgumentException When a value is not a whole number of days in range.
	 */
	public static function from_input( array $data, self $current ): self {
		$values = $current->to_array();
		foreach ( array(
			'raw_days'      => 1,
			'decision_days' => 1,
			'feedback_days' => 0,
		) as $name => $min ) {
			if ( ! array_key_exists( $name, $data ) ) {
				continue;
			}
			$value = $data[ $name ];
			if ( ! is_int( $value ) && ! ( is_string( $value ) && 1 === preg_match( '/^\d+$/', $value ) ) ) {
				throw new \InvalidArgumentException( __( 'Retention periods must be whole numbers of days.', 'sortcapy' ) );
			}
			$value = (int) $value;
			if ( $value < $min || $value > self::MAX_DAYS ) {
				throw new \InvalidArgumentException(
					sprintf(
						/* translators: 1: smallest number of days, 2: largest number of days. */
						__( 'Retention periods must be between %1$d and %2$d days.', 'sortcapy' ),
						$min,
						self::MAX_DAYS
					)
				);
			}
			$values[ $name ] = $value;
		}//end foreach
		return new self( $values['raw_days'], $values['decision_days'], $values['feedback_days'] );
	}

	/**
	 * The periods as stored and returned by REST.
	 *
	 * @return array{raw_days: int, decision_days: int, feedback_days: int}
	 */
	public function to_array(): array {
		return array(
			'raw_days'      => $this->raw_days,
			'decision_days' => $this->decision_days,
			'feedback_days' => $this->feedback_days,
		);
	}

	/**
	 * UTC date (`Y-m-d H:i:s`) before which rows of a period are purged.
	 *
	 * @param int $days Period in days.
	 * @param int $now  Current Unix time.
	 */
	public static function cutoff( int $days, int $now ): string {
		return gmdate( 'Y-m-d H:i:s', $now - $days * DAY_IN_SECONDS );
	}

	/**
	 * A stored period, or its default.
	 *
	 * @param mixed $value   Stored value.
	 * @param int   $min     Smallest value accepted.
	 * @param int   $fallback Default.
	 */
	private static function stored( mixed $value, int $min, int $fallback ): int {
		return is_numeric( $value ) && (int) $value >= $min && (int) $value <= self::MAX_DAYS ? (int) $value : $fallback;
	}
}
