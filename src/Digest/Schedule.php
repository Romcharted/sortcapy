<?php
/**
 * Dates of the weekly summary.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Digest;

use DateTimeImmutable;
use DateTimeZone;

/**
 * When the summary goes and which week it covers, in the site's time zone.
 * Pure date arithmetic on local wall-clock times, so a send stays at 8:00
 * across daylight saving time changes (in Paris, the week of 25 October
 * lasts 169 hours).
 *
 * A send on local date D covers the seven local days D-7 to D-1; the week is
 * named by its first day.
 */
final class Schedule {

	/**
	 * How late a send may still go, in seconds: past that (a site without
	 * any traffic for days), the week is skipped.
	 */
	public const GRACE = 3 * DAY_IN_SECONDS;

	/**
	 * Builds the schedule.
	 *
	 * @param DateTimeZone $zone Site time zone.
	 * @param int          $day  Day of the week, 1 (Monday) to 7 (Sunday).
	 * @param int          $hour Local hour.
	 */
	public function __construct(
		private DateTimeZone $zone,
		private int $day = DigestSettings::DEFAULT_DAY,
		private int $hour = DigestSettings::HOUR,
	) {
	}

	/**
	 * The first send strictly after $now (Unix time).
	 *
	 * @param int $now Unix time.
	 */
	public function next( int $now ): int {
		$local = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( $this->zone );
		$ahead = ( $this->day - (int) $local->format( 'N' ) + 7 ) % 7;
		$send  = $local->setTime( 0, 0 )->modify( '+' . $ahead . ' days' )->setTime( $this->hour, 0 );
		if ( $send->getTimestamp() <= $now ) {
			$send = $send->modify( '+7 days' )->setTime( $this->hour, 0 );
		}
		return $send->getTimestamp();
	}

	/**
	 * The latest send at or before $now (Unix time).
	 *
	 * @param int $now Unix time.
	 */
	public function previous( int $now ): int {
		$next = ( new DateTimeImmutable( '@' . $this->next( $now ) ) )->setTimezone( $this->zone );
		return $next->modify( '-7 days' )->setTime( $this->hour, 0 )->getTimestamp();
	}

	/**
	 * First local day (Y-m-d) of the week a send at $send covers.
	 *
	 * @param int $send Unix time of the send.
	 */
	public function week_of( int $send ): string {
		return ( new DateTimeImmutable( '@' . $send ) )->setTimezone( $this->zone )->modify( '-7 days' )->format( 'Y-m-d' );
	}

	/**
	 * First local day (Y-m-d) of the last finished week before $now: the one
	 * the latest send covers (previews and tests use it too).
	 *
	 * @param int $now Unix time.
	 */
	public function last_week( int $now ): string {
		return $this->week_of( $this->previous( $now ) );
	}
}
