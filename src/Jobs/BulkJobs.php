<?php
/**
 * Starts, pauses, resumes, cancels and describes bulk jobs (REST and CLI).
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jobs;

use SortCapy\Db\JobRepository;
use SortCapy\Jev\CircuitBreaker;
use SortCapy\Jev\ErrorKind;
use SortCapy\Jev\JevException;
use SortCapy\Multisite\SiteRun;
use SortCapy\Settings\Settings;
use SortCapy\Sources\BulkSelection;
use SortCapy\Sources\Registry;
use SortCapy\Sources\Source;
use WP_Error;

/**
 * The operations on bulk jobs, shared by the REST routes and WP-CLI.
 */
final class BulkJobs {

	/**
	 * Builds the service.
	 *
	 * @param JobRepository  $jobs      Jobs.
	 * @param Registry       $registry  Sources.
	 * @param BulkScheduler  $scheduler Action Scheduler side.
	 * @param BulkRunner     $runner    Runner.
	 * @param Settings       $settings  Provider settings.
	 * @param CircuitBreaker $breaker   Breaker, open after a refused key.
	 */
	public function __construct(
		private JobRepository $jobs,
		private Registry $registry,
		private BulkScheduler $scheduler,
		private BulkRunner $runner,
		private Settings $settings,
		private CircuitBreaker $breaker,
	) {
	}

	/**
	 * Sources that can be classified in bulk on this site.
	 *
	 * @return list<Source>
	 */
	public function sources(): array {
		$sources = array();
		foreach ( $this->registry->all() as $source ) {
			if ( $this->registry->is_available( $source ) && array() !== $source->bulk_statuses() ) {
				$sources[] = $source;
			}
		}
		return $sources;
	}

	/**
	 * A Source that can be classified in bulk, or null.
	 *
	 * @param string $id Source identifier.
	 */
	public function source( string $id ): ?Source {
		foreach ( $this->sources() as $source ) {
			if ( $source->id() === $id ) {
				return $source;
			}
		}
		return null;
	}

	/**
	 * Whether a job is running or paused for a Source (one at a time).
	 *
	 * @param string $source Source identifier.
	 */
	public function has_active( string $source ): bool {
		return null !== $this->jobs->active_for( $source );
	}

	/**
	 * Starts a job.
	 *
	 * @param Source        $source      Source.
	 * @param BulkSelection $selection   Selection.
	 * @param Estimate|null $estimate    Estimate shown before starting, if any.
	 * @param int           $user_id     Who starts it.
	 * @param int           $per_request Objects sent in one request (1 to Pack::MAX_ITEMS).
	 */
	public function start( Source $source, BulkSelection $selection, ?Estimate $estimate, int $user_id, int $per_request = 1 ): Job|WP_Error {
		if ( null !== $this->jobs->active_for( $source->id() ) ) {
			return new WP_Error( 'sortcapy_job_active', __( 'A job is already running or paused for this source. Resume or cancel it first.', 'sortcapy' ), array( 'status' => 409 ) );
		}
		$total = $source->bulk_count( $selection );
		if ( 0 === $total ) {
			return new WP_Error( 'sortcapy_nothing_selected', __( 'Nothing matches this selection.', 'sortcapy' ), array( 'status' => 400 ) );
		}

		$id  = $this->jobs->create( $source->id(), $selection, $total, BulkRunner::BATCH_SIZE, $estimate?->low_nanos, $estimate?->high_nanos, $user_id, $per_request );
		$job = $id > 0 ? $this->jobs->get( $id ) : null;
		if ( null === $job ) {
			return new WP_Error( 'sortcapy_job_not_saved', __( 'The job could not be saved.', 'sortcapy' ), array( 'status' => 500 ) );
		}
		$this->scheduler->follow( $job );
		return $job;
	}

	/**
	 * Pauses a running job: the current object finishes, nothing else starts.
	 *
	 * @param int $id Job identifier.
	 */
	public function pause( int $id ): Job|WP_Error {
		$job = $this->jobs->get( $id );
		if ( null === $job ) {
			return self::not_found();
		}
		if ( ! $this->jobs->set_status( $id, Job::PAUSED, null, array( Job::RUNNING ) ) ) {
			return new WP_Error( 'sortcapy_job_state', __( 'Only a running job can be paused.', 'sortcapy' ), array( 'status' => 409 ) );
		}
		$this->scheduler->unschedule( $id );
		return $this->jobs->get( $id ) ?? $job;
	}

	/**
	 * Resumes a paused or stopped job where it left off.
	 *
	 * @param int $id Job identifier.
	 */
	public function resume( int $id ): Job|WP_Error {
		$job = $this->jobs->get( $id );
		if ( null === $job ) {
			return self::not_found();
		}
		$active = $this->jobs->active_for( $job->source );
		if ( null !== $active && $active->id !== $id ) {
			return new WP_Error( 'sortcapy_job_active', __( 'Another job is running or paused for this source.', 'sortcapy' ), array( 'status' => 409 ) );
		}
		if ( ! $this->jobs->resume( $id ) ) {
			return new WP_Error( 'sortcapy_job_state', __( 'Only a paused or stopped job can be resumed.', 'sortcapy' ), array( 'status' => 409 ) );
		}
		$job = $this->jobs->get( $id ) ?? $job;
		// Resuming is the owner asking for a new try: a pause caused by a
		// refused key must not stop the job again before any request.
		$this->breaker->reset_key_refusal();
		$this->scheduler->follow( $job );
		return $job;
	}

