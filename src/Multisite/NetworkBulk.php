<?php
/**
 * Bulk processing on several sites of a network.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Multisite;

use SortCapy\Db\JobRepository;
use SortCapy\Db\Migrator;
use SortCapy\Jobs\BulkJobs;
use SortCapy\Jobs\BulkScheduler;
use SortCapy\Jobs\Job;
use SortCapy\Jobs\Pack;
use SortCapy\Pipeline\Scheduler;
use WP_Error;

/**
 * Network Admin > SortCapy > Existing content: estimates, starts, follows and stops the
 * same bulk job on several sites, for super admins.
 *
 * A Source only exists in a request of its own site (its plugins, post types
 * and taxonomies are not loaded elsewhere), so this class never counts,
 * estimates nor classifies anything itself:
 *
 * - estimating and starting are Action Scheduler actions queued in each
 *   site's own queue (SiteRun), which write the site's own option;
 * - the queues of sites without traffic are woken by a non-blocking request
 *   to their wp-cron.php, at most once a minute per site, as WordPress
 *   itself does (spawn_cron());
 * - pausing, resuming and stopping change the status of each site's job in
 *   that site's table, which the runner reads between two objects;
 * - following reads each site's option and job.
 *
 * The run itself (NetworkRuns) only holds identifiers and settings.
 */
final class NetworkBulk {

	/**
	 * Most sites in one run.
	 */
	public const MAX_SITES = 100;

	/**
	 * Seconds between two wake-ups of the same site's queue.
	 */
	public const KICK_INTERVAL = 60;

	/**
	 * Network transient of the latest wake-up of each site.
	 */
	public const KICKS = 'sortcapy_network_kicks';

	/**
	 * Builds the orchestration.
	 *
	 * @param NetworkRuns   $runs      Runs of the network.
	 * @param BulkJobs      $jobs      Bulk jobs (status changes only, under switch_to_blog()).
	 * @param JobRepository $repo      Jobs table of the switched site.
	 * @param BulkScheduler $scheduler Bulk scheduler.
	 * @param Migrator      $migrator  Schema version of the switched site.
	 */
	public function __construct(
		private NetworkRuns $runs,
		private BulkJobs $jobs,
		private JobRepository $repo,
		private BulkScheduler $scheduler,
		private Migrator $migrator,
	) {
	}

	/**
	 * Sources that can be classified in bulk, as this request knows them:
	 * a site where one is missing says so when it estimates.
	 *
	 * @return list<array{id: string, label: string, statuses: list<array{value: string, label: string}>}>
	 */
	public function sources(): array {
		$sources = array();
		foreach ( $this->jobs->sources() as $source ) {
			$statuses = array();
			foreach ( $source->bulk_statuses() as $value => $label ) {
				$statuses[] = array(
					'value' => (string) $value,
					'label' => $label,
				);
			}
			$sources[] = array(
				'id'       => $source->id(),
				'label'    => $source->label(),
				'statuses' => $statuses,
			);
		}
		return $sources;
	}

