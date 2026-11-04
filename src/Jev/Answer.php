<?php
/**
 * A typed answer.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jev;

/**
 * One answer of a Jev response. Every answer exposes a confidence between 0
 * and 1 so that callers can route by threshold.
 */
abstract class Answer {

	/**
	 * Wire type: choice, score or noul.
	 */
	abstract public function type(): string;

	/**
	 * Confidence between 0 and 1.
	 */
	abstract public function confidence(): float;

	/**
	 * The answer as a plain array (REST responses, logs).
	 *
	 * @return array<string, mixed>
	 */
	abstract public function to_array(): array;
}
