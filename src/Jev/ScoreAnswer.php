<?php
/**
 * Score answer.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jev;

/**
 * A probability-weighted position on the scale (fractional: 0 × p0 + 1 × p1
 * + …), the probability of each level (keys recast to integers) and the
 * confidence returned by the API.
 */
final class ScoreAnswer extends Answer {

	/**
	 * Builds the answer.
	 *
	 * @param float              $score         Weighted level.
	 * @param float              $confidence    Confidence from the API.
	 * @param array<int, string> $legend        Level => description.
	 * @param array<int, float>  $probabilities Level => probability.
	 */
	public function __construct(
		public readonly float $score,
		private float $confidence,
		public readonly array $legend,
		public readonly array $probabilities,
	) {
	}

	/**
	 * Wire type.
	 */
	public function type(): string {
		return 'score';
	}

	/**
	 * Confidence from the API.
	 */
	public function confidence(): float {
		return $this->confidence;
	}

	/**
	 * The most probable level.
	 */
	public function top_level(): int {
		$best = 0;
		$max  = -1.0;
		foreach ( $this->probabilities as $level => $probability ) {
			if ( $probability > $max ) {
				$best = $level;
				$max  = $probability;
			}
		}
		return $best;
	}

	/**
	 * Plain array.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'type'          => 'score',
			'score'         => $this->score,
			'confidence'    => $this->confidence,
			'legend'        => $this->legend,
			'probabilities' => $this->probabilities,
		);
	}
}