	/**
	 * Creates a run and queues its estimate on every site.
	 *
	 * @param string               $source      Source identifier.
	 * @param array<string, mixed> $selection   Selection: status, after, before, unclassified.
	 * @param int                  $per_request Objects per request.
	 * @param int[]                $sites       Site identifiers.
	 * @param int                  $user_id     Super admin.
	 * @return int|WP_Error The run identifier.
	 *
	 * @phpstan-param list<int> $sites
	 */
	public function create( string $source, array $selection, int $per_request, array $sites, int $user_id ): int|WP_Error {
		if ( ! Scheduler::action_scheduler_ready() ) {
			return new WP_Error( 'sortcapy_scheduler_missing', __( 'Action Scheduler is not loaded.', 'sortcapy' ), array( 'status' => 500 ) );
		}
		$sites = array_values( array_unique( array_map( 'intval', $sites ) ) );
		if ( array() === $sites ) {
			return new WP_Error( 'sortcapy_no_site', __( 'Choose at least one site.', 'sortcapy' ), array( 'status' => 400 ) );
		}
		if ( count( $sites ) > self::MAX_SITES ) {
			return new WP_Error(
				'sortcapy_too_many_sites',
				sprintf(
					/* translators: %d: number of sites. */
					__( 'Choose at most %d sites per run.', 'sortcapy' ),
					self::MAX_SITES
				),
				array( 'status' => 400 )
			);
		}
		foreach ( $sites as $site ) {
			if ( ! self::belongs( $site ) ) {
				return new WP_Error( 'sortcapy_unknown_site', __( 'One of the sites is not part of this network.', 'sortcapy' ), array( 'status' => 400 ) );
			}
		}

		$latest = $this->runs->all()[0] ?? null;
		if ( null !== $latest && NetworkRuns::CANCELLED !== $latest['state'] ) {
			if ( NetworkRuns::STARTED === $latest['state'] && $this->is_active( $latest ) ) {
				return new WP_Error( 'sortcapy_run_active', __( 'A network run is still in progress. Stop it or wait for it to finish first.', 'sortcapy' ), array( 'status' => 409 ) );
			}
			if ( NetworkRuns::ESTIMATING === $latest['state'] ) {
				// Estimated but never started: the new run replaces it.
				$this->cancel( $latest['id'] );
			}
		}

		$id             = $this->runs->add( $source, self::selection( $selection ), max( 1, min( Pack::MAX_ITEMS, $per_request ) ), $sites, $user_id );
		$network_active = Network::is_network_active();
		foreach ( $sites as $site ) {
			$this->on_site(
				$site,
				function () use ( $id, $network_active ): void {
					if ( ! $this->ready_here( $network_active ) ) {
						SiteRun::write( $id, SiteRun::UNAVAILABLE );
						return;
					}
					SiteRun::write(
						$id,
						SiteRun::QUEUED,
						array(
							'job_id' => 0,
							'error'  => '',
						)
					);
					as_enqueue_async_action( SiteRun::ESTIMATE_HOOK, array( $id ), BulkScheduler::GROUP );
				}
			);
		}
		$this->kick( $sites, true );
		return $id;
	}

	/**
	 * Starts the run on every site whose estimate is ready.
	 *
	 * @param int $id Run identifier.
	 * @return true|WP_Error
	 */
	public function start( int $id ): bool|WP_Error {
		$run = $this->runs->get( $id );
		if ( null === $run ) {
			return self::not_found();
		}
		if ( NetworkRuns::ESTIMATING !== $run['state'] ) {
			return new WP_Error( 'sortcapy_run_state', __( 'This run was already started or stopped.', 'sortcapy' ), array( 'status' => 409 ) );
		}

		$started = array();
		foreach ( $run['sites'] as $site ) {
			$this->on_site(
				$site,
				function () use ( $id, $site, &$started ): void {
					$part = SiteRun::read( $id );
					if ( null === $part || SiteRun::ESTIMATED !== $part['state'] ) {
						return;
					}
					SiteRun::write( $id, SiteRun::STARTING );
					as_enqueue_async_action( SiteRun::START_HOOK, array( $id ), BulkScheduler::GROUP );
					$started[] = $site;
				}
			);
		}
		if ( array() === $started ) {
			return new WP_Error( 'sortcapy_nothing_to_start', __( 'No site has anything to clean up with this selection.', 'sortcapy' ), array( 'status' => 400 ) );
		}
		$this->runs->set_state( $id, NetworkRuns::STARTED );
		$this->kick( $started, true );
		return true;
	}

