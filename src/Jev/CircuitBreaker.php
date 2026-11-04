<?php
/**
 * Global circuit breaker.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jev;

/**
 * After a 429 without Retry-After, or when retries are exhausted, every Jev
 * call is skipped until the stored time: early retries would fail anyway and
 * keep the provider overloaded. Shared by every caller of the site.
 */
final class CircuitBreaker {

	public const OPTION = 'sortcapy_api_down_until';

	/**
	 * Builds the breaker.
	 *
	 * @param Clock $clock Time source.
	 */
	public function __construct( private Clock $clock ) {
	}

	/**
	 * Whether calls are currently paused.
	 */
	public function is_open(): bool {
		return $this->remaining() > 0;
	}

	/**
	 * Seconds left before calls resume, 0 when closed.
	 */
	public function remaining(): float {
		$until = get_option( self::OPTION, 0 );
		if ( ! is_numeric( $until ) ) {
			return 0.0;
		}
		return max( 0.0, (float) $until - $this->clock->now() );
	}

	/**
	 * Pauses calls.
	 *
	 * @param float $seconds Duration, clamped between 1 s and 10 min.
	 */
	public function trip( float $seconds ): void {
		$seconds = max( 1.0, min( $seconds, RetryPolicy::RETRY_AFTER_MAX ) );
		update_option( self::OPTION, (int) ceil( $this->clock->now() + $seconds ), false );
	}

	/**
	 * Resumes calls.
	 */
	public function reset(): void {
		if ( false !== get_option( self::OPTION, false ) ) {
			delete_option( self::OPTION );
		}
	}
}
