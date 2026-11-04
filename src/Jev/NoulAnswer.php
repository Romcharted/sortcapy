<?php
/**
 * Noul answer.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jev;

/**
 * The probability of yes. The API returns no confidence for Noul; TypeSafe's
 * Confidence page suggests |2p − 1|, which is what confidence() returns.
 */
final class NoulAnswer extends Answer {

	/**
	 * Builds the answer.
	 *
	 * @param float $probability Probability of yes, between 0 and 1.
	 */
	public function __construct( public readonly float $probability ) {
	}

	/**
	 * Wire type.
	 */
	public function type(): string {
		return 'noul';
	}

	/**
	 * Distance from a coin flip: 0 at p = 0.5, 1 at p = 0 or 1.
	 */
	public function confidence(): float {
		return abs( 2 * $this->probability - 1 );
	}

	/**
	 * Plain array.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'type'       => 'noul',
			'noul'       => $this->probability,
			'confidence' => $this->confidence(),
		);
	}
}
