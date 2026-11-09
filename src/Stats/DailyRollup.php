<?php
/**
 * Fills the daily statistics table.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Stats;

use SortCapy\Db\DailyStatsRepository;
use SortCapy\Jev\Clock;
use SortCapy\Pipeline\Scheduler;
use SortCapy\Plugin;
use SortCapy\Privacy\Retention;
use SortCapy\Settings\Settings;

/**
 * Aggregates the decisions of each finished local day into
 * `sortcapy_stats_daily`, in the background.
 *
 * - The option `sortcapy_stats_rolled_until` is the last local day stored.
 *   Days after it are read from the raw decisions, so the Dashboard is right
 *   while the table is being filled (after the migration, or when the daily
 *   run is late).
 * - Each run catches up at most DAYS_PER_RUN days, oldest first, and queues
 *   one more run while days are missing: a large history never holds a
 *   request.
 * - Each run also recomputes the last REFRESH_DAYS stored days (statuses
 *   change after a review), but only days whose decisions are all still in
 *   the table: a day the purge has started on is never recomputed, or its
 *   figures would shrink.
 * - The purge never deletes a decision of a day that is not stored yet
 *   (covered_until()).
 */
final class DailyRollup {

	public const HOOK = 'sortcapy_stats_rollup';

	/**
	 * Follow-up run while days are missing.
	 */
	public const CONTINUE_HOOK = 'sortcapy_stats_rollup_continue';

	public const OPTION = 'sortcapy_stats_rolled_until';

	/**
	 * Days stored per run at most.
	 */
	public const DAYS_PER_RUN = 30;

	/**
	 * Stored days recomputed by each run.
	 */
	public const REFRESH_DAYS = 7;

	/**
	 * Builds the service.
	 *
	 * @param DailyStatsRepository $repo     Table.
	 * @param Settings             $settings Settings (retention).
	 * @param Clock                $clock    Clock.
	 * @param DayBounds            $days     Local days.
	 */
	public function __construct(
		private DailyStatsRepository $repo,
		private Settings $settings,
		private Clock $clock,
		private DayBounds $days,
	) {
	}

	/**
	 * The local days helper.
	 */
	public function days(): DayBounds {
		return $this->days;
	}

	/**
	 * Last local day stored, or null before the first run.
	 */
	public function rolled_until(): ?string {
		$value = get_option( self::OPTION, '' );
		return is_string( $value ) && DayBounds::is_date( $value ) ? $value : null;
	}

	/**
	 * Today, in the site's time zone.
	 */
	public function today(): string {
		return $this->days->date_of( (int) $this->clock->now() );
	}

	/**
	 * Whether finished days are still missing from the table.
	 */
	public function is_behind(): bool {
		$until = $this->rolled_until();
		return null === $until || $until < DayBounds::shift( $this->today(), -1 );
	}

	/**
	 * Schedules the daily run if it is missing, and a catch-up run when days
	 * are missing (on action_scheduler_init, or init through WP-Cron).
	 */
	public function ensure_scheduled(): void {
		if ( Scheduler::action_scheduler_ready() ) {
			if ( ! as_has_scheduled_action( self::HOOK, array(), Plugin::ACTION_GROUP ) ) {
				as_schedule_recurring_action( time() + 10 * MINUTE_IN_SECONDS, DAY_IN_SECONDS, self::HOOK, array(), Plugin::ACTION_GROUP, true );
			}
			if ( $this->is_behind() && ! as_has_scheduled_action( self::CONTINUE_HOOK, array(), Plugin::ACTION_GROUP ) ) {
				as_enqueue_async_action( self::CONTINUE_HOOK, array(), Plugin::ACTION_GROUP, true );
			}
			return;
		}
		if ( false === wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 10 * MINUTE_IN_SECONDS, 'daily', self::HOOK );
		}
		if ( $this->is_behind() && false === wp_next_scheduled( self::CONTINUE_HOOK ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::CONTINUE_HOOK );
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
	 * One background run: refresh the recent days, catch up, queue one more
	 * run if days are still missing.
	 *
	 * @return array{refreshed: int, stored: int, more: bool}
	 */
	public function run(): array {
		$refreshed = $this->refresh_recent();
		$stored    = $this->catch_up( self::DAYS_PER_RUN );
		$more      = $this->is_behind();
		if ( $more && $stored > 0 ) {
			if ( Scheduler::action_scheduler_ready() ) {
				as_enqueue_async_action( self::CONTINUE_HOOK, array(), Plugin::ACTION_GROUP, true );
			} else {
				wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::CONTINUE_HOOK );
			}
		}
		return array(
			'refreshed' => $refreshed,
			'stored'    => $stored,
			'more'      => $more,
		);
	}

