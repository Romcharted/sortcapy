<?php
/**
 * Settings of one Source.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources;

use InvalidArgumentException;
use SortCapy\Settings\Settings;

// Exception messages are translated plain text, escaped where rendered.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Whether the Source is on, its two thresholds, its categories and the values
 * of its own fields (Source API 1.2, Source::settings_fields()).
 *
 * - auto_threshold (default 0.85): at or above, the category's action is
 *   applied silently.
 * - review_floor (default 0.6): below, the item is held for review. In
 *   between, a conservative version of the action is applied.
 */
final class SourceSettings {

	public const MIN_CATEGORIES = 2;
	public const MAX_CATEGORIES = 20;

	public const DEFAULT_AUTO_THRESHOLD = 0.85;
	public const DEFAULT_REVIEW_FLOOR   = 0.6;

	/**
	 * Builds the settings.
	 *
	 * @param bool       $enabled        Whether the Source classifies anything.
	 * @param float      $auto_threshold Confidence for automatic action.
	 * @param float      $review_floor   Confidence below which items are held.
	 * @param Category[] $categories     Categories, in display order.
	 * @param array      $options        Values of the Source's own fields.
	 *
	 * @phpstan-param list<Category> $categories
	 * @phpstan-param array<string, bool|int|string|list<string>> $options
	 */
	public function __construct(
		public readonly bool $enabled,
		public readonly float $auto_threshold,
		public readonly float $review_floor,
		public readonly array $categories,
		public readonly array $options = array(),
	) {
	}

	/**
	 * A string option ('' when missing or not a string).
	 *
	 * @param string $id Field identifier.
	 */
	public function option_string( string $id ): string {
		$value = $this->options[ $id ] ?? '';
		return is_string( $value ) ? $value : '';
	}

	/**
	 * A list option (empty when missing).
	 *
	 * @param string $id Field identifier.
	 * @return list<string>
	 */
	public function option_list( string $id ): array {
		$value = $this->options[ $id ] ?? array();
		return is_array( $value ) ? $value : array();
	}

	/**
	 * A number option (the fallback when missing or not a number).
	 *
	 * @param string $id       Field identifier.
	 * @param int    $fallback Value when missing.
	 */
	public function option_int( string $id, int $fallback ): int {
		$value = $this->options[ $id ] ?? null;
		return is_int( $value ) ? $value : $fallback;
	}

	/**
	 * Characters of text to send: the "Maximum text length" setting
	 * (Field::text_length()), never more than the selected model reads.
	 *
	 * @param int $fallback Length when the setting is missing.
	 */
	public function text_length( int $fallback ): int {
		return min( $this->option_int( Field::TEXT_LENGTH, $fallback ), Settings::text_limit() );
	}

	/**
	 * A boolean option (false when missing).
	 *
	 * @param string $id Field identifier.
	 */
	public function option_bool( string $id ): bool {
		return true === ( $this->options[ $id ] ?? false );
	}

	/**
	 * Copy with other categories (derived categories, Source API 1.2).
	 *
	 * @param Category[] $categories Categories.
	 *
	 * @phpstan-param list<Category> $categories
	 */
	public function with_categories( array $categories ): self {
		return new self( $this->enabled, $this->auto_threshold, $this->review_floor, $categories, $this->options );
	}

	/**
	 * The category with this identifier.
	 *
	 * @param string $id Category identifier.
	 */
	public function category( string $id ): ?Category {
		foreach ( $this->categories as $category ) {
			if ( $category->id === $id ) {
				return $category;
			}
		}
		return null;
	}

	/**
	 * The first category whose action is $action.
	 *
	 * @param string $action Outcome identifier.
	 */
	public function category_for_action( string $action ): ?Category {
		foreach ( $this->categories as $category ) {
			if ( $category->action === $action ) {
				return $category;
			}
		}
		return null;
	}

	/**
	 * Copy with another enabled flag.
	 *
	 * @param bool $enabled Enabled.
	 */
	public function with_enabled( bool $enabled ): self {
		return new self( $enabled, $this->auto_threshold, $this->review_floor, $this->categories, $this->options );
	}

