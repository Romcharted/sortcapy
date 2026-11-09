<?php
/**
 * Local days and their UTC bounds.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Stats;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Days follow the site's time zone (Settings > General), daylight saving
 * time included: a local day is 23, 24 or 25 hours long, so its UTC bounds
 * are computed from the time zone rather than from a fixed offset.
 *
 * Dates are `Y-m-d` strings in the site's time zone; bounds are UTC
 * datetimes (`Y-m-d H:i:s`) comparable with the `created_at` columns.
 */
final class DayBounds {

	/**
	 * Builds the helper.
	 *
	 * @param string|null $timezone Time zone name (tests); the site's when null.
	 */
	public function __construct( private ?string $timezone = null ) {
	}

	/**
	 * The time zone in use.
	 */
	public function zone(): DateTimeZone {
		return null === $this->timezone ? wp_timezone() : new DateTimeZone( $this->timezone );
	}

	/**
	 * The local date of a Unix time.
	 *
	 * @param int $time Unix time.
	 */
	public function date_of( int $time ): string {
		return ( new DateTimeImmutable( '@' . $time ) )->setTimezone( $this->zone() )->format( 'Y-m-d' );
	}

	/**
	 * The local date of a UTC datetime.
	 *
	 * @param string $utc UTC datetime (`Y-m-d H:i:s`).
	 */
	public function date_of_utc( string $utc ): string {
		return ( new DateTimeImmutable( $utc, new DateTimeZone( 'UTC' ) ) )->setTimezone( $this->zone() )->format( 'Y-m-d' );
	}

	/**
	 * UTC datetime of a local midnight.
	 *
	 * @param string $date Local date.
	 */
	public function start( string $date ): string {
		return ( new DateTimeImmutable( $date . ' 00:00:00', $this->zone() ) )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * UTC datetime of the midnight that ends a local day.
	 *
	 * @param string $date Local date.
	 */
	public function end( string $date ): string {
		return $this->start( self::shift( $date, 1 ) );
	}

	/**
	 * A date moved by a number of days.
	 *
	 * @param string $date Date.
	 * @param int    $days Days, negative to go back.
	 */
	public static function shift( string $date, int $days ): string {
		$day = new DateTimeImmutable( $date . ' 00:00:00', new DateTimeZone( 'UTC' ) );
		$gap = new DateInterval( 'P' . abs( $days ) . 'D' );
		return ( $days < 0 ? $day->sub( $gap ) : $day->add( $gap ) )->format( 'Y-m-d' );
	}

	/**
	 * Every date from $from to $to, both included (none when $from > $to).
	 *
	 * @param string $from First date.
	 * @param string $to   Last date.
	 * @return list<string>
	 */
	public static function range( string $from, string $to ): array {
		$dates = array();
		for ( $date = $from; $date <= $to; $date = self::shift( $date, 1 ) ) {
			$dates[] = $date;
		}
		return $dates;
	}

	/**
	 * The UTC bounds of each date, in order.
	 *
	 * @param string[] $dates Local dates, in ascending order.
	 * @phpstan-param list<string> $dates
	 * @return list<array{date: string, start: string, end: string}>
	 */
	public function bounds( array $dates ): array {
		return array_map(
			fn ( string $date ): array => array(
				'date'  => $date,
				'start' => $this->start( $date ),
				'end'   => $this->end( $date ),
			),
			$dates
		);
	}

	/**
	 * Whether a string is a valid `Y-m-d` date.
	 *
	 * @param string $date Candidate.
	 */
	public static function is_date( string $date ): bool {
		$parsed = DateTimeImmutable::createFromFormat( '!Y-m-d', $date, new DateTimeZone( 'UTC' ) );
		return false !== $parsed && $parsed->format( 'Y-m-d' ) === $date;
	}
}