	/**
	 * Pauses, resumes or stops the run on every site.
	 *
	 * @param int    $id        Run identifier.
	 * @param string $operation pause, resume or cancel.
	 * @return true|WP_Error
	 */
	public function control( int $id, string $operation ): bool|WP_Error {
		$run = $this->runs->get( $id );
		if ( null === $run ) {
			return self::not_found();
		}
		if ( 'cancel' === $operation ) {
			$this->cancel( $id );
			return true;
		}
		if ( NetworkRuns::STARTED !== $run['state'] ) {
			return new WP_Error( 'sortcapy_run_state', __( 'Only a started run can be paused or resumed.', 'sortcapy' ), array( 'status' => 409 ) );
		}
		// Remembered first: a site still starting its job reads it once the job exists.
		$this->runs->set_paused( $id, 'pause' === $operation );
		$resumed = array();
		foreach ( $run['sites'] as $site ) {
			$this->on_site(
				$site,
				function () use ( $id, $site, $operation, &$resumed ): void {
					$part = SiteRun::read( $id );
					if ( null === $part || $part['job_id'] <= 0 ) {
						return;
					}
					$job = $this->repo->get( $part['job_id'] );
					if ( null === $job ) {
						return;
					}
					if ( 'pause' === $operation && Job::RUNNING === $job->status ) {
						$this->jobs->pause( $job->id );
					} elseif ( 'resume' === $operation && Job::PAUSED === $job->status ) {
						$this->jobs->resume( $job->id );
						$resumed[] = $site;
					}
				}
			);
		}//end foreach
		$this->kick( $resumed, true );
		return true;
	}

	/**
	 * Stops the run: nothing more is estimated or started, and every job it
	 * started is cancelled. Decisions already taken stay.
	 *
	 * @param int $id Run identifier.
	 */
	public function cancel( int $id ): void {
		$run = $this->runs->get( $id );
		if ( null === $run ) {
			return;
		}
		$this->runs->set_state( $id, NetworkRuns::CANCELLED );
		foreach ( $run['sites'] as $site ) {
			$this->on_site(
				$site,
				function () use ( $id ): void {
					$part = SiteRun::read( $id );
					if ( null === $part ) {
						return;
					}
					if ( function_exists( 'as_unschedule_all_actions' ) ) {
						as_unschedule_all_actions( SiteRun::ESTIMATE_HOOK, array( $id ), BulkScheduler::GROUP );
						as_unschedule_all_actions( SiteRun::START_HOOK, array( $id ), BulkScheduler::GROUP );
					}
					if ( $part['job_id'] > 0 ) {
						$job = $this->repo->get( $part['job_id'] );
						if ( null !== $job && $job->is_active() ) {
							$this->jobs->cancel( $job->id );
						}
						return;
					}
					if ( in_array( $part['state'], array( SiteRun::QUEUED, SiteRun::ESTIMATED, SiteRun::STARTING ), true ) ) {
						SiteRun::write( $id, SiteRun::CANCELLED );
					}
				}
			);
		}//end foreach
	}

	/**
	 * Wakes the queues of the sites that still have work, at most once a
	 * minute each, while the network screen is open.
	 *
	 * @param int $id Run identifier.
	 * @return true|WP_Error
	 */
	public function tick( int $id ): bool|WP_Error {
		$run = $this->runs->get( $id );
		if ( null === $run ) {
			return self::not_found();
		}
		if ( NetworkRuns::CANCELLED === $run['state'] ) {
			return true;
		}
		$waiting = array();
		foreach ( $this->rows( $run ) as $row ) {
			if ( in_array( $row['state'], array( SiteRun::QUEUED, SiteRun::STARTING ), true ) || Job::RUNNING === ( $row['job']['status'] ?? null ) ) {
				$waiting[] = $row['id'];
			}
		}
		$this->kick( $waiting, false );
		return true;
	}

