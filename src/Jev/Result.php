<?php
/**
 * Result of a request.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jev;

/**
 * The answers, keyed like the questions, plus the model that actually
 * answered (a versioned identifier, possibly different from the one
 * requested) and the usage.
 */
final class Result {

	/**
	 * Builds the result.
	 *
	 * @param string                $model         Model that answered.
	 * @param array<string, Answer> $answers       Question identifier => answer.
	 * @param Usage                 $usage         Token usage.
	 * @param bool                  $self_reported Whether the confidences are the ones a generative model declared (WordPress AI connector), not probabilities.
	 */
	public function __construct(
		public readonly string $model,
		public readonly array $answers,
		public readonly Usage $usage,
		public readonly bool $self_reported = false,
	) {
	}

	/**
	 * The answer to one question, if present.
	 *
	 * @param string $id Question identifier.
	 */
	public function answer( string $id ): ?Answer {
		return $this->answers[ $id ] ?? null;
	}
}
