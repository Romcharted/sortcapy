<?php
/**
 * Time and randomness.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jev;

/**
 * Wall clock, sleep and jitter, in one replaceable service so that tests can
 * run the retry logic without waiting (Container::replace() with a subclass).
 */
class Clock {

	/**
	 * Current Unix time, with microseconds.
	 */
	public function now(): float {
		return microtime( true );
	}

	/**
	 * Waits.
	 *
	 * @param float $seconds Delay.
	 */
	public function sleep( float $seconds ): void {
		if ( $seconds > 0 ) {
			usleep( (int) round( $seconds * 1_000_000 ) );
		}
	}

	/**
	 * Uniform random number in [-1, 1], for backoff jitter.
	 */
	public function jitter(): float {
		return random_int( -1000, 1000 ) / 1000;
	}
}