	/**
	 * A run with one row per site and the totals.
	 *
	 * @param int $id Run identifier.
	 * @return array<string, mixed>|WP_Error
	 */
	public function describe( int $id ): array|WP_Error {
		$run = $this->runs->get( $id );
		if ( null === $run ) {
			return self::not_found();
		}
		$rows     = $this->rows( $run );
		$totals   = array(
			'sites'       => count( $rows ),
			'count'       => 0,
			'low_nanos'   => 0,
			'high_nanos'  => 0,
			'spent_nanos' => 0,
			'handled'     => 0,
			'total'       => 0,
		);
		$pending  = false;
		$active   = false;
		$running  = false;
		$estimate = 0;
		foreach ( $rows as $row ) {
			if ( in_array( $row['state'], array( SiteRun::ESTIMATED, SiteRun::STARTING, SiteRun::STARTED ), true ) ) {
				$totals['count']      += $row['count'];
				$totals['low_nanos']  += $row['low_nanos'];
				$totals['high_nanos'] += $row['high_nanos'];
			}
			if ( SiteRun::ESTIMATED === $row['state'] ) {
				++$estimate;
			}
			if ( SiteRun::QUEUED === $row['state'] ) {
				$pending = true;
			}
			if ( SiteRun::STARTING === $row['state'] ) {
				$active  = true;
				$running = $running || ! $run['paused'];
			}
			if ( null !== $row['job'] ) {
				$totals['spent_nanos'] += $row['job']['spent_nanos'];
				$totals['handled']     += $row['job']['handled'];
				$totals['total']       += $row['job']['total'];
				if ( in_array( $row['job']['status'], array( Job::RUNNING, Job::PAUSED ), true ) ) {
					$active  = true;
					$running = $running || Job::RUNNING === $row['job']['status'];
				}
			}
		}//end foreach

		$state = match ( $run['state'] ) {
			NetworkRuns::CANCELLED  => 'cancelled',
			NetworkRuns::ESTIMATING => $pending ? 'estimating' : 'ready',
			default                 => $active ? ( $running ? 'running' : 'paused' ) : 'done',
		};

		return array(
			'id'          => $run['id'],
			'source'      => $run['source'],
			'selection'   => $run['selection'],
			'per_request' => $run['per_request'],
			'state'       => $state,
			'startable'   => $estimate,
			'created_at'  => gmdate( 'c', $run['created_at'] ),
			'started_at'  => $run['started_at'] > 0 ? gmdate( 'c', $run['started_at'] ) : null,
			'sites'       => $rows,
			'totals'      => $totals,
		);
	}

	/**
	 * The latest runs, without their rows. Only the newest can still be moving
	 * (create() refuses a second one), so an older started run is done.
	 *
	 * @return list<array{id: int, source: string, state: string, sites: int, created_at: string}>
	 */
	public function history(): array {
		$runs = array();
		foreach ( $this->runs->all() as $index => $run ) {
			$state = NetworkRuns::STARTED === $run['state'] ? 'done' : $run['state'];
			if ( 0 === $index ) {
				$latest = $this->describe( $run['id'] );
				$state  = is_array( $latest ) && is_string( $latest['state'] ) ? $latest['state'] : $state;
			}
			$runs[] = array(
				'id'         => $run['id'],
				'source'     => $run['source'],
				'state'      => $state,
				'sites'      => count( $run['sites'] ),
				'created_at' => gmdate( 'c', $run['created_at'] ),
			);
		}
		return $runs;
	}

	/**
	 * The latest run's identifier, if any.
	 */
	public function latest_id(): ?int {
		return $this->runs->all()[0]['id'] ?? null;
	}

	/**
	 * One row per site of a run, read from each site's option and job.
	 *
	 * @param array{id: int, sites: list<int>} $run Run.
	 * @return list<array{id: int, name: string, url: string, bulk_url: string, state: string, count: int, low_nanos: int, high_nanos: int, error: string, job: array{id: int, status: string, total: int, handled: int, failed: int, spent_nanos: int, stalled: bool, error_message: string|null}|null}>
	 */
	private function rows( array $run ): array {
		$rows = array();
		foreach ( $run['sites'] as $site ) {
			if ( ! self::belongs( $site ) ) {
				continue;
			}
			$this->on_site(
				$site,
				function () use ( $run, $site, &$rows ): void {
					$part = SiteRun::read( $run['id'] );
					$job  = null !== $part && $part['job_id'] > 0 && $this->migrator->installed_version() > 0 ? $this->repo->get( $part['job_id'] ) : null;

					$rows[] = array(
						'id'         => $site,
						'name'       => (string) get_option( 'blogname', '' ),
						'url'        => (string) home_url( '/' ),
						'bulk_url'   => (string) admin_url( 'admin.php?page=sortcapy-bulk' ),
						'state'      => null === $part ? SiteRun::UNAVAILABLE : $part['state'],
						'count'      => $part['count'] ?? 0,
						'low_nanos'  => $part['low_nanos'] ?? 0,
						'high_nanos' => $part['high_nanos'] ?? 0,
						'error'      => $part['error'] ?? '',
						'job'        => null === $job ? null : array(
							'id'            => $job->id,
							'status'        => $job->status,
							'total'         => $job->total,
							'handled'       => $job->handled(),
							'failed'        => $job->failed,
							'spent_nanos'   => $job->spent_nanos,
							'stalled'       => $this->scheduler->is_stalled( $job ),
							'error_message' => null === $job->last_error ? null : $this->jobs->error_message( $job->last_error ),
						),
					);
				}
			);
		}//end foreach
		return $rows;
	}

