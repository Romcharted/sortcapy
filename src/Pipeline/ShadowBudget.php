<?php
/**
 * What the shadow model spends, month by month.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Pipeline;

use SortCapy\Jev\Clock;

// One counter per month, read and written in the options table directly:
// two Action Scheduler workers may add to it at the same time.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * The shadow model's spending of each calendar month (site time zone), in
 * nanodollars, in an option per month (`sortcapy_shadow_spend_YYYYMM`,
 * autoload off). A counter, not a sum over the shadow table: the retention
 * may keep a single day of rows, the cap is monthly. Each call adds its cost
 * with one UPDATE, so concurrent workers never lose an amount; the check
 * before a call can let one call per worker go past the cap (a fraction of
 * a cent).
 */
final class ShadowBudget {

	/**
	 * Prefix of the monthly counters.
	 */
	public const OPTION_PREFIX = 'sortcapy_shadow_spend_';

	/**
	 * Months of counters kept (the purge deletes older ones).
	 */
	public const MONTHS_KEPT = 13;

	/**
	 * Builds the budget.
	 *
	 * @param Clock $clock Time source.
	 */
	public function __construct( private Clock $clock ) {
	}

	/**
	 * The month of a time, `YYYYMM` in the site's time zone.
	 *
	 * @param int|null $time Unix time, now by default.
	 */
	public function month( ?int $time = null ): string {
		return (string) wp_date( 'Ym', $time ?? (int) $this->clock->now() );
	}

	/**
	 * Nanodollars spent in a month, read from the database (not from a cache
	 * another worker may have made stale).
	 *
	 * @param string|null $month `YYYYMM`, this month by default.
	 */
	public function spent( ?string $month = null ): int {
		global $wpdb;
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION_PREFIX . ( $month ?? $this->month() ) ) );
		return is_numeric( $value ) ? max( 0, (int) $value ) : 0;
	}

	/**
	 * Adds the cost of a call to this month's counter.
	 *
	 * @param int $nanos Cost in nanodollars.
	 */
	public function add( int $nanos ): void {
		global $wpdb;
		if ( $nanos <= 0 ) {
			return;
		}
		$name = self::OPTION_PREFIX . $this->month();
		add_option( $name, '0', '', false );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = CAST( option_value AS UNSIGNED ) + %d WHERE option_name = %s", $nanos, $name ) );
		wp_cache_delete( $name, 'options' );
	}

	/**
	 * Whether this month's spending reached a cap.
	 *
	 * @param int $cap_nanos Cap in nanodollars.
	 */
	public function reached( int $cap_nanos ): bool {
		return $this->spent() >= $cap_nanos;
	}

	/**
	 * Deletes the counters older than MONTHS_KEPT months.
	 *
	 * @return int Counters deleted.
	 */
	public function forget_old_months(): int {
		global $wpdb;
		$oldest = self::index( $this->month() ) - ( self::MONTHS_KEPT - 1 );
		$names  = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::OPTION_PREFIX ) . '%' ) );
		$count  = 0;
		foreach ( $names as $name ) {
			$month = substr( (string) $name, strlen( self::OPTION_PREFIX ) );
			if ( 1 === preg_match( '/^\d{6}$/', $month ) && self::index( $month ) < $oldest && delete_option( (string) $name ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Months since year 0 of a `YYYYMM` month, to count months back.
	 *
	 * @param string $month `YYYYMM`.
	 */
	private static function index( string $month ): int {
		return (int) substr( $month, 0, 4 ) * 12 + (int) substr( $month, 4, 2 ) - 1;
	}
}