	/**
	 * Cancels a job. Decisions already made stay.
	 *
	 * @param int $id Job identifier.
	 */
	public function cancel( int $id ): Job|WP_Error {
		$job = $this->jobs->get( $id );
		if ( null === $job ) {
			return self::not_found();
		}
		if ( ! $this->jobs->set_status( $id, Job::CANCELLED, null, array( Job::RUNNING, Job::PAUSED, Job::FAILED ) ) ) {
			return new WP_Error( 'sortcapy_job_state', __( 'This job is already finished.', 'sortcapy' ), array( 'status' => 409 ) );
		}
		$this->scheduler->unschedule( $id );
		return $this->jobs->get( $id ) ?? $job;
	}

	/**
	 * Runs a short batch now (the screen calls it while it is open), then
	 * makes sure Action Scheduler carries on.
	 *
	 * @param int   $id     Job identifier.
	 * @param float $budget Seconds.
	 */
	public function tick( int $id, float $budget = BulkRunner::TICK_BUDGET ): Job|WP_Error {
		$job = $this->runner->run( $id, $budget );
		if ( null === $job ) {
			return self::not_found();
		}
		$this->scheduler->follow( $job );
		return $job;
	}

	/**
	 * A job as returned by REST and the CLI.
	 *
	 * @param Job $job Job.
	 * @return array<string, mixed>
	 */
	public function describe( Job $job ): array {
		$source  = $this->registry->get( $job->source );
		$created = strtotime( $job->created_at . ' UTC' );
		$updated = strtotime( $job->updated_at . ' UTC' );
		$eta     = null;
		if ( Job::RUNNING === $job->status && false !== $created && false !== $updated && $updated > $created && $job->handled() > 0 ) {
			$rate = $job->handled() / ( $updated - $created );
			$eta  = (int) ceil( max( 0, $job->total - $job->handled() ) / $rate );
		}

		return array(
			'id'              => $job->id,
			'source'          => $job->source,
			'source_label'    => null === $source ? $job->source : $source->label(),
			'status'          => $job->status,
			'selection'       => $job->selection,
			'total'           => $job->total,
			'processed'       => $job->processed,
			'skipped'         => $job->skipped,
			'failed'          => $job->failed,
			'handled'         => $job->handled(),
			'batch_size'      => $job->batch_size,
			'per_request'     => $job->per_request,
			'next_allowed_at' => $job->next_allowed_at > time() ? gmdate( 'c', $job->next_allowed_at ) : null,
			'estimate'        => null === $job->estimate_low_nanos || null === $job->estimate_high_nanos ? null : array(
				'low_nanos'  => $job->estimate_low_nanos,
				'high_nanos' => $job->estimate_high_nanos,
			),
			'spent_tokens'    => $job->spent_tokens,
			'spent_nanos'     => $job->spent_nanos,
			'last_error'      => $job->last_error,
			'error_message'   => null === $job->last_error ? null : $this->error_message( $job->last_error ),
			'stalled'         => $this->scheduler->is_stalled( $job ),
			'from_network'    => is_multisite() && SiteRun::started( $job->id ),
			'eta_seconds'     => $eta,
			'created_at'      => self::iso( $job->created_at ),
			'updated_at'      => self::iso( $job->updated_at ),
			'finished_at'     => null === $job->finished_at ? null : self::iso( $job->finished_at ),
		);
	}

	/**
	 * A plain sentence for an error code stored on a job.
	 *
	 * @param string $code Error code (an ErrorKind value or a job code).
	 */
	public function error_message( string $code ): string {
		if ( 'source_unavailable' === $code ) {
			return __( 'This source is no longer available (disabled, or a plugin it needs is missing).', 'sortcapy' );
		}
		$kind = ErrorKind::tryFrom( $code );
		if ( null === $kind ) {
			return $code;
		}
		return ( new JevException( $kind, $this->settings->connection_profile()->label ) )->user_message();
	}

	/**
	 * ISO 8601 form of a UTC datetime.
	 *
	 * @param string $datetime `Y-m-d H:i:s` in UTC.
	 */
	private static function iso( string $datetime ): string {
		$time = strtotime( $datetime . ' UTC' );
		return false === $time ? $datetime : gmdate( 'c', $time );
	}

	/**
	 * Error for an unknown job.
	 */
	private static function not_found(): WP_Error {
		return new WP_Error( 'sortcapy_job_not_found', __( 'This job does not exist.', 'sortcapy' ), array( 'status' => 404 ) );
	}
}