	/**
	 * Whether any job of a started run is still active.
	 *
	 * @param array{id: int, sites: list<int>} $run Run.
	 */
	private function is_active( array $run ): bool {
		foreach ( $this->rows( $run ) as $row ) {
			if ( SiteRun::STARTING === $row['state'] || in_array( $row['job']['status'] ?? null, array( Job::RUNNING, Job::PAUSED ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Wakes the Action Scheduler queue of each site with a non-blocking
	 * request to its wp-cron.php, without cookie nor token: WP-Cron runs
	 * the site's queue in a request of that site.
	 *
	 * @param int[] $sites Site identifiers.
	 * @param bool  $force Whether to ignore the interval.
	 *
	 * @phpstan-param list<int> $sites
	 */
	private function kick( array $sites, bool $force ): void {
		$kicks = get_site_transient( self::KICKS );
		$kicks = is_array( $kicks ) ? $kicks : array();
		$now   = time();
		foreach ( $sites as $site ) {
			$last = isset( $kicks[ $site ] ) && is_int( $kicks[ $site ] ) ? $kicks[ $site ] : 0;
			if ( ! $force && $now - $last < self::KICK_INTERVAL ) {
				continue;
			}
			wp_remote_post(
				get_site_url( $site, 'wp-cron.php' ),
				array(
					'timeout'   => 0.01,
					'blocking'  => false,
					/** This filter is documented in wp-includes/class-wp-http-streams.php */
					'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- A core filter, as spawn_cron() uses it.
				)
			);
			$kicks[ $site ] = $now;
		}
		set_site_transient( self::KICKS, $kicks, HOUR_IN_SECONDS );
	}

	/**
	 * Whether SortCapy is active and installed on the switched site.
	 *
	 * @param bool $network_active Whether SortCapy is active on the whole network.
	 */
	private function ready_here( bool $network_active ): bool {
		$active = $network_active || in_array( plugin_basename( SORTCAPY_FILE ), (array) get_option( 'active_plugins', array() ), true );
		return $active && $this->migrator->installed_version() > 0;
	}

	/**
	 * Runs a callback on a site.
	 *
	 * @param int      $site     Site identifier.
	 * @param callable $callback Work to do on that site.
	 */
	private function on_site( int $site, callable $callback ): void {
		switch_to_blog( $site );
		try {
			$callback();
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Whether a site is a live site of the current network.
	 *
	 * @param int $site Site identifier.
	 */
	private static function belongs( int $site ): bool {
		$found = get_site( $site );
		return null !== $found
			&& get_current_network_id() === (int) $found->network_id
			&& '1' !== (string) $found->deleted
			&& '1' !== (string) $found->archived
			&& '1' !== (string) $found->spam;
	}

	/**
	 * The stored selection, from the request's values.
	 *
	 * @param array<string, mixed> $selection Selection.
	 * @return array{status: string, after: string, before: string, unclassified: bool}
	 */
	private static function selection( array $selection ): array {
		$day = static fn ( mixed $value ): string => is_string( $value ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ? $value : '';
		return array(
			'status'       => is_string( $selection['status'] ?? null ) ? sanitize_key( $selection['status'] ) : '',
			'after'        => $day( $selection['after'] ?? null ),
			'before'       => $day( $selection['before'] ?? null ),
			'unclassified' => false !== ( $selection['unclassified'] ?? true ),
		);
	}

	/**
	 * Error for an unknown run.
	 */
	private static function not_found(): WP_Error {
		return new WP_Error( 'sortcapy_run_not_found', __( 'This network run does not exist.', 'sortcapy' ), array( 'status' => 404 ) );
	}
}
