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
 * Configure dialog of SortCapy > Integrations.
 *
 * - select:      one value among the choices;
 * - multiselect: one or more values among the choices; `min: 0` lets it be
 *                empty (Source API 1.6);
 * - toggle:      true or false;
 * - number:      a whole number between `min` and `max` (Source API 1.3);
 * - email:       optional, one or more addresses separated by commas, each
 *                checked with is_email() (Source API 1.4);
 * - url:         optional, an https address, or http on a local or
 *                development site (wp_get_environment_type()) (Source API 1.4).
 *
 * E-mail and URL fields describe a category (Source::category_fields()):
 * routing addresses and webhooks of the form Sources.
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
	public const EMAIL       = 'email';
	public const URL         = 'url';

	/**
	 * Most addresses an e-mail field accepts.
	 */
	public const MAX_ADDRESSES = 10;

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
	 * @param string      $type        select, multiselect, toggle, number, email or url.
	 * @param string      $label       Name shown in wp-admin.
	 * @param string      $description Help text shown under it.
	 * @param mixed       $initial     Value when nothing is stored.
	 * @param array       $choices     Choices (select, multiselect).
	 * @param string|null $depends_on  Field whose value filters the choices.
	 * @param int|null    $min         Smallest value (number); 0 lets a multiselect be empty (1.6).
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
		if ( ! in_array( $type, array( self::SELECT, self::MULTISELECT, self::TOGGLE, self::NUMBER, self::EMAIL, self::URL ), true ) ) {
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
		if ( self::EMAIL === $this->type ) {
			return $this->sanitize_email( $value );
		}
		if ( self::URL === $this->type ) {
			return $this->sanitize_url( $value );
		}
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
			// The REST API turns a numeric choice ("768") into an integer.
			$value = is_int( $value ) ? (string) $value : $value;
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
		if ( array() === $values && ! $this->may_be_empty() ) {
			/* translators: %s: setting name. */
			throw new InvalidArgumentException( sprintf( __( 'Choose one or more values for "%s".', 'sortcapy' ), $this->label ) );
		}
		return $values;
	}

	/**
	 * Whether a multiselect may have no value (`min: 0`, Source API 1.6).
	 */
	public function may_be_empty(): bool {
		return self::MULTISELECT === $this->type && 0 === $this->min;
	}

	/**
	 * E-mail field: '' or addresses separated by commas, each valid.
	 *
	 * @param mixed $value Input.
	 * @throws InvalidArgumentException With a translated message when invalid.
	 */
	private function sanitize_email( mixed $value ): string {
		if ( ! is_string( $value ) ) {
			throw new InvalidArgumentException( $this->email_error() );
		}
		$addresses = array_values( array_filter( array_map( 'trim', explode( ',', $value ) ), static fn ( string $part ): bool => '' !== $part ) );
		if ( count( $addresses ) > self::MAX_ADDRESSES ) {
			throw new InvalidArgumentException( $this->email_error() );
		}
		foreach ( $addresses as $address ) {
			// is_email() refuses line breaks, so no header can be injected.
			if ( false === is_email( $address ) ) {
				throw new InvalidArgumentException( $this->email_error() );
			}
		}
		return implode( ', ', $addresses );
	}

	/**
	 * Message of an invalid e-mail field.
	 */
	private function email_error(): string {
		return sprintf(
			/* translators: 1: setting name, 2: most addresses. */
			__( 'Enter valid e-mail addresses for "%1$s", separated by commas (at most %2$d), or leave it empty.', 'sortcapy' ),
			$this->label,
			self::MAX_ADDRESSES
		);
	}

	/**
	 * URL field: '' or an https URL (http only on a local or development
	 * site). Whether the host is public is checked when the request is sent
	 * (wp_safe_remote_post()), since DNS can change.
	 *
	 * @param mixed $value Input.
	 * @throws InvalidArgumentException With a translated message when invalid.
	 */
	private function sanitize_url( mixed $value ): string {
		$value = is_string( $value ) ? trim( $value ) : null;
		if ( '' === $value ) {
			return '';
		}
		$schemes = self::insecure_urls_allowed() ? array( 'https', 'http' ) : array( 'https' );
		$url     = null === $value ? '' : esc_url_raw( $value, $schemes );
		$host    = '' === $url ? null : wp_parse_url( $url, PHP_URL_HOST );
		if ( '' === $url || $url !== $value || ! is_string( $host ) || '' === $host || mb_strlen( $url ) > 2000 ) {
			throw new InvalidArgumentException(
				sprintf(
					/* translators: %s: setting name. */
					__( 'Enter a valid https:// address for "%s", or leave it empty.', 'sortcapy' ),
					$this->label
				)
			);
		}
		return $url;
	}

	/**
	 * Whether http:// URLs are accepted: only on local and development sites.
	 */
	public static function insecure_urls_allowed(): bool {
		return in_array( wp_get_environment_type(), array( 'local', 'development' ), true );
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
	 * @return array{id: string, type: string, label: string, description: string, default: mixed, choices: list<array{value: string, label: string, parents?: list<string>}>, depends_on: string|null, min: int|null, max: int|null, disabled_reason: string|null}
	 */
	public function to_array(): array {
		return array(
			'id'              => $this->id,
			'type'            => $this->type,
			'label'           => $this->label,
			'description'     => $this->description,
			'default'         => $this->initial,
			'choices'         => $this->choices,
			'depends_on'      => $this->depends_on,
			'min'             => $this->min,
			'max'             => $this->max,
			// Set by the REST API when the field does not apply now, with why
			// (the "Send images" group with a model that reads no image).
			'disabled_reason' => null,
		);
	}
}