	/**
	 * Plain array (option storage, REST).
	 *
	 * @return array{enabled: bool, auto_threshold: float, review_floor: float, categories: list<array{id: string, label: string, description: string, action: string, options: array<string, string>}>, options: array<string, bool|int|string|list<string>>}
	 */
	public function to_array(): array {
		return array(
			'enabled'        => $this->enabled,
			'auto_threshold' => $this->auto_threshold,
			'review_floor'   => $this->review_floor,
			'categories'     => array_map( static fn ( Category $category ): array => $category->to_array(), $this->categories ),
			'options'        => $this->options,
		);
	}

	/**
	 * Builds validated settings from a partial array: missing keys keep the
	 * value of $base.
	 *
	 * @param array<mixed>          $data     Input (REST body or stored option).
	 * @param SourceSettings        $base     Values for missing keys.
	 * @param array<string, string> $outcomes Allowed actions: id => label.
	 * @param Field[]               $fields   The Source's own fields.
	 * @param Field[]               $category_fields Fields of each category (Source API 1.4).
	 * @throws InvalidArgumentException With a translated message when a value is invalid.
	 *
	 * @phpstan-param list<Field> $fields
	 * @phpstan-param list<Field> $category_fields
	 */
	public static function from_array( array $data, SourceSettings $base, array $outcomes, array $fields = array(), array $category_fields = array() ): self {
		$enabled = array_key_exists( 'enabled', $data ) ? (bool) $data['enabled'] : $base->enabled;
		$auto    = array_key_exists( 'auto_threshold', $data ) ? self::threshold( $data['auto_threshold'] ) : $base->auto_threshold;
		$floor   = array_key_exists( 'review_floor', $data ) ? self::threshold( $data['review_floor'] ) : $base->review_floor;

		if ( $floor > $auto ) {
			throw new InvalidArgumentException( __( 'The review threshold must not be higher than the automatic threshold.', 'sortcapy' ) );
		}

		$categories = $base->categories;
		if ( array_key_exists( 'categories', $data ) ) {
			$categories = self::categories( $data['categories'], $outcomes, $category_fields );
		}

		$options = self::options( isset( $data['options'] ) && is_array( $data['options'] ) ? $data['options'] : array(), $base->options, $fields );

		return new self( $enabled, $auto, $floor, $categories, $options );
	}

	/**
	 * Validated field values. A value given in $input must be valid; a value
	 * kept from $base that no longer is (its parent changed, a taxonomy was
	 * unregistered) falls back to the default, then to the first choice.
	 *
	 * @param array<mixed> $input  Values to change.
	 * @param array<mixed> $base   Current values.
	 * @param Field[]      $fields Fields, parents before their dependents.
	 * @return array<string, bool|int|string|list<string>>
	 * @throws InvalidArgumentException When a given value is invalid.
	 *
	 * @phpstan-param list<Field> $fields
	 */
	private static function options( array $input, array $base, array $fields ): array {
		$options = array();
		foreach ( $fields as $field ) {
			$parent = null;
			if ( null !== $field->depends_on && is_string( $options[ $field->depends_on ] ?? null ) ) {
				$parent = $options[ $field->depends_on ];
			}

			if ( array_key_exists( $field->id, $input ) ) {
				$options[ $field->id ] = $field->sanitize( $input[ $field->id ], $parent );
				continue;
			}

			$fallbacks = array( $base[ $field->id ] ?? null, $field->initial );
			$allowed   = $field->allowed( $parent );
			if ( array() !== $allowed ) {
				$fallbacks[] = Field::MULTISELECT === $field->type ? array( $allowed[0] ) : $allowed[0];
			}
			foreach ( $fallbacks as $candidate ) {
				if ( null === $candidate ) {
					continue;
				}
				try {
					$options[ $field->id ] = $field->sanitize( $candidate, $parent );
					break;
				} catch ( InvalidArgumentException ) {
					continue;
				}
			}
		}//end foreach
		return $options;
	}

