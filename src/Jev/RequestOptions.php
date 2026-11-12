<?php
/**
 * Per-call options.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jev;

/**
 * Timeout and retry budget of one call. Real-time callers keep both short so
 * that a slow provider never holds a visitor's request for long.
 */
final class RequestOptions {

	/**
	 * Builds the options.
	 *
	 * @param float               $timeout         HTTP timeout of each attempt, in seconds.
	 * @param float               $budget          Total time for every attempt and delay, in seconds.
	 * @param int                 $max_retries     Retries after the first attempt.
	 * @param bool                $respect_breaker Skip the call while the breaker is open, and trip it on failure.
	 * @param CircuitBreaker|null $breaker         The breaker this call reads, trips and closes; null for
	 *                                             the client's own (the one of the active model). The
	 *                                             shadow model passes its own (lot 20.2), so its calls
	 *                                             never open nor close the active model's.
	 */
	public function __construct(
		public readonly float $timeout = 3.0,
		public readonly float $budget = 10.0,
		public readonly int $max_retries = RetryPolicy::MAX_RETRIES,
		public readonly bool $respect_breaker = true,
		public readonly ?CircuitBreaker $breaker = null,
	) {
	}

	/**
	 * The same options with a shorter timeout: a retry gets what is left of
	 * the budget, never a full timeout of its own.
	 *
	 * @param float $timeout HTTP timeout of the attempt, in seconds.
	 */
	public function with_timeout( float $timeout ): self {
		return new self( min( $this->timeout, $timeout ), $this->budget, $this->max_retries, $this->respect_breaker, $this->breaker );
	}
}
