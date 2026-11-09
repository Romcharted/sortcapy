<?php
/**
 * Registered Sources.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources;

/**
 * Holds every Source added on `sortcapy/register_sources`. A Source with an
 * invalid or duplicate identifier, or one that needs a newer Source API than
 * this core provides, is refused and the reason kept for the Sources screen
 * (as Gravity Forms does with $_min_gravityforms_version).
 */
final class Registry {

	/**
	 * Action fired once, with the registry, for third-party Sources.
	 */
	public const REGISTER_ACTION = 'sortcapy/register_sources';

	/**
	 * Accepted Sources, keyed by identifier.
	 *
	 * @var array<string, Source>
	 */
	private array $sources = array();

	/**
	 * Refused Sources: identifier (or class name) => reason.
	 *
	 * @var array<string, string>
	 */
	private array $rejected = array();

	/**
	 * Builds the registry.
	 *
	 * @param string $api_version Source API version of this core.
	 */
	public function __construct( private string $api_version = SORTCAPY_API_VERSION ) {
	}

	/**
	 * Adds a Source.
	 *
	 * @param Source $source Source.
	 * @return bool Whether it was accepted.
	 */
	public function add( Source $source ): bool {
		$id = $source->id();

		if ( 1 !== preg_match( '/^[a-z0-9_]{1,32}$/', $id ) ) {
			$this->rejected[ get_class( $source ) ] = __( 'Its identifier is invalid (1 to 32 lowercase letters, digits or underscores).', 'sortcapy' );
			return false;
		}
		if ( isset( $this->sources[ $id ] ) ) {
			$this->rejected[ $id . ':' . get_class( $source ) ] = sprintf(
				/* translators: %s: source identifier. */
				__( 'Another source already uses the identifier "%s".', 'sortcapy' ),
				$id
			);
			return false;
		}
		if ( version_compare( $source->min_core_version(), $this->api_version, '>' ) ) {
			$this->rejected[ $id ] = sprintf(
				/* translators: 1: source name, 2: required Source API version, 3: available version. */
				__( '%1$s needs version %2$s of the SortCapy source API; this site has version %3$s. Update SortCapy.', 'sortcapy' ),
				$source->label(),
				$source->min_core_version(),
				$this->api_version
			);
			return false;
		}

		$this->sources[ $id ] = $source;
		return true;
	}

	/**
	 * Removes a Source (a custom Source deleted or redefined in the admin,
	 * during the request that changed it).
	 *
	 * @param string $id Identifier.
	 */
	public function remove( string $id ): void {
		unset( $this->sources[ $id ] );
	}

	/**
	 * A Source by identifier.
	 *
	 * @param string $id Identifier.
	 */
	public function get( string $id ): ?Source {
		return $this->sources[ $id ] ?? null;
	}

	/**
	 * Every accepted Source, in registration order.
	 *
	 * @return array<string, Source>
	 */
	public function all(): array {
		return $this->sources;
	}

	/**
	 * Refused Sources and why.
	 *
	 * @return array<string, string>
	 */
	public function rejected(): array {
		return $this->rejected;
	}

	/**
	 * Requirements of a Source that are not met.
	 *
	 * @param Source $source Source.
	 * @return list<Requirement>
	 */
	public function missing( Source $source ): array {
		return array_values( array_filter( $source->requires(), static fn ( Requirement $requirement ): bool => ! $requirement->is_met() ) );
	}

	/**
	 * Whether every requirement of a Source is met.
	 *
	 * @param Source $source Source.
	 */
	public function is_available( Source $source ): bool {
		return array() === $this->missing( $source );
	}
}
