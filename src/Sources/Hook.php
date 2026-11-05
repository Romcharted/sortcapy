<?php
/**
 * A WordPress hook declared by a Source.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources;

use InvalidArgumentException;

// Exception messages are plain text built from internal identifiers.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * The core adds the filter or action; the Source never calls add_filter()
 * itself. Two stages:
 *
 * - pre:  a filter that runs before the object is stored. The core asks Jev
 *         and returns what Source::apply() decides (block, hold, mark…).
 * - post: an action that runs once the object exists. The core stores the
 *         decision made in the pre stage and, if no decision could be made,
 *         queues an asynchronous classification.
 */
final class Hook {

	public const PRE  = 'pre';
	public const POST = 'post';

	/**
	 * Declares a hook.
	 *
	 * @param string $name          Hook name.
	 * @param string $stage         pre (filter) or post (action).
	 * @param int    $priority      Priority.
	 * @param int    $accepted_args Number of arguments passed to the Source.
	 * @throws InvalidArgumentException When the stage is unknown.
	 */
	public function __construct(
		public readonly string $name,
		public readonly string $stage,
		public readonly int $priority = 10,
		public readonly int $accepted_args = 1,
	) {
		if ( self::PRE !== $stage && self::POST !== $stage ) {
			throw new InvalidArgumentException( sprintf( 'Unknown hook stage "%s".', $stage ) );
		}
	}
}
