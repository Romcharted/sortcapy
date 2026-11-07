<?php
/**
 * One Source-specific setting.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources;

use InvalidArgumentException;
use SortCapy\Jev\ProviderProfiles;
use SortCapy\Settings\Settings;

// Exception messages are translated plain text, escaped where rendered.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * A setting a Source declares with settings_fields() (Source API 1.2): the
 * core stores it with the thresholds, validates it and renders it in the
 * Configure dialog of SortCapy > Sources.
 *
 * - select:      one value among the choices;
 * - multiselect: one or more values among the choices;
 * - toggle:      true or false;
 * - number:      a whole number between `min` and `max` (Source API 1.3).
 *
 * A choice may only apply to some values of another field (`depends_on`):
 * the taxonomies of the Posts Source depend on the chosen post type. Values
 * that do not apply to the current parent value are dropped on validation.
 */
final class Field {

	public const SELECT      = 'select';
	public const MULTISELECT = 'multiselect';
	public const TOGGLE      = 'toggle';
	public const NUMBER      = 'number';

	public const ID_PATTERN = '/^[a-z0-9_]{1,32}$/';

	/**
	 * Identifier of the text length field (text_length()).
	 */
	public const TEXT_LENGTH = 'text_max';

	/**
	 * Shortest text length a Source may be set to.
	 */
	public const TEXT_LENGTH_MIN = 200;

	/**
	 * Longest text length: the most any offered model reads in every language
	 * (Clef and Clef Omni, 64k tokens; Chinese and Japanese use about one
	 * token per character, English about 0.22). Sources never send more than
	 * the selected model reads (Settings::text_limit(): 30 000 for Jev).
	 */
	public const TEXT_LENGTH_MAX = ProviderProfiles::CLEF_TEXT_LIMIT;

	/**
	 * Builds a field.
	 *
	 * @param string      $id          Identifier (option key).
	 * @param string      $type        select, multiselect, toggle or number.
	 * @param string      $label       Name shown in wp-admin.
	 * @param string      $description Help text shown under it.
	 * @param mixed       $initial     Value when nothing is stored.
	 * @param array       $choices     Choices (select, multiselect).
	 * @param string|null $depends_on  Field whose value filters the choices.
	 * @param int|null    $min         Smallest value (number).
	 * @param int|null    $max         Largest value (number).
	 * @throws InvalidArgumentException When the identifier or type is invalid.
	 *
	 * @phpstan-param list<array{value: string, label: string, parents?: list<string>}> $choices
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $type,
		public readonly string $label,
		public readonly string $description,
		public readonly mixed $initial,
		public readonly array $choices = array(),
		public readonly ?string $depends_on = null,
		public readonly ?int $min = null,
		public readonly ?int $max = null,
	) {
		if ( 1 !== preg_match( self::ID_PATTERN, $id ) ) {
			throw new InvalidArgumentException( 'Field identifiers use 1 to 32 lowercase letters, digits or underscores.' );
		}
		if ( ! in_array( $type, array( self::SELECT, self::MULTISELECT, self::TOGGLE, self::NUMBER ), true ) ) {
			throw new InvalidArgumentException( 'Unknown field type.' );
		}
		if ( null !== $min && null !== $max && $min > $max ) {
			throw new InvalidArgumentException( 'A number field needs min <= max.' );
		}
	}

	/**
	 * The "Maximum text length" field: characters of each text sent to the
	 * model. Fewer cost less (input tokens are paid), more read further into
	 * long texts. Read it with SourceSettings::text_length(), which also
	 * applies the selected model's limit.
	 *
	 * @param int $initial Default length.
	 */
	public static function text_length( int $initial ): self {
		return new self(
			self::TEXT_LENGTH,
			self::NUMBER,
			__( 'Maximum text length', 'sortcapy' ),
			sprintf(
				/* translators: 1: smallest length, 2: largest length, 3: limit of the selected model. */
				__( 'Characters of each text sent to the model; the rest is cut. Fewer characters cost less, more read further into long texts. Between %1$s and %2$s; the selected model reads at most %3$s in every language, so longer texts are cut there.', 'sortcapy' ),
				number_format_i18n( self::TEXT_LENGTH_MIN ),
				number_format_i18n( self::TEXT_LENGTH_MAX ),
				number_format_i18n( Settings::text_limit() )
			),
			$initial,
			array(),
			null,
			self::TEXT_LENGTH_MIN,
			self::TEXT_LENGTH_MAX
		);
	}

