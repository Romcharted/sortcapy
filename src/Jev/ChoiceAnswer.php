<?php
/**
 * Choice answer.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jev;

/**
 * The selected option, a probability per option and the confidence returned
 * by the API.
 */
final class ChoiceAnswer extends Answer {

	/**
	 * Builds the answer.
	 *
	 * @param string               $choice        Selected label.
	 * @param float                $confidence    Confidence from the API.
	 * @param array<string, float> $probabilities Label => probability.
	 */
	public function __construct(
		public readonly string $choice,
		private float $confidence,
		public readonly array $probabilities,
	) {
	}

	/**
	 * Wire type.
	 */
	public function type(): string {
		return 'choice';
	}

	/**
	 * Confidence from the API.
	 */
	public function confidence(): float {
		return $this->confidence;
	}

	/**
	 * Plain array.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'type'          => 'choice',
			'choice'        => $this->choice,
			'confidence'    => $this->confidence,
			'probabilities' => $this->probabilities,
		);
	}
}
