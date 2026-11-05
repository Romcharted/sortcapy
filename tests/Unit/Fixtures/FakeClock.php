<?php
/**
 * Clock that never waits.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Fixtures;

use SortCapy\Jev\Clock;

/**
 * Time moves only when sleep() is called; delays are recorded.
 */
final class FakeClock extends Clock {

	/** @var list<float> */
	public array $sleeps = array();

	public function __construct( public float $time = 1_800_000_000.0, public float $jitter_value = 0.0 ) {
	}

	public function now(): float {
		return $this->time;
	}

	public function sleep( float $seconds ): void {
		$this->sleeps[] = $seconds;
		$this->time    += $seconds;
	}

	public function jitter(): float {
		return $this->jitter_value;
	}
}
