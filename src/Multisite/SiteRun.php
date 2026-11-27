<?php
/**
 * A site's part of a network bulk run.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Multisite;

use SortCapy\Jev\JevException;
use SortCapy\Jobs\BulkJobs;
use SortCapy\Jobs\Estimate;
use SortCapy\Jobs\Estimator;
use SortCapy\Jobs\Job;
use SortCapy\Settings\Settings;
use SortCapy\Sources\BulkSelection;
use WP_Error;

/**
 * Estimates and starts a network bulk run on one site, inside a request of
 * that site: an Action Scheduler action of the site's own queue
 * (NetworkBulk queues it). Only there are the site's plugins, post types and
 * taxonomies loaded, so only there can a Source count, estimate and classify.
 *
 * The site writes its progress in its own option (`sortcapy_network_run`);
 * the job it starts is an ordinary job of the site, in its own tables.
 */
final class SiteRun {

	/**
	 * The site's part of the latest network run.
	 */
	public const OPTION = 'sortcapy_network_run';

	public const ESTIMATE_HOOK = 'sortcapy_network_bulk_estimate';
	public const START_HOOK    = 'sortcapy_network_bulk_start';

	// States of a site in a run.
	public const QUEUED      = 'queued';
	public const ESTIMATED   = 'estimated';
	public const NOTHING     = 'empty';
	public const UNAVAILABLE = 'unavailable';
	public const BUSY        = 'busy';
	public const ERROR       = 'error';
	public const STARTING    = 'starting';
	public const STARTED     = 'started';
	public const CANCELLED   = 'cancelled';

	/**
	 * Builds the site's part.
	 *
	 * @param NetworkRuns $runs      Runs of the network.
	 * @param BulkJobs    $jobs      Bulk jobs of the site.
	 * @param Estimator   $estimator Cost estimate.
	 * @param Settings    $settings  Settings of the site.
	 */
	public function __construct(
		private NetworkRuns $runs,
		private BulkJobs $jobs,
		private Estimator $estimator,
		private Settings $settings,
	) {
	}

	/**
	 * The current site's part of a run, if it belongs to that run.
	 *
	 * @param int|null $run Run identifier; null for the latest, whatever it is.
	 * @return array{run: int, state: string, count: int, low_nanos: int, high_nanos: int, tokens_per_item: float, sample_nanos: int, job_id: int, error: string, updated_at: int}|null
	 */
	public static function read( ?int $run = null ): ?array {
		$stored = get_option( self::OPTION, null );
		if ( ! is_array( $stored ) || ! isset( $stored['run'], $stored['state'] ) || ! is_int( $stored['run'] ) || ! is_string( $stored['state'] ) ) {
			return null;
		}
		if ( null !== $run && $stored['run'] !== $run ) {
			return null;
		}
		$int = static fn ( string $key ): int => isset( $stored[ $key ] ) && is_numeric( $stored[ $key ] ) ? (int) $stored[ $key ] : 0;
		return array(
			'run'             => $stored['run'],
			'state'           => $stored['state'],
			'count'           => $int( 'count' ),
			'low_nanos'       => $int( 'low_nanos' ),
			'high_nanos'      => $int( 'high_nanos' ),
			'tokens_per_item' => isset( $stored['tokens_per_item'] ) && is_numeric( $stored['tokens_per_item'] ) ? (float) $stored['tokens_per_item'] : 0.0,
			'sample_nanos'    => $int( 'sample_nanos' ),
			'job_id'          => $int( 'job_id' ),
			'error'           => isset( $stored['error'] ) && is_string( $stored['error'] ) ? $stored['error'] : '',
			'updated_at'      => $int( 'updated_at' ),
		);
	}

	/**
	 * Writes the current site's part of a run (never autoloaded).
	 *
	 * @param int                  $run    Run identifier.
	 * @param string               $state  State.
	 * @param array<string, mixed> $fields Other fields.
	 */
	public static function write( int $run, string $state, array $fields = array() ): void {
		$previous = self::read( $run ) ?? array();
		$value    = array_merge(
			$previous,
			$fields,
			array(
				'run'        => $run,
				'state'      => $state,
				'updated_at' => time(),
			)
		);
		if ( false === get_option( self::OPTION, false ) ) {
			add_option( self::OPTION, $value, '', false );
			return;
		}
		update_option( self::OPTION, $value, false );
	}

