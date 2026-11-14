<?php
/**
 * Background send of the weekly summary.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Digest;

use SortCapy\Jev\Clock;
use SortCapy\Pipeline\Scheduler;
use SortCapy\Plugin;

/**
 * One single action, `sortcapy_digest_send`, at the next local "day, 8:00";
 * each run plans the next one. A single action rather than a weekly
 * recurring one: the hour stays at 8:00 across daylight saving time changes
 * and follows a new day or time zone at once. WP-Cron when Action Scheduler
 * is missing.
 */
final class DigestScheduler {

	public const HOOK = 'sortcapy_digest_send';

	/**
	 * Builds the scheduler.
	 *
	 * @param DigestStore $store Setting.
	 * @param Clock       $clock Clock.
	 */
	public function __construct( private DigestStore $store, private Clock $clock ) {
	}

	/**
	 * The dates of the current setting, in the site's time zone.
	 */
	public function schedule(): Schedule {
		return new Schedule( wp_timezone(), $this->store->get()->day );
	}

	/**
	 * Unix time of the next planned send, or null when off.
	 */
	public function next(): ?int {
		if ( ! $this->store->get()->enabled ) {
			return null;
		}
		if ( Scheduler::action_scheduler_ready() ) {
			$next = as_next_scheduled_action( self::HOOK, array(), Plugin::ACTION_GROUP );
			if ( is_int( $next ) ) {
				return $next;
			}
		} else {
			$next = wp_next_scheduled( self::HOOK );
			if ( is_int( $next ) ) {
				return $next;
			}
		}
		return $this->schedule()->next( (int) $this->clock->now() );
	}

	/**
	 * Plans the next send when the summary is on and none is planned (on
	 * action_scheduler_init, or init through WP-Cron).
	 */
	public function ensure_scheduled(): void {
		if ( ! $this->store->get()->enabled ) {
			return;
		}
		if ( Scheduler::action_scheduler_ready() ) {
			// Pending or running: a run in progress plans the next one itself.
			if ( ! as_has_scheduled_action( self::HOOK, array(), Plugin::ACTION_GROUP ) ) {
				$this->plan();
			}
			return;
		}
		if ( false === wp_next_scheduled( self::HOOK ) ) {
			$this->plan();
		}
	}

	/**
	 * Plans the send after now in place of any pending one (a run plans its
	 * successor while it still counts as scheduled itself).
	 */
	public function plan(): void {
		$when = $this->schedule()->next( (int) $this->clock->now() );
		if ( Scheduler::action_scheduler_ready() ) {
			// Cancels pending actions only, never the one running.
			as_unschedule_all_actions( self::HOOK, array(), Plugin::ACTION_GROUP );
			as_schedule_single_action( $when, self::HOOK, array(), Plugin::ACTION_GROUP );
			return;
		}
		wp_clear_scheduled_hook( self::HOOK );
		wp_schedule_single_event( $when, self::HOOK );
	}

	/**
	 * Plans again from the current setting, or removes what is planned when
	 * the summary is off (the setting or the time zone changed).
	 */
	public function reschedule(): void {
		if ( $this->store->get()->enabled ) {
			$this->plan();
			return;
		}
		self::unschedule();
	}

	/**
	 * After the setting changed: plans again when the day or the state
	 * changed (a new recipient changes nothing to the date).
	 *
	 * @param mixed $old_value Previous stored value.
	 * @param mixed $value     New stored value.
	 */
	public function on_change( mixed $old_value, mixed $value ): void {
		$old = DigestSettings::from_array( is_array( $old_value ) ? $old_value : array() );
		$new = DigestSettings::from_array( is_array( $value ) ? $value : array() );
		if ( $old->enabled !== $new->enabled || $old->day !== $new->day ) {
			$this->reschedule();
		}
	}

	/**
	 * Removes what is planned (setting turned off, deactivation).
	 */
	public static function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) && Scheduler::action_scheduler_ready() ) {
			as_unschedule_all_actions( self::HOOK, array(), Plugin::ACTION_GROUP );
		}
		wp_unschedule_hook( self::HOOK );
	}
}
