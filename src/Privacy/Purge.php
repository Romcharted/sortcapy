<?php
/**
 * Daily retention purge.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Privacy;

use SortCapy\Db\ItemRepository;
use SortCapy\Db\PrivacyRepository;
use SortCapy\Db\ShadowRepository;
use SortCapy\Jev\Clock;
use SortCapy\Pipeline\Scheduler;
use SortCapy\Pipeline\ShadowBudget;
use SortCapy\Plugin;
use SortCapy\Settings\Settings;
use SortCapy\Stats\DailyRollup;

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
	 * Catch-ups of the daily statistics the purge may run before deleting
	 * decisions.
	 */
	public const CATCH_UP_ROUNDS = 12;

	/**
	 * Builds the purge.
	 *
	 * @param PrivacyRepository $repo     Tables.
	 * @param Settings          $settings Settings (retention).
	 * @param Clock             $clock    Clock.
	 * @param DailyRollup       $rollup   Daily statistics (filled before decisions go).
	 * @param ShadowRepository  $shadow   Answers of the shadow model (lot 20.2).
	 * @param ShadowBudget      $budget   Its monthly spending counters.
	 * @param ItemRepository    $items    Items of the custom Sources (lot 18 bis).
	 */
	public function __construct( private PrivacyRepository $repo, private Settings $settings, private Clock $clock, private DailyRollup $rollup, private ShadowRepository $shadow, private ShadowBudget $budget, private ItemRepository $items = new ItemRepository() ) {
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
	 * @return array{answers: int, decisions: int, jobs: int, feedback: int, shadow: int, more: bool}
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
	 * @return array{answers: int, decisions: int, jobs: int, feedback: int, items: int, shadow: int, more: bool}
	 */
	public function purge_once( int $limit ): array {
		$retention = $this->settings->retention();
		$now       = (int) $this->clock->now();
		// Texts of custom Source items go with the raw answers, the items
		// themselves with the decisions.
		$texts  = $this->items->purge_texts( Retention::cutoff( $retention->raw_days, $now ), $limit );
		$counts = array(
			'answers'   => $this->repo->purge_answers( Retention::cutoff( $retention->raw_days, $now ), $limit ),
			'decisions' => $this->repo->purge_decisions( $this->decisions_cutoff(), $limit ),
			'jobs'      => $this->repo->purge_jobs( Retention::cutoff( $retention->decision_days, $now ), $limit ),
			'feedback'  => $retention->feedback_days > 0 ? $this->repo->purge_feedback( Retention::cutoff( $retention->feedback_days, $now ), $limit ) : 0,
			'items'     => $texts + $this->items->purge_items( Retention::cutoff( $retention->decision_days, $now ), $limit ),
		);
		// The shadow model's answers: their raw answers with the decisions'
		// raw answers, the rows with the decisions (lot 20.2).
		$shadow_answers   = $this->shadow->purge_answers( Retention::cutoff( $retention->raw_days, $now ), $limit );
		$counts['shadow'] = $this->shadow->purge( Retention::cutoff( $retention->decision_days, $now ), $limit );
		$this->budget->forget_old_months();
		$counts['more'] = max( $counts['answers'], $counts['decisions'], $counts['jobs'], $counts['feedback'], $texts, $counts['items'] - $texts, $shadow_answers, $counts['shadow'] ) >= $limit;
		return $counts;
	}

	/**
	 * What a purge would remove now, without removing anything
	 * (`wp sortcapy purge --dry-run`).
	 *
	 * @return array{answers: int, decisions: int, jobs: int, feedback: int, shadow: int}
	 */
	public function dry_run(): array {
		$retention = $this->settings->retention();
		$now       = (int) $this->clock->now();
		return array(
			'answers'   => $this->repo->count_answers( Retention::cutoff( $retention->raw_days, $now ) ),
			'decisions' => $this->repo->count_decisions( Retention::cutoff( $retention->decision_days, $now ) ),
			'jobs'      => $this->repo->count_jobs( Retention::cutoff( $retention->decision_days, $now ) ),
			'feedback'  => $retention->feedback_days > 0 ? $this->repo->count_feedback( Retention::cutoff( $retention->feedback_days, $now ) ) : 0,
			'shadow'    => $this->shadow->count_before( Retention::cutoff( $retention->decision_days, $now ) ),
		);
	}

	/**
	 * Decisions older than this are deleted: the retention cutoff, but never
	 * past the last day stored in the daily statistics, so that a decision is
	 * always counted before it disappears. The daily statistics catch up
	 * here first, so a late background run never holds the retention back.
	 */
	public function decisions_cutoff(): string {
		$cutoff  = Retention::cutoff( $this->settings->retention()->decision_days, (int) $this->clock->now() );
		$covered = $this->rollup->covered_until();
		// A few catch-ups at most per call (each stores up to 30 days in one
		// query); the next run continues if the history is longer.
		for ( $round = 0; $round < self::CATCH_UP_ROUNDS && ( null === $covered || $covered < $cutoff ); $round++ ) {
			$stored   = $this->rollup->catch_up( DailyRollup::DAYS_PER_RUN );
			$previous = $covered;
			$covered  = $this->rollup->covered_until();
			if ( 0 === $stored && $covered === $previous ) {
				break;
			}
		}
		return null === $covered ? $cutoff : min( $cutoff, $covered );
	}
}
