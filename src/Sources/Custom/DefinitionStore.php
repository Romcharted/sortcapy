<?php
/**
 * Stored definitions of the custom Sources.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\Custom;

use InvalidArgumentException;

// Exception messages are translated plain text, returned in a WP_Error.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * One autoloaded option of the site, `sortcapy_custom_sources` (the Registry
 * is built on every request). Its `sortcapy_` prefix is the one uninstall.php
 * removes, on every site of a network. Entries that are no longer valid
 * (edited by hand) are skipped on read.
 */
final class DefinitionStore {

	public const OPTION = 'sortcapy_custom_sources';

	/**
	 * Most custom Sources on one site.
	 */
	public const MAX = 20;

	/**
	 * Every valid definition, in creation order.
	 *
	 * @return array<string, Definition>
	 */
	public function all(): array {
		$stored      = get_option( self::OPTION, array() );
		$definitions = array();
		foreach ( is_array( $stored ) ? $stored : array() as $data ) {
			if ( ! is_array( $data ) ) {
				continue;
			}
			try {
				$definition = Definition::from_array( $data );
			} catch ( InvalidArgumentException ) {
				continue;
			}
			$definitions[ $definition->id ] ??= $definition;
		}
		return $definitions;
	}

	/**
	 * One definition.
	 *
	 * @param string $id Identifier.
	 */
	public function get( string $id ): ?Definition {
		return $this->all()[ $id ] ?? null;
	}

	/**
	 * Creates a definition. Without an identifier, one is made from the name
	 * (with _2, _3… when it is taken).
	 *
	 * @param array<mixed> $data  Values: id (optional), name, description, instructions.
	 * @param string[]     $taken Identifiers of the other Sources of the site.
	 * @throws InvalidArgumentException With a translated message when invalid.
	 *
	 * @phpstan-param list<string> $taken
	 */
	public function create( array $data, array $taken ): Definition {
		$all = $this->all();
		if ( count( $all ) >= self::MAX ) {
			/* translators: %d: maximum number of custom sources. */
			throw new InvalidArgumentException( sprintf( __( 'A site has at most %d custom integrations.', 'sortcapy' ), self::MAX ) );
		}
		$taken = array_merge( $taken, array_keys( $all ) );

		if ( ! is_string( $data['id'] ?? null ) || '' === trim( $data['id'] ) ) {
			$name       = is_string( $data['name'] ?? null ) ? $data['name'] : '';
			$data['id'] = self::free_id( Definition::id_from_name( $name ), $taken );
		}
		$definition = Definition::from_array( $data );
		if ( in_array( $definition->id, $taken, true ) ) {
			/* translators: %s: source identifier. */
			throw new InvalidArgumentException( sprintf( __( 'Another integration already uses the identifier "%s".', 'sortcapy' ), $definition->id ) );
		}

		$all[ $definition->id ] = $definition;
		$this->save( $all );
		return $definition;
	}

	/**
	 * Changes the name, description or instructions of a definition. The
	 * identifier never changes: the code and automations that send items
	 * use it.
	 *
	 * @param string       $id   Identifier.
	 * @param array<mixed> $data Changes.
	 * @throws InvalidArgumentException With a translated message when invalid.
	 */
	public function update( string $id, array $data ): ?Definition {
		$all = $this->all();
		if ( ! isset( $all[ $id ] ) ) {
			return null;
		}
		unset( $data['id'] );
		$all[ $id ] = Definition::from_array( $data, $all[ $id ] );
		$this->save( $all );
		return $all[ $id ];
	}

	/**
	 * Deletes a definition.
	 *
	 * @param string $id Identifier.
	 * @return bool Whether it existed.
	 */
	public function delete( string $id ): bool {
		$all = $this->all();
		if ( ! isset( $all[ $id ] ) ) {
			return false;
		}
		unset( $all[ $id ] );
		$this->save( $all );
		return true;
	}

	/**
	 * The identifier, or the first free one with a number appended.
	 *
	 * @param string   $id    Wanted identifier.
	 * @param string[] $taken Identifiers in use.
	 *
	 * @phpstan-param list<string> $taken
	 */
	private static function free_id( string $id, array $taken ): string {
		if ( ! in_array( $id, $taken, true ) ) {
			return $id;
		}
		for ( $n = 2; $n <= self::MAX + 1; $n++ ) {
			$suffix    = '_' . $n;
			$candidate = substr( $id, 0, 32 - strlen( $suffix ) ) . $suffix;
			if ( ! in_array( $candidate, $taken, true ) ) {
				return $candidate;
			}
		}
		return $id;
	}

	/**
	 * Writes the option.
	 *
	 * @param array<string, Definition> $definitions Definitions.
	 */
	private function save( array $definitions ): void {
		update_option( self::OPTION, array_values( array_map( static fn ( Definition $definition ): array => $definition->to_array(), $definitions ) ), true );
	}
}