	/**
	 * A threshold between 0 and 1.
	 *
	 * @param mixed $value Input.
	 * @throws InvalidArgumentException When out of range.
	 */
	private static function threshold( mixed $value ): float {
		if ( ! is_numeric( $value ) || (float) $value < 0.0 || (float) $value > 1.0 ) {
			throw new InvalidArgumentException( __( 'Thresholds are numbers between 0 and 1.', 'sortcapy' ) );
		}
		return round( (float) $value, 4 );
	}

	/**
	 * Validated categories.
	 *
	 * @param mixed                 $value    Input.
	 * @param array<string, string> $outcomes Allowed actions.
	 * @param Field[]               $fields   Category fields (Source API 1.4).
	 * @return list<Category>
	 * @throws InvalidArgumentException When a category is invalid.
	 *
	 * @phpstan-param list<Field> $fields
	 */
	private static function categories( mixed $value, array $outcomes, array $fields = array() ): array {
		if ( ! is_array( $value ) || count( $value ) < self::MIN_CATEGORIES || count( $value ) > self::MAX_CATEGORIES ) {
			throw new InvalidArgumentException(
				sprintf(
					/* translators: 1: minimum number of categories, 2: maximum number. */
					__( 'A source needs between %1$d and %2$d categories.', 'sortcapy' ),
					self::MIN_CATEGORIES,
					self::MAX_CATEGORIES
				)
			);
		}

		$categories = array();
		$seen       = array();
		foreach ( $value as $item ) {
			if ( ! is_array( $item ) ) {
				throw new InvalidArgumentException( __( 'Each category needs an identifier, a name, a description and an action.', 'sortcapy' ) );
			}
			$id          = is_string( $item['id'] ?? null ) ? trim( $item['id'] ) : '';
			$label       = is_string( $item['label'] ?? null ) ? trim( sanitize_text_field( $item['label'] ) ) : '';
			$description = is_string( $item['description'] ?? null ) ? trim( sanitize_textarea_field( $item['description'] ) ) : '';
			$action      = is_string( $item['action'] ?? null ) ? $item['action'] : '';

			if ( 1 !== preg_match( Category::ID_PATTERN, $id ) ) {
				throw new InvalidArgumentException( __( 'Category identifiers use 1 to 32 lowercase letters, digits or underscores.', 'sortcapy' ) );
			}
			if ( isset( $seen[ $id ] ) ) {
				/* translators: %s: category identifier. */
				throw new InvalidArgumentException( sprintf( __( 'The category identifier "%s" is used twice.', 'sortcapy' ), $id ) );
			}
			if ( '' === $label || mb_strlen( $label ) > Category::LABEL_MAX ) {
				/* translators: %d: maximum length. */
				throw new InvalidArgumentException( sprintf( __( 'Category names have 1 to %d characters.', 'sortcapy' ), Category::LABEL_MAX ) );
			}
			if ( '' === $description || mb_strlen( $description ) > Category::DESCRIPTION_MAX ) {
				/* translators: %d: maximum length. */
				throw new InvalidArgumentException( sprintf( __( 'Category descriptions have 1 to %d characters.', 'sortcapy' ), Category::DESCRIPTION_MAX ) );
			}
			if ( ! isset( $outcomes[ $action ] ) ) {
				/* translators: %s: action identifier. */
				throw new InvalidArgumentException( sprintf( __( 'Unknown action "%s" for this source.', 'sortcapy' ), $action ) );
			}

			// Category fields are optional strings (an address, a URL): only
			// the declared ones are kept, an empty value is dropped.
			$input   = isset( $item['options'] ) && is_array( $item['options'] ) ? $item['options'] : array();
			$options = array();
			foreach ( $fields as $field ) {
				$option = $field->sanitize( $input[ $field->id ] ?? '' );
				if ( is_string( $option ) && '' !== $option ) {
					$options[ $field->id ] = $option;
				}
			}

			$seen[ $id ]  = true;
			$categories[] = new Category( $id, $label, $description, $action, $options );
		}//end foreach

		return $categories;
	}
}
