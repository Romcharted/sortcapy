<?php
/**
 * Marks the moments when SortCapy applies a reviewer's choice.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Review;

/**
 * While a reviewer's choice is being applied (a comment approved because it
 * was confirmed as legitimate), the status change is not a separate implicit
 * signal: the explicit feedback row already records it. Listeners of status
 * changes ask the guard and stay silent meanwhile. The container shares one
 * instance per request.
 */
final class ReviewGuard {

	/**
	 * Depth of nested run() calls.
	 *
	 * @var int
	 */
	private int $depth = 0;

	/**
	 * Runs a callback with the guard raised.
	 *
	 * @template T
	 * @param callable(): T $callback Callback.
	 * @return T
	 */
	public function run( callable $callback ): mixed {
		++$this->depth;
		try {
			return $callback();
		} finally {
			--$this->depth;
		}
	}

	/**
	 * Whether a reviewer's choice is being applied.
	 */
	public function active(): bool {
		return $this->depth > 0;
	}
}
