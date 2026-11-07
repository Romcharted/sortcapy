<?php
/**
 * `wp sortcapy bulk` commands.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Cli;

use SortCapy\Db\JobRepository;
use SortCapy\Jev\JevException;
use SortCapy\Jobs\BulkJobs;
use SortCapy\Jobs\BulkRunner;
use SortCapy\Jobs\BulkScheduler;
use SortCapy\Jobs\Estimate;
use SortCapy\Jobs\Estimator;
use SortCapy\Jobs\Job;
use SortCapy\Jobs\Pack;
use SortCapy\Sources\BulkSelection;
use WP_CLI;
use WP_Error;

/**
 * Classifies existing content in bulk: estimate the cost, start a job, follow
 * it, pause, resume or cancel it.
 *
 * Jobs run in the background through Action Scheduler. To process the queue
 * now, without the web request time limit:
 *
 *     wp action-scheduler run --group=sortcapy-bulk
 */
final class BulkCommand {

	/**
	 * Objects per request when --per-request is not given.
	 */
	private const PER_REQUEST = 5;

	private const FIELDS = array( 'id', 'source', 'status', 'total', 'processed', 'skipped', 'failed', 'spent', 'estimate', 'last_error', 'created_at' );

	/**
	 * Builds the command.
	 *
	 * @param BulkJobs      $jobs      Job operations.
	 * @param JobRepository $repo      Jobs table.
	 * @param Estimator     $estimator Cost estimate.
	 * @param BulkScheduler $scheduler Action Scheduler side.
	 */
	public function __construct(
		private BulkJobs $jobs,
		private JobRepository $repo,
		private Estimator $estimator,
		private BulkScheduler $scheduler,
	) {
	}

	/**
	 * Estimates the cost, then starts a bulk job.
	 *
	 * The estimate sends a sample of the selection (at most 25 objects) to
	 * the provider; its answers are not stored.
	 *
	 * ## OPTIONS
	 *
	 * <source>
	 * : Source identifier (comments, reviews, posts, registrations).
	 *
	 * [--status=<status>]
	 * : Which objects, as the Source names them (for example publish or all for posts, pending, approved or all for comments). Default: the Source's first one.
	 *
	 * [--after=<date>]
	 * : Only objects from this day on (YYYY-MM-DD).
	 *
	 * [--before=<date>]
	 * : Only objects up to this day (YYYY-MM-DD).
	 *
	 * [--include-classified]
	 * : Also classify objects SortCapy already classified.
	 *
	 * [--per-request=<number>]
	 * : Objects sent in one request (1 to 10): fewer tokens, the same
	 * questions. 1 sends each object on its own.
	 * ---
	 * default: 5
	 * ---
	 *
	 * [--estimate-only]
	 * : Show the estimate and stop.
	 *
	 * [--yes]
	 * : Start without asking for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sortcapy bulk start posts --estimate-only
	 *     wp sortcapy bulk start comments --status=pending --after=2026-01-01 --yes
	 *
	 * @param string[]             $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Options.
	 */
	public function start( array $args, array $assoc_args ): void {
		$id     = (string) ( $args[0] ?? '' );
		$source = $this->jobs->source( $id );
		if ( null === $source ) {
			$ids = array_map( static fn ( $candidate ): string => $candidate->id(), $this->jobs->sources() );
			WP_CLI::error( sprintf( 'Unknown or unavailable source "%s". Use one of: %s.', $id, implode( ', ', $ids ) ) );
		}

		$statuses = $source->bulk_statuses();
		if ( isset( $assoc_args['status'] ) && ! isset( $statuses[ (string) $assoc_args['status'] ] ) ) {
			WP_CLI::error( sprintf( 'Unknown status "%s" for %s. Use one of: %s.', (string) $assoc_args['status'], $source->id(), implode( ', ', array_keys( $statuses ) ) ) );
		}
		$selection = BulkSelection::from_array(
			array(
				'status'       => $assoc_args['status'] ?? '',
				'after'        => $assoc_args['after'] ?? '',
				'before'       => $assoc_args['before'] ?? '',
				'unclassified' => ! isset( $assoc_args['include-classified'] ),
			),
			$statuses
		);

		$per_request = (int) ( $assoc_args['per-request'] ?? self::PER_REQUEST );
		if ( $per_request < 1 || $per_request > Pack::MAX_ITEMS ) {
			WP_CLI::error( sprintf( '--per-request must be between 1 and %d.', Pack::MAX_ITEMS ) );
		}

		try {
			$estimate = $this->estimator->estimate( $source, $selection, $per_request );
		} catch ( JevException $error ) {
			WP_CLI::error( $error->user_message() );
		}
		$this->print_estimate( $estimate );
		if ( 0 === $estimate->count || isset( $assoc_args['estimate-only'] ) ) {
			return;
		}

		if ( ! isset( $assoc_args['yes'] ) ) {
			WP_CLI::log( 'Run the same command with --yes to start the job.' );
			return;
		}
		$job = $this->jobs->start( $source, $selection, 0 === $estimate->sample_size ? null : $estimate, get_current_user_id(), $per_request );
		$job = $this->or_error( $job );
		WP_CLI::success( sprintf( 'Job %d started: it runs in the background. Follow it with "wp sortcapy bulk status %d", or process it now with "wp sortcapy bulk run %d".', $job->id, $job->id, $job->id ) );
	}