	/**
	 * Validates a value. Choices of a dependent field are filtered by the
	 * parent's value.
	 *
	 * @param mixed       $value        Input.
	 * @param string|null $parent_value Current value of the depends_on field.
	 * @return bool|int|string|list<string>
	 * @throws InvalidArgumentException With a translated message when invalid.
	 */
	public function sanitize( mixed $value, ?string $parent_value = null ): bool|int|string|array {
		if ( self::TOGGLE === $this->type ) {
			return (bool) $value;
		}
		if ( self::NUMBER === $this->type ) {
			$number = is_int( $value ) || ( is_string( $value ) && 1 === preg_match( '/^-?\d{1,9}$/', $value ) ) ? (int) $value : null;
			if ( null === $number || ( null !== $this->min && $number < $this->min ) || ( null !== $this->max && $number > $this->max ) ) {
				throw new InvalidArgumentException(
					sprintf(
						/* translators: 1: smallest value, 2: largest value, 3: setting name. */
						__( 'Enter a whole number between %1$s and %2$s for "%3$s".', 'sortcapy' ),
						number_format_i18n( $this->min ?? 0 ),
						number_format_i18n( $this->max ?? PHP_INT_MAX ),
						$this->label
					)
				);
			}
			return $number;
		}

		$allowed = $this->allowed( $parent_value );

		if ( self::SELECT === $this->type ) {
			if ( ! is_string( $value ) || ! in_array( $value, $allowed, true ) ) {
				/* translators: %s: setting name. */
				throw new InvalidArgumentException( sprintf( __( 'Choose a valid value for "%s".', 'sortcapy' ), $this->label ) );
			}
			return $value;
		}

		if ( ! is_array( $value ) ) {
			/* translators: %s: setting name. */
			throw new InvalidArgumentException( sprintf( __( 'Choose one or more values for "%s".', 'sortcapy' ), $this->label ) );
		}
		$values = array_values( array_unique( array_filter( $value, static fn ( $item ): bool => is_string( $item ) && in_array( $item, $allowed, true ) ) ) );
		if ( array() === $values ) {
			/* translators: %s: setting name. */
			throw new InvalidArgumentException( sprintf( __( 'Choose one or more values for "%s".', 'sortcapy' ), $this->label ) );
		}
		return $values;
	}

	/**
	 * Values allowed for this parent value.
	 *
	 * @param string|null $parent_value Value of the depends_on field.
	 * @return list<string>
	 */
	public function allowed( ?string $parent_value = null ): array {
		$values = array();
		foreach ( $this->choices as $choice ) {
			if ( null !== $this->depends_on && null !== $parent_value && isset( $choice['parents'] ) && ! in_array( $parent_value, $choice['parents'], true ) ) {
				continue;
			}
			$values[] = $choice['value'];
		}
		return $values;
	}

	/**
	 * Plain array (REST).
	 *
	 * @return array{id: string, type: string, label: string, description: string, default: mixed, choices: list<array{value: string, label: string, parents?: list<string>}>, depends_on: string|null, min: int|null, max: int|null}
	 */
	public function to_array(): array {
		return array(
			'id'          => $this->id,
			'type'        => $this->type,
			'label'       => $this->label,
			'description' => $this->description,
			'default'     => $this->initial,
			'choices'     => $this->choices,
			'depends_on'  => $this->depends_on,
			'min'         => $this->min,
			'max'         => $this->max,
		);
	}
}
