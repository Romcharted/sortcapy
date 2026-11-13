<?php
/**
 * JSON Schema of the Source settings an API can change.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources;

/**
 * The properties `POST /sortcapy/v1/sources/{id}` and the
 * `sortcapy/update-rules` ability accept, and the shape of the settings they
 * return. One definition, so both check the same bounds; values are checked
 * again, with the Source's own rules, by SourceSettings::from_array().
 */
final class SettingsSchema {

	/**
	 * Properties of a partial update, without `enabled` (see update()).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function rules(): array {
		return array(
			'auto_threshold'      => array(
				'description' => __( 'Confidence at or above which the category action is applied automatically.', 'sortcapy' ),
				'type'        => 'number',
				'minimum'     => 0,
				'maximum'     => 1,
			),
			'review_floor'        => array(
				'description' => __( 'Confidence below which items are held for review.', 'sortcapy' ),
				'type'        => 'number',
				'minimum'     => 0,
				'maximum'     => 1,
			),
			'category_thresholds' => array(
				'description'          => __( 'Automatic threshold of some categories (category identifier => threshold); the others use the automatic threshold. A null value removes one.', 'sortcapy' ),
				'type'                 => 'object',
				'additionalProperties' => array(
					'type'    => array( 'number', 'null' ),
					'minimum' => 0,
					'maximum' => 1,
				),
			),
			'categories'          => array(
				'description' => __( 'Categories, in display order.', 'sortcapy' ),
				'type'        => 'array',
				'minItems'    => SourceSettings::MIN_CATEGORIES,
				'maxItems'    => SourceSettings::MAX_CATEGORIES,
				'items'       => self::category(),
			),
			'options'             => array(
				'description'          => __( 'Values of the source\'s own settings, checked against its fields.', 'sortcapy' ),
				'type'                 => 'object',
				// Integer first: WordPress takes the first type a value fits,
				// and 1 fits "boolean" (it became true, refused by a number field).
				'additionalProperties' => array( 'type' => array( 'integer', 'boolean', 'string', 'array' ) ),
			),
			'flags'               => array(
				'description' => __( 'Labels the owner defined (Source API 1.8), in display order.', 'sortcapy' ),
				'type'        => 'array',
				'maxItems'    => SourceSettings::MAX_FLAGS,
				'items'       => self::flag(),
			),
		);
	}

	/**
	 * Properties of `POST /sources/{id}`: the rules and `enabled`.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function update(): array {
		return array(
			'enabled' => array(
				'description' => __( 'Whether the source classifies new items.', 'sortcapy' ),
				'type'        => 'boolean',
			),
		) + self::rules();
	}

	/**
	 * Schema of a category.
	 *
	 * @return array<string, mixed>
	 */
	public static function category(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'id', 'label', 'description', 'action' ),
			'properties'           => array(
				'id'          => array(
					'type'    => 'string',
					'pattern' => '^[a-z0-9_]{1,32}$',
				),
				'label'       => array(
					'type'      => 'string',
					'minLength' => 1,
					'maxLength' => Category::LABEL_MAX,
				),
				'description' => array(
					'type'      => 'string',
					'minLength' => 1,
					'maxLength' => Category::DESCRIPTION_MAX,
				),
				'action'      => array( 'type' => 'string' ),
				'options'     => array(
					'description'          => __( 'Values of the source\'s category fields (Source API 1.4), checked against them.', 'sortcapy' ),
					'type'                 => 'object',
					'additionalProperties' => array( 'type' => 'string' ),
				),
			),
		);
	}

	/**
	 * Schema of a label (Source API 1.8).
	 *
	 * @return array<string, mixed>
	 */
	public static function flag(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'id', 'label', 'description' ),
			'properties'           => array(
				'id'          => array(
					'type'    => 'string',
					'pattern' => '^[a-z0-9_]{1,32}$',
				),
				'label'       => array(
					'type'      => 'string',
					'minLength' => 1,
					'maxLength' => Flag::LABEL_MAX,
				),
				'description' => array(
					'description' => __( 'The yes/no statement the model reads, in English.', 'sortcapy' ),
					'type'        => 'string',
					'minLength'   => 1,
					'maxLength'   => Flag::DESCRIPTION_MAX,
				),
				'threshold'   => array(
					'description' => __( 'Probability of "yes" from which the label is set.', 'sortcapy' ),
					'type'        => 'number',
					'minimum'     => Flag::MIN_THRESHOLD,
					'maximum'     => Flag::MAX_THRESHOLD,
				),
				'actions'     => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
				'options'     => array(
					'description'          => __( 'Values of the source\'s label fields, checked against them.', 'sortcapy' ),
					'type'                 => 'object',
					'additionalProperties' => array( 'type' => 'string' ),
				),
			),
		);
	}

	/**
	 * Schema of the settings values SettingsPresenter::values() returns.
	 *
	 * @return array<string, mixed>
	 */
	public static function values(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'auto_threshold'      => array( 'type' => 'number' ),
				'review_floor'        => array( 'type' => 'number' ),
				'category_thresholds' => array(
					'type'                 => 'object',
					'additionalProperties' => array( 'type' => 'number' ),
				),
				'categories'          => array(
					'type'  => 'array',
					'items' => self::category(),
				),
				'options'             => array( 'type' => 'object' ),
				'flags'               => array(
					'type'  => 'array',
					'items' => self::flag(),
				),
			),
		);
	}
}
