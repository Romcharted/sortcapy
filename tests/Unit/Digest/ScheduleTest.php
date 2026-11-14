<?php
/**
 * Dates of the weekly summary.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Digest;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use SortCapy\Digest\Schedule;

/**
 * @covers \SortCapy\Digest\Schedule
 */
final class ScheduleTest extends TestCase {

	private DateTimeZone $paris;

	protected function setUp(): void {
		parent::setUp();
		$this->paris = new DateTimeZone( 'Europe/Paris' );
	}

	/**
	 * Unix time of a wall-clock time in Paris.
	 *
	 * @param string $local Local date and time.
	 */
	private function paris( string $local ): int {
		return ( new DateTimeImmutable( $local, $this->paris ) )->getTimestamp();
	}

	/**
	 * Wall-clock time in Paris of a Unix time.
	 *
	 * @param int $time Unix time.
	 */
	private function local( int $time ): string {
		return ( new DateTimeImmutable( '@' . $time ) )->setTimezone( $this->paris )->format( 'D Y-m-d H:i' );
	}

	public function test_next_monday_at_eight_and_the_week_it_covers(): void {
		$schedule = new Schedule( $this->paris, 1 );
		$now      = $this->paris( '2026-11-14 13:00' );

		$this->assertSame( 'Mon 2026-11-16 08:00', $this->local( $schedule->next( $now ) ) );
		$this->assertSame( 'Mon 2026-11-09 08:00', $this->local( $schedule->previous( $now ) ) );
		// The send of 9 November covers Monday 2 to Sunday 8.
		$this->assertSame( '2026-11-02', $schedule->week_of( $schedule->previous( $now ) ) );
		$this->assertSame( '2026-11-02', $schedule->last_week( $now ) );
	}

	public function test_the_send_day_itself(): void {
		$schedule = new Schedule( $this->paris, 1 );

		// Before 8:00: today. At 8:00 sharp: that send is the latest, the next is in a week.
		$this->assertSame( 'Mon 2026-11-16 08:00', $this->local( $schedule->next( $this->paris( '2026-11-16 07:59' ) ) ) );
		$this->assertSame( 'Mon 2026-11-23 08:00', $this->local( $schedule->next( $this->paris( '2026-11-16 08:00' ) ) ) );
		$this->assertSame( 'Mon 2026-11-16 08:00', $this->local( $schedule->previous( $this->paris( '2026-11-16 08:00' ) ) ) );
		$this->assertSame( '2026-11-09', $schedule->last_week( $this->paris( '2026-11-16 08:00' ) ) );
	}

	public function test_eight_oclock_stays_eight_oclock_across_daylight_saving_time(): void {
		$schedule = new Schedule( $this->paris, 1 );

		// 25 October 2026: back to winter time. The week lasts 169 hours.
		$next     = $schedule->next( $this->paris( '2026-10-23 12:00' ) );
		$previous = $schedule->previous( $this->paris( '2026-10-23 12:00' ) );
		$this->assertSame( 'Mon 2026-10-26 08:00', $this->local( $next ) );
		$this->assertSame( 'Mon 2026-10-19 08:00', $this->local( $previous ) );
		$this->assertSame( 169 * 3600, $next - $previous );

		// 29 March 2026: summer time. The week lasts 167 hours.
		$next     = $schedule->next( $this->paris( '2026-03-28 12:00' ) );
		$previous = $schedule->previous( $this->paris( '2026-03-28 12:00' ) );
		$this->assertSame( 'Mon 2026-03-30 08:00', $this->local( $next ) );
		$this->assertSame( 167 * 3600, $next - $previous );
	}

	public function test_a_sunday_send_on_the_day_the_clocks_change(): void {
		$schedule = new Schedule( $this->paris, 7 );
		$now      = $this->paris( '2026-03-29 09:00' );

		$this->assertSame( 'Sun 2026-03-29 08:00', $this->local( $schedule->previous( $now ) ) );
		$this->assertSame( 'Sun 2026-04-05 08:00', $this->local( $schedule->next( $now ) ) );
		$this->assertSame( '2026-03-22', $schedule->last_week( $now ) );
	}

	public function test_another_time_zone_and_hour(): void {
		$schedule = new Schedule( new DateTimeZone( 'America/New_York' ), 3, 6 );
		$next     = $schedule->next( ( new DateTimeImmutable( '2026-11-14 12:00', new DateTimeZone( 'UTC' ) ) )->getTimestamp() );

		$this->assertSame( '2026-11-18 06:00', ( new DateTimeImmutable( '@' . $next ) )->setTimezone( new DateTimeZone( 'America/New_York' ) )->format( 'Y-m-d H:i' ) );
	}
}
