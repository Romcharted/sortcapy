<?php
/**
 * Marks the moments when SortCapy itself changes an object.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Review;

/**
 * While a reviewer's choice is being applied (a comment approved because it
 * was confirmed as legitimate), the status change is not a separate implicit
 * signal: the explicit feedback row already records it. The same holds while
 * a Source acts on an object it just classified (Source::after_store(): a
 * term added to a new post, a role removed from a new account). Listeners of
 * status, term and role changes ask the guard and stay silent meanwhile.
 * Plugin binds one instance in the container, so the Sources, the pipeline
 * and the reviewer share it.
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
