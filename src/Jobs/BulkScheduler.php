<?php
/**
 * Action Scheduler side of bulk jobs: one action per batch, and a watchdog.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jobs;

use SortCapy\Db\JobRepository;
use SortCapy\Jev\Clock;
use SortCapy\Pipeline\Scheduler;

/**
 * The WooCommerce BatchProcessingController pattern: an action
 * `sortcapy_bulk_batch` with the job identifier as its only argument runs
 * one batch, then schedules the next one while the job is running (at
 * next_allowed_at after a rate limit). Pause and cancel are statuses read
 * between two objects; they also remove the pending action. A recurring
 * watchdog re-queues a running job left without an action (a batch killed
 * by a fatal error or a timeout, or the plugin deactivated and reactivated).
 *
 * The browser speeds things up while the screen is open (the tick route);
 * Action Scheduler keeps the job going once the tab is closed.
 */
final class BulkScheduler {

	public const HOOK = 'sortcapy_bulk_batch';

	public const WATCHDOG_HOOK = 'sortcapy_bulk_watchdog';

	public const GROUP = 'sortcapy-bulk';

	public const WATCHDOG_INTERVAL = 600;

	/**
	 * A running job with no progress for this long is shown as stalled.
	 */
	public const STALL_AFTER = 120;

	/**
	 * Priority of bulk actions: after real-time rechecks (5) and core's (10).
	 */
	private const PRIORITY = 20;

	/**
	 * Builds the scheduler.
	 *
	 * @param JobRepository $jobs   Jobs.
	 * @param BulkRunner    $runner Runner.
	 * @param Clock         $clock  Clock.
	 */
	public function __construct(
		private JobRepository $jobs,
		private BulkRunner $runner,
		private Clock $clock,
	) {
	}

	/**
	 * Action Scheduler callback: runs one batch and schedules the next.
	 *
	 * @param mixed $job_id Job identifier.
	 */
	public function run_batch( mixed $job_id ): void {
		$id = is_numeric( $job_id ) ? (int) $job_id : 0;
		if ( $id <= 0 ) {
			return;
		}
		$job = $this->runner->run( $id, BulkRunner::SCHEDULER_BUDGET );
		if ( null !== $job ) {
			$this->follow( $job );
		}
	}

	/**
	 * Schedules the next batch of a running job, if none is pending.
	 *
	 * @param Job $job Job.
	 */
	public function follow( Job $job ): void {
		if ( Job::RUNNING !== $job->status || ! Scheduler::action_scheduler_ready() ) {
			return;
		}
		$at = $job->next_allowed_at > (int) $this->clock->now() ? $job->next_allowed_at : 0;
		if ( $this->pending( $job->id ) ) {
			if ( 0 === $at ) {
				return;
			}
			// A rate limit moved the next batch later.
			$this->unschedule( $job->id );
		}
		$args = array( $job->id );
		if ( $at > 0 ) {
			as_schedule_single_action( $at, self::HOOK, $args, self::GROUP, false, self::PRIORITY );
			return;
		}
		as_enqueue_async_action( self::HOOK, $args, self::GROUP, false, self::PRIORITY );
	}

	/**
	 * Removes the pending batches of a job (pause, cancel).
	 *
	 * @param int $job_id Job identifier.
	 */
	public function unschedule( int $job_id ): void {
		if ( Scheduler::action_scheduler_ready() ) {
			as_unschedule_all_actions( self::HOOK, array( $job_id ), self::GROUP );
		}
	}

	/**
	 * Watchdog: re-queues every running job without a pending or running
	 * batch.
	 */
	public function watchdog(): void {
		if ( ! Scheduler::action_scheduler_ready() ) {
			return;
		}
		foreach ( $this->jobs->ids_with_status( Job::RUNNING ) as $id ) {
			if ( ! as_has_scheduled_action( self::HOOK, array( $id ), self::GROUP ) ) {
				$job = $this->jobs->get( $id );
				if ( null !== $job ) {
					$this->follow( $job );
				}
			}
		}
	}

	/**
	 * Schedules the recurring watchdog once.
	 */
	public function ensure_watchdog(): void {
		if ( Scheduler::action_scheduler_ready() && ! as_has_scheduled_action( self::WATCHDOG_HOOK, array(), self::GROUP ) ) {
			as_schedule_recurring_action( time() + self::WATCHDOG_INTERVAL, self::WATCHDOG_INTERVAL, self::WATCHDOG_HOOK, array(), self::GROUP, true, self::PRIORITY );
		}
	}

	/**
	 * Removes every bulk action (deactivation). Jobs keep their status: the
	 * watchdog resumes running ones after reactivation.
	 */
	public function clear(): void {
		if ( Scheduler::action_scheduler_ready() ) {
			as_unschedule_all_actions( '', array(), self::GROUP );
		}
	}

	/**
	 * Whether a running job made no progress for STALL_AFTER seconds while it
	 * was not waiting for a rate limit: the queue is probably not running
	 * (WP-Cron disabled, no admin traffic).
	 *
	 * @param Job $job Job.
	 */
	public function is_stalled( Job $job ): bool {
		if ( Job::RUNNING !== $job->status ) {
			return false;
		}
		$now     = (int) $this->clock->now();
		$updated = strtotime( $job->updated_at . ' UTC' );
		if ( false === $updated ) {
			return false;
		}
		$since = max( $updated, $job->next_allowed_at );
		return $now - $since > self::STALL_AFTER;
	}

	/**
	 * Whether a batch of the job is pending (not running).
	 *
	 * @param int $job_id Job identifier.
	 */
	private function pending( int $job_id ): bool {
		$ids = as_get_scheduled_actions(
			array(
				'hook'     => self::HOOK,
				'args'     => array( $job_id ),
				'group'    => self::GROUP,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 1,
			),
			'ids'
		);
		return array() !== $ids;
	}
}
