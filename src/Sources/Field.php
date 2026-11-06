<?php
/**
 * One Source-specific setting.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources;

use InvalidArgumentException;

// Exception messages are translated plain text, escaped where rendered.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * A setting a Source declares with settings_fields() (Source API 1.2): the
 * core stores it with the thresholds, validates it and renders it in the
 * Configure dialog of SortCapy > Sources.
 *
 * - select:      one value among the choices;
 * - multiselect: one or more values among the choices;
 * - toggle:      true or false.
 *
 * A choice may only apply to some values of another field (`depends_on`):
 * the taxonomies of the Posts Source depend on the chosen post type. Values
 * that do not apply to the current parent value are dropped on validation.
 */
final class Field {

	public const SELECT      = 'select';
	public const MULTISELECT = 'multiselect';
	public const TOGGLE      = 'toggle';

	public const ID_PATTERN = '/^[a-z0-9_]{1,32}$/';

	/**
	 * Builds a field.
	 *
	 * @param string      $id          Identifier (option key).
	 * @param string      $type        select, multiselect or toggle.
	 * @param string      $label       Name shown in wp-admin.
	 * @param string      $description Help text shown under it.
	 * @param mixed       $initial     Value when nothing is stored.
	 * @param array       $choices     Choices (select, multiselect).
	 * @param string|null $depends_on  Field whose value filters the choices.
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
	) {
		if ( 1 !== preg_match( self::ID_PATTERN, $id ) ) {
			throw new InvalidArgumentException( 'Field identifiers use 1 to 32 lowercase letters, digits or underscores.' );
		}
		if ( ! in_array( $type, array( self::SELECT, self::MULTISELECT, self::TOGGLE ), true ) ) {
			throw new InvalidArgumentException( 'Unknown field type.' );
		}
	}

	/**
	 * Validates a value. Choices of a dependent field are filtered by the
	 * parent's value.
	 *
	 * @param mixed       $value        Input.
	 * @param string|null $parent_value Current value of the depends_on field.
	 * @return bool|string|list<string>
	 * @throws InvalidArgumentException With a translated message when invalid.
	 */
	public function sanitize( mixed $value, ?string $parent_value = null ): bool|string|array {
		if ( self::TOGGLE === $this->type ) {
			return (bool) $value;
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
	 * @return array{id: string, type: string, label: string, description: string, default: mixed, choices: list<array{value: string, label: string, parents?: list<string>}>, depends_on: string|null}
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
		);
	}
}