	/**
	 * Whether a job of the current site was started by a network run.
	 *
	 * @param int $job_id Job identifier.
	 */
	public static function started( int $job_id ): bool {
		$part = self::read();
		return null !== $part && $job_id > 0 && $part['job_id'] === $job_id;
	}

	/**
	 * Action Scheduler callback: counts and estimates the selection here.
	 *
	 * @param mixed $run_id Run identifier.
	 */
	public function estimate( mixed $run_id ): void {
		$run  = $this->run( $run_id );
		$part = null === $run ? null : self::read( $run['id'] );
		if ( null === $run || null === $part || self::QUEUED !== $part['state'] ) {
			return;
		}

		$source = $this->jobs->source( $run['source'] );
		if ( null === $source ) {
			self::write( $run['id'], self::UNAVAILABLE );
			return;
		}
		if ( $this->settings->demo() ) {
			self::write( $run['id'], self::ERROR, array( 'error' => __( 'This site is in demo mode.', 'sortcapy' ) ) );
			return;
		}
		if ( $this->jobs->has_active( $source->id() ) ) {
			self::write( $run['id'], self::BUSY );
			return;
		}

		try {
			$estimate = $this->estimator->estimate( $source, BulkSelection::from_array( $run['selection'], $source->bulk_statuses() ), $run['per_request'] );
		} catch ( JevException $error ) {
			self::write( $run['id'], self::ERROR, array( 'error' => $error->user_message() ) );
			return;
		}

		self::write(
			$run['id'],
			0 === $estimate->count ? self::NOTHING : self::ESTIMATED,
			array(
				'count'           => $estimate->count,
				'low_nanos'       => $estimate->low_nanos,
				'high_nanos'      => $estimate->high_nanos,
				'tokens_per_item' => $estimate->tokens_per_item,
				'sample_nanos'    => $estimate->sample_nanos,
			)
		);
	}

	/**
	 * Action Scheduler callback: starts the site's job for the run.
	 *
	 * @param mixed $run_id Run identifier.
	 */
	public function start( mixed $run_id ): void {
		$run  = $this->run( $run_id );
		$part = null === $run ? null : self::read( $run['id'] );
		if ( null === $run || null === $part || self::STARTING !== $part['state'] ) {
			return;
		}

		$source = $this->jobs->source( $run['source'] );
		if ( null === $source ) {
			self::write( $run['id'], self::UNAVAILABLE );
			return;
		}
		if ( $this->settings->demo() ) {
			self::write( $run['id'], self::ERROR, array( 'error' => __( 'This site is in demo mode.', 'sortcapy' ) ) );
			return;
		}

		$estimate = new Estimate( $part['count'], 1, $part['tokens_per_item'], $part['low_nanos'], $part['high_nanos'], 0.0, $this->settings->price() );
		$job      = $this->jobs->start( $source, BulkSelection::from_array( $run['selection'], $source->bulk_statuses() ), $estimate, $run['user_id'], $run['per_request'] );
		if ( $job instanceof WP_Error ) {
			self::write( $run['id'], 'sortcapy_job_active' === $job->get_error_code() ? self::BUSY : self::ERROR, array( 'error' => $job->get_error_message() ) );
			return;
		}
		self::write( $run['id'], self::STARTED, array( 'job_id' => $job->id ) );

		// The run may have been paused while this site was starting.
		$latest = $this->runs->get( $run['id'] );
		if ( null !== $latest && $latest['paused'] && Job::RUNNING === $job->status ) {
			$this->jobs->pause( $job->id );
		}
	}

	/**
	 * The run of an action's argument, unless it was cancelled.
	 *
	 * @param mixed $run_id Run identifier.
	 * @return array{id: int, source: string, selection: array<string, mixed>, per_request: int, sites: list<int>, user_id: int, state: string}|null
	 */
	private function run( mixed $run_id ): ?array {
		$run = is_numeric( $run_id ) ? $this->runs->get( (int) $run_id ) : null;
		if ( null === $run || NetworkRuns::CANCELLED === $run['state'] || ! in_array( get_current_blog_id(), $run['sites'], true ) ) {
			return null;
		}
		return $run;
	}
}
