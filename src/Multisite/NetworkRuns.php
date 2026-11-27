<?php
/**
 * Network bulk runs.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Multisite;

/**
 * The latest network bulk runs, in the network option
 * `sortcapy_network_bulk_runs`: which Source, which selection, which sites,
 * who started it and its state. Only identifiers and settings: no content,
 * no object identifier. Each site keeps its own part (SiteRun) and its job.
 *
 * Written only by super admins' requests (NetworkBulk).
 */
final class NetworkRuns {

	public const OPTION = 'sortcapy_network_bulk_runs';

	/**
	 * Runs kept in the history.
	 */
	public const KEEP = 20;

	// States of a run. The rest (ready, running, done) is read from the sites.
	public const ESTIMATING = 'estimating';
	public const STARTED    = 'started';
	public const CANCELLED  = 'cancelled';

	/**
	 * A run.
	 *
	 * @param int $id Run identifier.
	 * @return array{id: int, source: string, selection: array<string, mixed>, per_request: int, sites: list<int>, user_id: int, state: string, created_at: int, started_at: int, finished_at: int, paused: bool}|null
	 */
	public function get( int $id ): ?array {
		foreach ( $this->all() as $run ) {
			if ( $run['id'] === $id ) {
				return $run;
			}
		}
		return null;
	}

	/**
	 * The runs, latest first.
	 *
	 * @return list<array{id: int, source: string, selection: array<string, mixed>, per_request: int, sites: list<int>, user_id: int, state: string, created_at: int, started_at: int, finished_at: int, paused: bool}>
	 */
	public function all(): array {
		$runs = array();
		foreach ( $this->stored()['runs'] as $run ) {
			$parsed = self::parse( $run );
			if ( null !== $parsed ) {
				$runs[] = $parsed;
			}
		}
		return $runs;
	}

	/**
	 * Records a new run and returns its identifier.
	 *
	 * @param string               $source      Source identifier.
	 * @param array<string, mixed> $selection   Selection (status, after, before, unclassified).
	 * @param int                  $per_request Objects per request.
	 * @param int[]                $sites       Site identifiers.
	 * @param int                  $user_id     Super admin who started it.
	 *
	 * @phpstan-param list<int> $sites
	 */
	public function add( string $source, array $selection, int $per_request, array $sites, int $user_id ): int {
		$stored = $this->stored();
		$id     = $stored['next_id'];
		array_unshift(
			$stored['runs'],
			array(
				'id'          => $id,
				'source'      => $source,
				'selection'   => $selection,
				'per_request' => $per_request,
				'sites'       => array_values( $sites ),
				'user_id'     => $user_id,
				'state'       => self::ESTIMATING,
				'created_at'  => time(),
				'started_at'  => 0,
				'finished_at' => 0,
			)
		);
		$stored['runs']    = array_slice( $stored['runs'], 0, self::KEEP );
		$stored['next_id'] = $id + 1;
		update_site_option( self::OPTION, $stored );
		return $id;
	}

	/**
	 * Changes the state of a run.
	 *
	 * @param int    $id    Run identifier.
	 * @param string $state New state.
	 */
	public function set_state( int $id, string $state ): void {
		$stored = $this->stored();
		foreach ( $stored['runs'] as $index => $run ) {
			if ( is_array( $run ) && ( $run['id'] ?? null ) === $id ) {
				$stored['runs'][ $index ]['state'] = $state;
				if ( self::STARTED === $state ) {
					$stored['runs'][ $index ]['started_at'] = time();
				}
				if ( self::CANCELLED === $state ) {
					$stored['runs'][ $index ]['finished_at'] = time();
				}
			}
		}
		update_site_option( self::OPTION, $stored );
	}

	/**
	 * Remembers whether the run is paused, so a site that starts its job
	 * after the pause starts it paused.
	 *
	 * @param int  $id     Run identifier.
	 * @param bool $paused Whether the run is paused.
	 */
	public function set_paused( int $id, bool $paused ): void {
		$stored = $this->stored();
		foreach ( $stored['runs'] as $index => $run ) {
			if ( is_array( $run ) && ( $run['id'] ?? null ) === $id ) {
				$stored['runs'][ $index ]['paused'] = $paused;
			}
		}
		update_site_option( self::OPTION, $stored );
	}

	/**
	 * The stored option, with its defaults.
	 *
	 * @return array{next_id: int, runs: list<mixed>}
	 */
	private function stored(): array {
		$stored = is_multisite() ? get_site_option( self::OPTION, array() ) : array();
		$stored = is_array( $stored ) ? $stored : array();
		return array(
			'next_id' => isset( $stored['next_id'] ) && is_int( $stored['next_id'] ) && $stored['next_id'] > 0 ? $stored['next_id'] : 1,
			'runs'    => isset( $stored['runs'] ) && is_array( $stored['runs'] ) ? array_values( $stored['runs'] ) : array(),
		);
	}

	/**
	 * A well-formed run, or null.
	 *
	 * @param mixed $run Stored run.
	 * @return array{id: int, source: string, selection: array<string, mixed>, per_request: int, sites: list<int>, user_id: int, state: string, created_at: int, started_at: int, finished_at: int, paused: bool}|null
	 */
	private static function parse( mixed $run ): ?array {
		if ( ! is_array( $run ) || ! isset( $run['id'], $run['source'], $run['state'] ) || ! is_int( $run['id'] ) || ! is_string( $run['source'] ) || ! is_string( $run['state'] ) ) {
			return null;
		}
		$sites = array();
		foreach ( is_array( $run['sites'] ?? null ) ? $run['sites'] : array() as $site ) {
			if ( is_numeric( $site ) ) {
				$sites[] = (int) $site;
			}
		}
		$selection = array();
		if ( isset( $run['selection'] ) && is_array( $run['selection'] ) ) {
			foreach ( $run['selection'] as $key => $value ) {
				$selection[ (string) $key ] = $value;
			}
		}
		$int = static fn ( string $key ): int => isset( $run[ $key ] ) && is_numeric( $run[ $key ] ) ? (int) $run[ $key ] : 0;
		return array(
			'id'          => $run['id'],
			'source'      => $run['source'],
			'selection'   => $selection,
			'per_request' => max( 1, $int( 'per_request' ) ),
			'sites'       => $sites,
			'user_id'     => $int( 'user_id' ),
			'state'       => $run['state'],
			'created_at'  => $int( 'created_at' ),
			'started_at'  => $int( 'started_at' ),
			'finished_at' => $int( 'finished_at' ),
			'paused'      => true === ( $run['paused'] ?? false ),
		);
	}
}
