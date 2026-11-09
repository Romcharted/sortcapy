<?php
/**
 * Latency histogram with fixed buckets.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Stats;

/**
 * Percentiles cannot be added up from one day to the next, but bucket counts
 * can: the daily table keeps how many calls answered within each bucket, and
 * a period's p50 / p95 are read back from the merged counts by linear
 * interpolation inside the bucket that holds the rank. The result is an
 * approximation (shown with "≈"), at most one bucket away from the exact
 * nearest-rank value.
 */
final class LatencyHistogram {

	/**
	 * Upper bounds of the buckets, in milliseconds; a last bucket holds
	 * everything slower than 10 s.
	 */
	public const BOUNDS = array( 100, 200, 300, 500, 750, 1000, 1500, 2000, 3000, 5000, 10000 );

	/**
	 * Value reported for the open last bucket (the request timeout of a bulk
	 * call is 10 s, of a real-time one 3 s, so it is rarely used).
	 */
	public const LAST_UPPER = 20000;

	/**
	 * Number of buckets.
	 */
	public static function size(): int {
		return count( self::BOUNDS ) + 1;
	}

	/**
	 * SQL expressions counting the rows of each bucket (latency_ms column).
	 *
	 * @param string $column Column name.
	 * @return list<string>
	 */
	public static function sql_buckets( string $column = 'latency_ms' ): array {
		$parts = array();
		$lower = null;
		foreach ( self::BOUNDS as $i => $upper ) {
			$parts[] = null === $lower
				? "SUM( {$column} IS NOT NULL AND {$column} < {$upper} ) AS l{$i}"
				: "SUM( {$column} >= {$lower} AND {$column} < {$upper} ) AS l{$i}";
			$lower   = $upper;
		}
		$parts[] = 'SUM( ' . $column . ' >= ' . $lower . ' ) AS l' . count( self::BOUNDS );
		return $parts;
	}

	/**
	 * Bucket counts read from a row holding l0 … l11.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return list<int>
	 */
	public static function from_row( array $row ): array {
		$counts = array();
		$size   = self::size();
		for ( $i = 0; $i < $size; $i++ ) {
			$value    = $row[ 'l' . $i ] ?? 0;
			$counts[] = is_numeric( $value ) ? (int) $value : 0;
		}
		return $counts;
	}

	/**
	 * Counts stored as text (`1,0,4,…`), or zeros when unreadable.
	 *
	 * @param string $text Stored value.
	 * @return list<int>
	 */
	public static function decode( string $text ): array {
		$parts = '' === $text ? array() : explode( ',', $text );
		if ( count( $parts ) !== self::size() ) {
			return array_fill( 0, self::size(), 0 );
		}
		return array_map( 'intval', $parts );
	}

	/**
	 * Counts as text.
	 *
	 * @param int[] $counts Counts.
	 */
	public static function encode( array $counts ): string {
		return implode( ',', array_map( 'intval', $counts ) );
	}

	/**
	 * Sum of two histograms.
	 *
	 * @param int[] $a First.
	 * @param int[] $b Second.
	 * @return list<int>
	 */
	public static function merge( array $a, array $b ): array {
		$sum  = array();
		$size = self::size();
		for ( $i = 0; $i < $size; $i++ ) {
			$sum[] = (int) ( $a[ $i ] ?? 0 ) + (int) ( $b[ $i ] ?? 0 );
		}
		return $sum;
	}

	/**
	 * The p-th percentile, interpolated inside its bucket; null without samples.
	 *
	 * @param int[] $counts Bucket counts.
	 * @param float $p      Percentile, between 0 and 1.
	 */
	public static function percentile( array $counts, float $p ): ?int {
		$total = array_sum( $counts );
		if ( $total <= 0 ) {
			return null;
		}
		// Same rank as the exact method: the ceil( p × n )-th sample.
		$rank = max( 1, (int) ceil( round( $p * $total, 6 ) ) );
		$seen = 0;
		foreach ( array_values( $counts ) as $i => $count ) {
			if ( $count <= 0 ) {
				continue;
			}
			if ( $seen + $count >= $rank ) {
				$lower = 0 === $i ? 0 : self::BOUNDS[ $i - 1 ];
				$upper = self::BOUNDS[ $i ] ?? self::LAST_UPPER;
				// Position of the rank inside the bucket, samples spread evenly.
				$share = ( $rank - $seen - 0.5 ) / $count;
				return (int) round( $lower + ( $upper - $lower ) * $share );
			}
			$seen += $count;
		}
		return self::LAST_UPPER;
	}
}
