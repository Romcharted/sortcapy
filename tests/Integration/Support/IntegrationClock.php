<?php
/**
 * Clock that never waits, for integration tests.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration\Support;

use SortCapy\Jev\Clock;

final class IntegrationClock extends Clock {

	/** @var list<float> */
	public array $sleeps = array();

	public float $time;

	public function __construct() {
		$this->time = (float) time();
	}

	public function now(): float {
		return $this->time;
	}

	public function sleep( float $seconds ): void {
		$this->sleeps[] = $seconds;
		$this->time    += $seconds;
	}

	public function jitter(): float {
		return 0.0;
	}
}