	/**
	 * Shows one job, or the latest ones.
	 *
	 * ## OPTIONS
	 *
	 * [<id>]
	 * : Job identifier. Default: the 20 latest jobs.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * @param string[]             $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Options.
	 */
	public function status( array $args, array $assoc_args ): void {
		if ( isset( $args[0] ) ) {
			$job = $this->repo->get( (int) $args[0] );
			if ( null === $job ) {
				WP_CLI::error( 'This job does not exist.' );
			}
			$jobs = array( $job );
		} else {
			$jobs = $this->repo->latest();
		}
		$rows = array_map( fn ( Job $job ): array => $this->row( $job ), $jobs );
		\WP_CLI\Utils\format_items( (string) ( $assoc_args['format'] ?? 'table' ), $rows, self::FIELDS );

		foreach ( $jobs as $job ) {
			if ( $this->scheduler->is_stalled( $job ) ) {
				WP_CLI::warning( sprintf( 'Job %d made no progress for two minutes: the background queue may not be running. Run "wp action-scheduler run --group=%s".', $job->id, BulkScheduler::GROUP ) );
			}
		}
	}

	/**
	 * Pauses a running job.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Job identifier.
	 *
	 * @param string[] $args Positional arguments.
	 */
	public function pause( array $args ): void {
		$job = $this->or_error( $this->jobs->pause( (int) ( $args[0] ?? 0 ) ) );
		WP_CLI::success( sprintf( 'Job %d paused.', $job->id ) );
	}

	/**
	 * Resumes a paused or stopped job where it left off.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Job identifier.
	 *
	 * @param string[] $args Positional arguments.
	 */
	public function resume( array $args ): void {
		$job = $this->or_error( $this->jobs->resume( (int) ( $args[0] ?? 0 ) ) );
		WP_CLI::success( sprintf( 'Job %d resumed.', $job->id ) );
	}

	/**
	 * Cancels a job. Decisions already made stay.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Job identifier.
	 *
	 * @param string[] $args Positional arguments.
	 */
	public function cancel( array $args ): void {
		$job = $this->or_error( $this->jobs->cancel( (int) ( $args[0] ?? 0 ) ) );
		WP_CLI::success( sprintf( 'Job %d cancelled.', $job->id ) );
	}

	/**
	 * Processes a running job now, batch after batch, until it finishes,
	 * waits for a rate limit, or stops.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Job identifier.
	 *
	 * @param string[] $args Positional arguments.
	 */
	public function run( array $args ): void {
		$id = (int) ( $args[0] ?? 0 );
		do {
			$before = $this->repo->get( $id );
			$job    = $this->or_error( $this->jobs->tick( $id, BulkRunner::SCHEDULER_BUDGET ) );
			WP_CLI::log( sprintf( '%d / %d handled (%d classified, %d skipped, %d failed).', $job->handled(), $job->total, $job->processed, $job->skipped, $job->failed ) );
		} while ( Job::RUNNING === $job->status && $job->next_allowed_at <= time() && null !== $before && $job->handled() > $before->handled() );

		if ( Job::DONE === $job->status ) {
			WP_CLI::success( sprintf( 'Job %d is done.', $job->id ) );
			return;
		}
		if ( null !== $job->last_error ) {
			WP_CLI::warning( sprintf( 'Job %d is %s: %s', $job->id, $job->status, $this->jobs->error_message( $job->last_error ) ) );
			return;
		}
		WP_CLI::log( sprintf( 'Job %d is %s.', $job->id, $job->status ) );
	}

	/**
	 * Prints an estimate.
	 *
	 * @param Estimate $estimate Estimate.
	 */
	private function print_estimate( Estimate $estimate ): void {
		WP_CLI::log( sprintf( '%d object(s) selected.', $estimate->count ) );
		if ( 0 === $estimate->count ) {
			return;
		}
		if ( 0 === $estimate->sample_size ) {
			WP_CLI::warning( 'The sample could not be measured, so there is no estimate.' );
			return;
		}
		WP_CLI::log(
			sprintf(
				'Estimate: %1$s to %2$s (sample of %3$d, about %4$d tokens each, at $%5$s per million tokens; the sample cost %6$s).',
				self::dollars( $estimate->low_nanos ),
				self::dollars( $estimate->high_nanos ),
				$estimate->sample_size,
				(int) round( $estimate->tokens_per_item ),
				rtrim( rtrim( number_format( $estimate->price, 6, '.', '' ), '0' ), '.' ),
				self::dollars( $estimate->sample_nanos )
			)
		);
	}

	/**
	 * A table row.
	 *
	 * @param Job $job Job.
	 * @return array<string, int|string>
	 */
	private function row( Job $job ): array {
		return array(
			'id'         => $job->id,
			'source'     => $job->source,
			'status'     => $job->status,
			'total'      => $job->total,
			'processed'  => $job->processed,
			'skipped'    => $job->skipped,
			'failed'     => $job->failed,
			'spent'      => self::dollars( $job->spent_nanos ),
			'estimate'   => null === $job->estimate_low_nanos || null === $job->estimate_high_nanos ? '' : self::dollars( $job->estimate_low_nanos ) . ' - ' . self::dollars( $job->estimate_high_nanos ),
			'last_error' => (string) $job->last_error,
			'created_at' => $job->created_at,
		);
	}

	/**
	 * Nanodollars as dollars.
	 *
	 * @param int $nanos Amount.
	 */
	private static function dollars( int $nanos ): string {
		return '$' . number_format( $nanos / 1e9, 4, '.', '' );
	}

	/**
	 * The job, or stops with the error.
	 *
	 * @param Job|WP_Error $result Result.
	 */
	private function or_error( Job|WP_Error $result ): Job {
		if ( $result instanceof WP_Error ) {
			WP_CLI::error( $result->get_error_message() );
		}
		return $result;
	}
}
