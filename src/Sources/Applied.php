<?php
/**
 * Result of Source::apply() in the pre stage.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources;

/**
 * The value the pre-stage filter returns, and the name of the action it
 * stands for (recorded in the decisions table), or null when the Source left
 * the value unchanged.
 */
final class Applied {

	/**
	 * Builds the result.
	 *
	 * @param mixed       $value  Filter return value.
	 * @param string|null $action Action identifier, e.g. spam, hold.
	 */
	public function __construct(
		public readonly mixed $value,
		public readonly ?string $action,
	) {
	}
}
