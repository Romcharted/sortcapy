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
 *
 * `is_final` (Source API 1.4): no post stage will follow (WPForms stops a
 * blocked submission before anything else runs), so the core records the
 * decision at once, as a log row about object 0.
 */
final class Applied {

	/**
	 * Builds the result.
	 *
	 * @param mixed       $value    Filter return value.
	 * @param string|null $action   Action identifier, e.g. spam, hold.
	 * @param bool        $is_final Whether the submission stops here.
	 */
	public function __construct(
		public readonly mixed $value,
		public readonly ?string $action,
		public readonly bool $is_final = false,
	) {
	}
}