	/**
	 * Stores the next missing finished days, oldest first.
	 *
	 * @param int $max Most days stored.
	 * @return int Days stored.
	 */
	public function catch_up( int $max ): int {
		$yesterday = DayBounds::shift( $this->today(), -1 );
		$until     = $this->rolled_until();
		$from      = null === $until ? null : DayBounds::shift( $until, 1 );
		if ( null !== $from && $from > $yesterday ) {
			return 0;
		}

		// Jump over days without any decision (old decisions still waiting
		// for a review can be far apart): they have nothing to store.
		$next = null === $from ? $this->repo->oldest_decision() : $this->repo->next_decision( $this->days->start( $from ) );
		if ( null === $next || $this->days->date_of_utc( $next ) > $yesterday ) {
			update_option( self::OPTION, $yesterday, false );
			return 0;
		}
		$from = max( (string) $from, $this->days->date_of_utc( $next ) );

		$to    = min( $yesterday, DayBounds::shift( $from, max( 1, $max ) - 1 ) );
		$dates = DayBounds::range( $from, $to );
		if ( ! $this->store( $dates ) ) {
			return 0;
		}
		update_option( self::OPTION, $to, false );
		return count( $dates );
	}

	/**
	 * Recomputes the last stored days whose decisions are all still there.
	 *
	 * @return int Days recomputed.
	 */
	public function refresh_recent(): int {
		$until = $this->rolled_until();
		if ( null === $until ) {
			return 0;
		}
		$dates = array_values(
			array_filter(
				DayBounds::range( DayBounds::shift( $until, 1 - self::REFRESH_DAYS ), $until ),
				fn ( string $date ): bool => $this->is_complete( $date )
			)
		);
		return array() !== $dates && $this->store( $dates ) ? count( $dates ) : 0;
	}

	/**
	 * Recomputes stored days on request (`wp sortcapy stats rebuild`). Days
	 * the purge has started on are skipped and returned apart.
	 *
	 * @param string $from First local date.
	 * @param string $to   Last local date (at most yesterday).
	 * @return array{rebuilt: list<string>, skipped: list<string>}
	 */
	public function rebuild( string $from, string $to ): array {
		$to       = min( $to, DayBounds::shift( $this->today(), -1 ) );
		$complete = array();
		$skipped  = array();
		foreach ( DayBounds::range( $from, $to ) as $date ) {
			if ( $this->is_complete( $date ) ) {
				$complete[] = $date;
			} else {
				$skipped[] = $date;
			}
		}
		foreach ( array_chunk( $complete, self::DAYS_PER_RUN ) as $chunk ) {
			$this->store( $chunk );
		}
		$until = $this->rolled_until();
		if ( array() !== $complete && ( null === $until || $until < $to ) && ( null === $until || $from <= DayBounds::shift( $until, 1 ) ) ) {
			update_option( self::OPTION, $to, false );
		}
		return array(
			'rebuilt' => $complete,
			'skipped' => $skipped,
		);
	}

	/**
	 * The first moment (UTC) whose day is not stored yet: the purge must not
	 * delete decisions from that moment on. Null when nothing is stored.
	 */
	public function covered_until(): ?string {
		$until = $this->rolled_until();
		return null === $until ? null : $this->days->end( $until );
	}

	/**
	 * Whether every decision of a day is still in the decisions table (the
	 * whole day is younger than the decision retention period).
	 *
	 * @param string $date Local date.
	 */
	public function is_complete( string $date ): bool {
		$cutoff = Retention::cutoff( $this->settings->retention()->decision_days, (int) $this->clock->now() );
		return $this->days->start( $date ) >= $cutoff;
	}

	/**
	 * Aggregates some days from the raw decisions and replaces them.
	 *
	 * @param string[] $dates Contiguous local dates, in order.
	 * @phpstan-param list<string> $dates
	 */
	private function store( array $dates ): bool {
		return $this->repo->replace( $dates, $this->repo->raw_groups( $this->days->bounds( $dates ) ) );
	}
}
