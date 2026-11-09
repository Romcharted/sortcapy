<?php
/**
 * Source settings as the APIs return them.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources;

/**
 * The settings values shared by `GET /sortcapy/v1/sources` and the
 * `sortcapy/get-rules` and `sortcapy/update-rules` abilities (shape:
 * SettingsSchema::values()). Objects stay objects in JSON, even when empty.
 */
final class SettingsPresenter {

	/**
	 * Thresholds, categories, options and labels.
	 *
	 * @param SourceSettings $settings Settings.
	 * @return array<string, mixed>
	 */
	public static function values( SourceSettings $settings ): array {
		return array(
			'auto_threshold'      => $settings->auto_threshold,
			'review_floor'        => $settings->review_floor,
			'categories'          => array_map(
				static fn ( Category $category ): array => array( 'options' => (object) $category->options ) + $category->to_array(),
				$settings->categories
			),
			'options'             => (object) $settings->options,
			'flags'               => array_map(
				static fn ( Flag $flag ): array => array( 'options' => (object) $flag->options ) + $flag->to_array(),
				$settings->flags
			),
			'category_thresholds' => (object) $settings->category_thresholds,
		);
	}
}
