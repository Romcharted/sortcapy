<?php
/**
 * Background classification queue.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Pipeline;

use SortCapy\Plugin;

/**
 * Queues a new classification attempt through Action Scheduler, in the
 * plugin's group, with priority 5 so that rechecks run before bulk batches.
 *
 * Action Scheduler's procedural API only works from `action_scheduler_init`
 * (fired on init, priority 1): before that, as_enqueue_async_action() returns
 * 0 and raises _doing_it_wrong (ActionScheduler::is_initialized()). In that
 * case, and if Action Scheduler is missing altogether, WP-Cron is used.
 */
final class Scheduler {

	public const CLASSIFY_HOOK = 'sortcapy_classify';

	public const SWEEP_HOOK = 'sortcapy_recheck_pending';

	public const SWEEP_INTERVAL = 900;

	private const PRIORITY = 5;

	/**
	 * Queues an attempt for one object.
	 *
	 * Action Scheduler counts the running action as scheduled (and keeps its
	 * unique key), so a retry queued from inside an attempt passes $retry:
	 * no duplicate check, no unique flag.
	 *
	 * @param string $source_id Source identifier.
	 * @param int    $object_id Object identifier.
	 * @param int    $delay     Seconds to wait.
	 * @param bool   $retry     Queued from the running attempt itself.
	 * @return bool Whether an attempt is queued (a pending duplicate counts).
	 */
	public function enqueue( string $source_id, int $object_id, int $delay = 0, bool $retry = false ): bool {
		$args = array( $source_id, $object_id );

		if ( self::action_scheduler_ready() ) {
			if ( ! $retry && as_has_scheduled_action( self::CLASSIFY_HOOK, $args, Plugin::ACTION_GROUP ) ) {
				return true;
			}
			$id = $delay > 0
				? as_schedule_single_action( time() + $delay, self::CLASSIFY_HOOK, $args, Plugin::ACTION_GROUP, ! $retry, self::PRIORITY )
				: as_enqueue_async_action( self::CLASSIFY_HOOK, $args, Plugin::ACTION_GROUP, ! $retry, self::PRIORITY );
			return $id > 0;
		}

		if ( ! $retry && false !== wp_next_scheduled( self::CLASSIFY_HOOK, $args ) ) {
			return true;
		}
		return true === wp_schedule_single_event( time() + max( 0, $delay ), self::CLASSIFY_HOOK, $args );
	}

	/**
	 * Schedules the recurring sweep that re-queues items whose attempt was
	 * lost (a request that died between storing the object and queueing).
	 * Called on action_scheduler_init.
	 */
	public function ensure_sweep(): void {
		if ( ! self::action_scheduler_ready() ) {
			return;
		}
		if ( ! as_has_scheduled_action( self::SWEEP_HOOK, array(), Plugin::ACTION_GROUP ) ) {
			as_schedule_recurring_action( time() + self::SWEEP_INTERVAL, self::SWEEP_INTERVAL, self::SWEEP_HOOK, array(), Plugin::ACTION_GROUP, true, self::PRIORITY );
		}
	}

	/**
	 * Removes every queued attempt and the sweep (deactivation).
	 */
	public function clear(): void {
		if ( self::action_scheduler_ready() ) {
			as_unschedule_all_actions( '', array(), Plugin::ACTION_GROUP );
		}
		wp_unschedule_hook( self::CLASSIFY_HOOK );
	}

	/**
	 * Whether Action Scheduler's procedural API can be used now.
	 */
	public static function action_scheduler_ready(): bool {
		return function_exists( 'as_enqueue_async_action' ) && did_action( 'action_scheduler_init' ) > 0;
	}
}
