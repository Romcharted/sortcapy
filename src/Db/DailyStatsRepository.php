<?php
/**
 * The daily statistics table.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Db;

use SortCapy\Stats\LatencyHistogram;

// The plugin's own tables: no core API or object cache exists for them.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Reads and writes `sortcapy_stats_daily`, and groups raw decisions into the
 * same shape, so that a day can be read from either place.
 *
 * A group is one local day × Source × provider × model × prompt version ×
 * category chosen (`label`, '' without an answer) × status × error code. It
 * holds no object, no text and no person.
 *
 * @phpstan-type Group array{date: string, source: string, provider: string, model: string, prompt_version: string, label: string, status: string, error_code: string, decisions: int, cost_nanos: int, confidence_sum: float, confidence_count: int, latency: list<int>}
 */
final class DailyStatsRepository {

	/**
	 * Full name of the table.
	 */
	public static function table(): string {
		return Schema::stats_daily_table();
	}

	/**
	 * Raw decisions grouped per local day (the bounds give each day's UTC
	 * start and end, so daylight saving time is respected).
	 *
	 * @param array<int, array{date: string, start: string, end: string}> $days   Contiguous days, in order.
	 * @param string|null                                                 $source Only this Source.
	 * @return list<Group>
	 */
	public function raw_groups( array $days, ?string $source = null ): array {
		global $wpdb;
		$days = array_values( $days );
		if ( array() === $days ) {
			return array();
		}

		$case = 'CASE';
		$args = array();
		foreach ( $days as $day ) {
			$case  .= ' WHEN created_at < %s THEN %s';
			$args[] = $day['end'];
			$args[] = $day['date'];
		}
		$case .= ' END';

		$buckets = implode( ', ', LatencyHistogram::sql_buckets( "( CASE WHEN status <> 'error' THEN latency_ms END )" ) );
		$where   = 'created_at >= %s AND created_at < %s';
		$args[]  = $days[0]['start'];
		$args[]  = $days[ count( $days ) - 1 ]['end'];
		if ( null !== $source ) {
			$where .= ' AND source = %s';
			$args[] = $source;
		}

		$sql = "SELECT {$case} AS day, source, provider, model, prompt_version, COALESCE( label, '' ) AS label, status, COALESCE( error_code, '' ) AS error_code,
				COUNT(*) AS decisions, COALESCE( SUM( cost_nanos ), 0 ) AS cost, COALESCE( SUM( confidence ), 0 ) AS confidence_sum, COUNT( confidence ) AS confidence_count, {$buckets}
			FROM {$wpdb->prefix}sortcapy_decisions
			WHERE {$where}
			GROUP BY day, source, provider, model, prompt_version, label, status, error_code
			ORDER BY day, source";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Placeholders only; the bucket expressions are constants.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$args ), ARRAY_A );

		$groups = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$groups[] = array(
				'date'             => (string) $row['day'],
				'source'           => (string) $row['source'],
				'provider'         => (string) $row['provider'],
				'model'            => (string) $row['model'],
				'prompt_version'   => (string) $row['prompt_version'],
				'label'            => (string) $row['label'],
				'status'           => (string) $row['status'],
				'error_code'       => (string) $row['error_code'],
				'decisions'        => (int) $row['decisions'],
				'cost_nanos'       => (int) $row['cost'],
				'confidence_sum'   => (float) $row['confidence_sum'],
				'confidence_count' => (int) $row['confidence_count'],
				'latency'          => LatencyHistogram::from_row( $row ),
			);
		}
		return $groups;
	}

	/**
	 * Stored groups between two dates (both included).
	 *
	 * @param string      $from   First local date.
	 * @param string      $to     Last local date.
	 * @param string|null $source Only this Source.
	 * @return list<Group>
	 */
	public function stored_groups( string $from, string $to, ?string $source = null ): array {
		global $wpdb;
		if ( $from > $to ) {
			return array();
		}
		$table = self::table();
		if ( null === $source ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name only.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE day >= %s AND day <= %s ORDER BY day, source", $from, $to ), ARRAY_A );
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name only.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE day >= %s AND day <= %s AND source = %s ORDER BY day, source", $from, $to, $source ), ARRAY_A );
		}

		$groups = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$groups[] = array(
				'date'             => (string) $row['day'],
				'source'           => (string) $row['source'],
				'provider'         => (string) $row['provider'],
				'model'            => (string) $row['model'],
				'prompt_version'   => (string) $row['prompt_version'],
				'label'            => (string) $row['label'],
				'status'           => (string) $row['status'],
				'error_code'       => (string) $row['error_code'],
				'decisions'        => (int) $row['decisions'],
				'cost_nanos'       => (int) $row['cost_nanos'],
				'confidence_sum'   => (float) $row['confidence_sum'],
				'confidence_count' => (int) $row['confidence_count'],
				'latency'          => LatencyHistogram::decode( (string) $row['latency_hist'] ),
			);
		}
		return $groups;
	}

	/**
	 * Replaces the stored groups of some days: delete, then insert.
	 *
	 * @param string[] $dates  Local dates being replaced.
	 * @param array[]  $groups New groups of those dates.
	 * @phpstan-param list<string> $dates
	 * @phpstan-param list<Group> $groups
	 */
	public function replace( array $dates, array $groups ): bool {
		global $wpdb;
		if ( array() === $dates ) {
			return true;
		}
		$table        = self::table();
		$placeholders = implode( ', ', array_fill( 0, count( $dates ), '%s' ) );

		// No explicit transaction: it would commit one the caller may have
		// opened. One DELETE and multi-row INSERTs keep the gap a reader may
		// see as short as two statements.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Table name and generated placeholders.
		$ok = false !== $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE day IN ( {$placeholders} )", ...$dates ) );
		foreach ( array_chunk( $groups, 500 ) as $chunk ) {
			if ( ! $ok ) {
				break;
			}
			$rows = array();
			$args = array();
			foreach ( $chunk as $group ) {
				$rows[] = '( %s, %s, %s, %s, %s, %s, %s, %s, %d, %d, %f, %d, %s )';
				array_push(
					$args,
					$group['date'],
					$group['source'],
					$group['provider'],
					$group['model'],
					$group['prompt_version'],
					$group['label'],
					$group['status'],
					$group['error_code'],
					$group['decisions'],
					$group['cost_nanos'],
					round( $group['confidence_sum'], 4 ),
					$group['confidence_count'],
					LatencyHistogram::encode( $group['latency'] )
				);
			}
			$values = implode( ', ', $rows );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Table name and generated placeholders.
			$ok = false !== $wpdb->query( $wpdb->prepare( "INSERT INTO {$table} ( day, source, provider, model, prompt_version, label, status, error_code, decisions, cost_nanos, confidence_sum, confidence_count, latency_hist ) VALUES {$values}", ...$args ) );
		}//end foreach
		return $ok;
	}

	/**
	 * Date and time of the oldest decision still stored, or null.
	 */
	public function oldest_decision(): ?string {
		global $wpdb;
		$oldest = $wpdb->get_var( "SELECT MIN( created_at ) FROM {$wpdb->prefix}sortcapy_decisions" );
		return is_string( $oldest ) && '' !== $oldest ? $oldest : null;
	}

	/**
	 * Date and time of the first decision at or after a moment, or null.
	 *
	 * @param string $utc UTC datetime.
	 */
	public function next_decision( string $utc ): ?string {
		global $wpdb;
		$next = $wpdb->get_var( $wpdb->prepare( "SELECT MIN( created_at ) FROM {$wpdb->prefix}sortcapy_decisions WHERE created_at >= %s", $utc ) );
		return is_string( $next ) && '' !== $next ? $next : null;
	}

	/**
	 * Date of the oldest stored day, or null.
	 */
	public function oldest_day(): ?string {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name only.
		$oldest = $wpdb->get_var( "SELECT MIN( day ) FROM {$table}" );
		return is_string( $oldest ) && '' !== $oldest ? $oldest : null;
	}

	/**
	 * Empties the table.
	 */
	public function truncate(): void {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name only.
		$wpdb->query( "DELETE FROM {$table}" );
	}
}
