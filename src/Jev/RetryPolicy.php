<?php
/**
 * Retry policy.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jev;

/**
 * The official TypeSafe SDK policy (https://docs.typesafe.ai/sdk/python/api/retries.md):
 * at most 2 retries on 408, 429, 5xx and connection errors, backoff from
 * 0.5 s doubled up to 5 s with ±25 % jitter, Retry-After and retry-after-ms
 * honoured. One SortCapy rule on top (docs/architecture.md): a 429 without
 * Retry-After is load shedding, not a short rate limit, so it is not retried
 * and it trips the circuit breaker instead.
 */
final class RetryPolicy {

	public const MAX_RETRIES     = 2;
	public const BACKOFF_INITIAL = 0.5;
	public const BACKOFF_MAX     = 5.0;
	public const BACKOFF_JITTER  = 0.25;

	/**
	 * Longest Retry-After honoured, in seconds.
	 */
	public const RETRY_AFTER_MAX = 600.0;

	/**
	 * Breaker duration when the provider gave no Retry-After.
	 */
	public const DEFAULT_COOL_DOWN = 60.0;

	/**
	 * Builds the policy.
	 *
	 * @param Clock $clock Jitter source.
	 */
	public function __construct( private Clock $clock ) {
	}

	/**
	 * Whether this failure may be retried at all.
	 *
	 * @param JevException $error Failure.
	 */
	public function is_retryable( JevException $error ): bool {
		if ( ! ErrorKind::is_transient( $error->kind ) ) {
			return false;
		}
		return ! ( ErrorKind::RateLimited === $error->kind && null === $error->retry_after );
	}

	/**
	 * Delay before retry number $retry (0-based).
	 *
	 * @param int        $retry       Retries already made.
	 * @param float|null $retry_after Delay asked by the provider.
	 */
	public function delay( int $retry, ?float $retry_after ): float {
		if ( null !== $retry_after ) {
			return $retry_after;
		}
		$base = min( self::BACKOFF_INITIAL * ( 2 ** $retry ), self::BACKOFF_MAX );
		return max( 0.0, $base * ( 1 + self::BACKOFF_JITTER * $this->clock->jitter() ) );
	}

	/**
	 * Whether a final failure should open the circuit breaker: the provider
	 * is shedding load or unreachable, or it refused the key or the account
	 * (401, 402, 403), so further calls would fail too. Content the provider
	 * declined (ErrorKind::Blocked) concerns one item and never trips it.
	 *
	 * @param JevException $error Final failure.
	 */
	public function trips_breaker( JevException $error ): bool {
		return ErrorKind::is_transient( $error->kind ) || ErrorKind::is_key_refused( $error->kind );
	}

	/**
	 * How long the breaker stays open after this failure: what the provider
	 * asked for, else 5 minutes for a refused key and 60 s otherwise.
	 *
	 * @param JevException $error Final failure.
	 */
	public function cool_down( JevException $error ): float {
		if ( null !== $error->retry_after ) {
			return $error->retry_after;
		}
		return ErrorKind::is_key_refused( $error->kind ) ? CircuitBreaker::KEY_REFUSED_COOL_DOWN : self::DEFAULT_COOL_DOWN;
	}

	/**
	 * Reads retry-after-ms (milliseconds) or Retry-After (seconds or an HTTP
	 * date). Returns null when absent or unreadable, capped otherwise.
	 *
	 * @param string $retry_after    Retry-After header value.
	 * @param string $retry_after_ms retry-after-ms header value.
	 * @param float  $now            Current Unix time.
	 */
	public static function parse_retry_after( string $retry_after, string $retry_after_ms, float $now ): ?float {
		$retry_after_ms = trim( $retry_after_ms );
		if ( '' !== $retry_after_ms && is_numeric( $retry_after_ms ) ) {
			return self::bound( (float) $retry_after_ms / 1000 );
		}

		$retry_after = trim( $retry_after );
		if ( '' === $retry_after ) {
			return null;
		}
		if ( is_numeric( $retry_after ) ) {
			return self::bound( (float) $retry_after );
		}

		$date = strtotime( $retry_after );
		return false === $date ? null : self::bound( $date - $now );
	}

	/**
	 * Clamps a delay to [0, RETRY_AFTER_MAX].
	 *
	 * @param float $seconds Delay.
	 */
	private static function bound( float $seconds ): float {
		if ( ! is_finite( $seconds ) ) {
			return self::RETRY_AFTER_MAX;
		}
		return max( 0.0, min( $seconds, self::RETRY_AFTER_MAX ) );
	}
}
