<?php
/**
 * Daily retention purge.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Privacy;

use SortCapy\Db\PrivacyRepository;
use SortCapy\Jev\Clock;
use SortCapy\Pipeline\Scheduler;
use SortCapy\Plugin;
use SortCapy\Settings\Settings;

/**
 * Applies the retention periods once a day through a recurring Action
 * Scheduler action (WP-Cron when Action Scheduler is not ready). Each run
 * works in bounded batches and queues one more run when a batch was full,
 * so a large backlog never holds a request for long.
 */
final class Purge {

	public const HOOK = 'sortcapy_purge';

	/**
	 * Follow-up run after a full batch.
	 */
	public const CONTINUE_HOOK = 'sortcapy_purge_continue';

	/**
	 * Rows changed per table per run.
	 */
	public const BATCH = 1000;

	/**
	 * Builds the purge.
	 *
	 * @param PrivacyRepository $repo     Tables.
	 * @param Settings          $settings Settings (retention).
	 * @param Clock             $clock    Clock.
	 */
	public function __construct( private PrivacyRepository $repo, private Settings $settings, private Clock $clock ) {
	}

	/**
	 * Schedules the daily run if it is missing (on action_scheduler_init, or
	 * on init through WP-Cron without Action Scheduler).
	 */
	public function ensure_scheduled(): void {
		if ( Scheduler::action_scheduler_ready() ) {
			if ( ! as_has_scheduled_action( self::HOOK, array(), Plugin::ACTION_GROUP ) ) {
				as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::HOOK, array(), Plugin::ACTION_GROUP, true );
			}
			return;
		}
		if ( false === wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK );
		}
	}

	/**
	 * Removes the scheduled runs (deactivation).
	 */
	public static function unschedule(): void {
		wp_unschedule_hook( self::HOOK );
		wp_unschedule_hook( self::CONTINUE_HOOK );
	}

	/**
	 * One run: purges each table and queues a follow-up if any batch was full.
	 *
	 * @return array{answers: int, decisions: int, jobs: int, feedback: int, more: bool}
	 */
	public function run(): array {
		$counts = $this->purge_once( self::BATCH );
		if ( $counts['more'] ) {
			if ( Scheduler::action_scheduler_ready() ) {
				as_enqueue_async_action( self::CONTINUE_HOOK, array(), Plugin::ACTION_GROUP, true );
			} else {
				wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::CONTINUE_HOOK );
			}
		}
		return $counts;
	}

	/**
	 * Purges every table once, with batches of $limit rows.
	 *
	 * @param int $limit Rows per table.
	 * @return array{answers: int, decisions: int, jobs: int, feedback: int, more: bool}
	 */
	public function purge_once( int $limit ): array {
		$retention      = $this->settings->retention();
		$now            = (int) $this->clock->now();
		$counts         = array(
			'answers'   => $this->repo->purge_answers( Retention::cutoff( $retention->raw_days, $now ), $limit ),
			'decisions' => $this->repo->purge_decisions( Retention::cutoff( $retention->decision_days, $now ), $limit ),
			'jobs'      => $this->repo->purge_jobs( Retention::cutoff( $retention->decision_days, $now ), $limit ),
			'feedback'  => $retention->feedback_days > 0 ? $this->repo->purge_feedback( Retention::cutoff( $retention->feedback_days, $now ), $limit ) : 0,
		);
		$counts['more'] = max( $counts['answers'], $counts['decisions'], $counts['jobs'], $counts['feedback'] ) >= $limit;
		return $counts;
	}
}
