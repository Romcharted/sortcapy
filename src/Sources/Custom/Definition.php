<?php
/**
 * Definition of a custom Source.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\Custom;

use InvalidArgumentException;

// Exception messages are translated plain text, returned in a WP_Error.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * What the owner gives when creating a custom Source in the admin (lot 18
 * bis): its identifier, name, description and the instruction the model
 * reads. Everything else (enabled, thresholds, categories, e-mails, webhook,
 * labels) is a Source setting, stored in `sortcapy_sources` like any
 * Source's.
 */
final class Definition {

	/**
	 * Every custom Source identifier starts with this prefix, so that no
	 * Source of SortCapy or of another plugin ever takes it.
	 */
	public const PREFIX = 'custom_';

	/**
	 * The identifier: the prefix, then 1 to 25 lowercase letters, digits or
	 * underscores (32 characters in all, like any Source).
	 */
	public const ID_PATTERN = '/^custom_[a-z0-9_]{1,25}$/';

	public const NAME_MAX = 60;

	public const DESCRIPTION_MAX = 200;

	public const INSTRUCTIONS_MAX = 500;

	/**
	 * Builds a definition (already validated: use from_array()).
	 *
	 * @param string $id           Identifier.
	 * @param string $name         Name shown in the admin.
	 * @param string $description  Description shown in the admin.
	 * @param string $instructions What the model decides, in its words.
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $name,
		public readonly string $description,
		public readonly string $instructions,
	) {
	}

	/**
	 * Validates a definition.
	 *
	 * @param array<mixed>    $data Values: id, name, description, instructions.
	 * @param Definition|null $base Current definition (an update keeps its identifier and missing values).
	 * @throws InvalidArgumentException With a translated message when invalid.
	 */
	public static function from_array( array $data, ?self $base = null ): self {
		$id = null === $base ? ( is_string( $data['id'] ?? null ) ? trim( $data['id'] ) : '' ) : $base->id;
		if ( 1 !== preg_match( self::ID_PATTERN, $id ) ) {
			throw new InvalidArgumentException( __( 'A custom source identifier starts with "custom_", followed by 1 to 25 lowercase letters, digits or underscores.', 'sortcapy' ) );
		}

		$name = self::text( $data, 'name', $base->name ?? '', false );
		if ( '' === $name || mb_strlen( $name ) > self::NAME_MAX ) {
			/* translators: %d: maximum length. */
			throw new InvalidArgumentException( sprintf( __( 'Give the source a name of 1 to %d characters.', 'sortcapy' ), self::NAME_MAX ) );
		}

		$description = self::text( $data, 'description', $base->description ?? '', false );
		if ( mb_strlen( $description ) > self::DESCRIPTION_MAX ) {
			/* translators: %d: maximum length. */
			throw new InvalidArgumentException( sprintf( __( 'The description has at most %d characters.', 'sortcapy' ), self::DESCRIPTION_MAX ) );
		}

		$instructions = self::text( $data, 'instructions', $base->instructions ?? '', true );
		if ( '' === $instructions || mb_strlen( $instructions ) > self::INSTRUCTIONS_MAX ) {
			/* translators: %d: maximum length. */
			throw new InvalidArgumentException( sprintf( __( 'Say what SortCapy should decide in 1 to %d characters.', 'sortcapy' ), self::INSTRUCTIONS_MAX ) );
		}

		return new self( $id, $name, $description, $instructions );
	}

	/**
	 * An identifier made from a name: the prefix and the name in lowercase
	 * letters, digits and underscores (`Support tickets` → `custom_support_tickets`).
	 *
	 * @param string $name Name.
	 */
	public static function id_from_name( string $name ): string {
		$slug = strtolower( remove_accents( $name ) );
		$slug = trim( (string) preg_replace( '/[^a-z0-9]+/', '_', $slug ), '_' );
		$slug = substr( $slug, 0, 25 );
		$slug = rtrim( $slug, '_' );
		return self::PREFIX . ( '' === $slug ? 'source' : $slug );
	}

	/**
	 * The stored shape.
	 *
	 * @return array{id: string, name: string, description: string, instructions: string}
	 */
	public function to_array(): array {
		return array(
			'id'           => $this->id,
			'name'         => $this->name,
			'description'  => $this->description,
			'instructions' => $this->instructions,
		);
	}

	/**
	 * A text value, sanitized, or the base value when missing.
	 *
	 * @param array<mixed> $data      Values.
	 * @param string       $key       Key.
	 * @param string       $fallback  Base value.
	 * @param bool         $multiline Whether line breaks are kept.
	 * @throws InvalidArgumentException When the value is not a string.
	 */
	private static function text( array $data, string $key, string $fallback, bool $multiline ): string {
		if ( ! array_key_exists( $key, $data ) ) {
			return $fallback;
		}
		if ( ! is_string( $data[ $key ] ) ) {
			/* translators: %s: field name. */
			throw new InvalidArgumentException( sprintf( __( 'The %s must be text.', 'sortcapy' ), $key ) );
		}
		return trim( $multiline ? sanitize_textarea_field( $data[ $key ] ) : sanitize_text_field( $data[ $key ] ) );
	}
}
