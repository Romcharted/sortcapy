<?php
/**
 * Queries of the privacy tools and of the retention purge.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Db;

use SortCapy\Pipeline\Decision;

// The plugin's own tables: no core API or object cache exists for them.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Finds, exports, anonymises and purges rows of the three SortCapy tables.
 * Every write is bounded (LIMIT), so one call never locks a large table for
 * long.
 */
final class PrivacyRepository {

	/**
	 * Source identifiers that have at least one decision.
	 *
	 * @return list<string>
	 */
	public function sources_with_decisions(): array {
		global $wpdb;
		$ids = $wpdb->get_col( "SELECT DISTINCT source FROM {$wpdb->prefix}sortcapy_decisions" );
		return array_values( array_map( 'strval', $ids ) );
	}

	/**
	 * Decisions of a Source about some objects, oldest first.
	 *
	 * @param string $source      Source identifier.
	 * @param string $object_type Object type.
	 * @param int[]  $object_ids  Object identifiers.
	 * @phpstan-param list<int> $object_ids
	 * @return list<array<string, mixed>>
	 */
	public function decisions_for( string $source, string $object_type, array $object_ids ): array {
		global $wpdb;
		$object_ids = array_values( array_filter( array_map( 'intval', $object_ids ), static fn ( int $id ): bool => $id > 0 ) );
		if ( array() === $object_ids ) {
			return array();
		}
		$in = implode( ', ', array_fill( 0, count( $object_ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Generated placeholders.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}sortcapy_decisions WHERE source = %s AND object_type = %s AND object_id IN ( {$in} ) ORDER BY id ASC", ...array_merge( array( $source, $object_type ), $object_ids ) ), ARRAY_A );
		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * Deletes decisions and detaches their feedback (kept: it holds no text
	 * and no person, and calibrates the thresholds).
	 *
	 * @param int[] $ids Decision identifiers.
	 * @phpstan-param list<int> $ids
	 * @return int Rows deleted.
	 */
	public function delete_decisions( array $ids ): int {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ), static fn ( int $id ): bool => $id > 0 ) );
		if ( array() === $ids ) {
			return 0;
		}
		$in = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}sortcapy_feedback SET decision_id = 0 WHERE decision_id IN ( {$in} )", ...$ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Generated placeholders.
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}sortcapy_decisions WHERE id IN ( {$in} )", ...$ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Generated placeholders.
		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * Feedback rows written by a user, oldest first.
	 *
	 * @param int $user_id  User identifier.
	 * @param int $page     Page, from 1.
	 * @param int $per_page Rows per page.
	 * @return list<array<string, mixed>>
	 */
	public function feedback_by( int $user_id, int $page, int $per_page ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}sortcapy_feedback WHERE user_id = %d ORDER BY id ASC LIMIT %d OFFSET %d", $user_id, $per_page, ( $page - 1 ) * $per_page ), ARRAY_A );
		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * Bulk jobs started by a user, oldest first.
	 *
	 * @param int $user_id  User identifier.
	 * @param int $page     Page, from 1.
	 * @param int $per_page Rows per page.
	 * @return list<array<string, mixed>>
	 */
	public function jobs_by( int $user_id, int $page, int $per_page ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, source, status, total, processed, spent_nanos, created_at, finished_at FROM {$wpdb->prefix}sortcapy_jobs WHERE user_id = %d ORDER BY id ASC LIMIT %d OFFSET %d", $user_id, $per_page, ( $page - 1 ) * $per_page ), ARRAY_A );
		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * Removes a user from every table: reviews, reviewed decisions and jobs
	 * keep their content but no longer point to the person.
	 *
	 * @param int $user_id User identifier.
	 * @return int Rows anonymised.
	 */
	public function forget_user( int $user_id ): int {
		global $wpdb;
		$count = 0;
		foreach ( array(
			array( Schema::feedback_table(), 'user_id' ),
			array( Schema::decisions_table(), 'reviewed_by' ),
			array( Schema::jobs_table(), 'user_id' ),
		) as list( $table, $column ) ) {
			$updated = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET %i = NULL WHERE %i = %d', $table, $column, $column, $user_id ) );
			$count  += is_int( $updated ) ? $updated : 0;
		}
		return $count;
	}

	/**
	 * Empties the raw answers of decisions created before a date.
	 *
	 * @param string $before UTC date (`Y-m-d H:i:s`).
	 * @param int    $limit  Most rows changed.
	 * @return int Rows changed.
	 */
	public function purge_answers( string $before, int $limit ): int {
		global $wpdb;
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}sortcapy_decisions SET answers = NULL WHERE answers IS NOT NULL AND created_at < %s LIMIT %d", $before, $limit ) );
		return is_int( $updated ) ? $updated : 0;
	}

	/**
	 * Deletes decisions created before a date, except those still waiting
	 * for a human in the review queue.
	 *
	 * @param string $before UTC date (`Y-m-d H:i:s`).
	 * @param int    $limit  Most rows deleted.
	 * @return int Rows deleted.
	 */
	public function purge_decisions( string $before, int $limit ): int {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}sortcapy_decisions WHERE created_at < %s AND NOT ( status IN ( %s, %s ) AND reviewed_at IS NULL ) ORDER BY id ASC LIMIT %d", $before, Decision::PENDING_REVIEW, Decision::SUGGESTED, $limit ) );
		if ( array() === $ids ) {
			return 0;
		}
		$in      = implode( ', ', array_map( 'intval', $ids ) );
		$deleted = $wpdb->query( "DELETE FROM {$wpdb->prefix}sortcapy_decisions WHERE id IN ( {$in} )" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integers only.
		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * Deletes bulk jobs that ended before a date. Running or paused jobs are
	 * kept whatever their age.
	 *
	 * @param string $before UTC date (`Y-m-d H:i:s`).
	 * @param int    $limit  Most rows deleted.
	 * @return int Rows deleted.
	 */
	public function purge_jobs( string $before, int $limit ): int {
		global $wpdb;
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}sortcapy_jobs WHERE status IN ( 'done', 'cancelled', 'failed' ) AND updated_at < %s LIMIT %d", $before, $limit ) );
		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * Deletes feedback created before a date.
	 *
	 * @param string $before UTC date (`Y-m-d H:i:s`).
	 * @param int    $limit  Most rows deleted.
	 * @return int Rows deleted.
	 */
	public function purge_feedback( string $before, int $limit ): int {
		global $wpdb;
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}sortcapy_feedback WHERE created_at < %s LIMIT %d", $before, $limit ) );
		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * Decisions whose raw answers purge_answers() would empty.
	 *
	 * @param string $before UTC date (`Y-m-d H:i:s`).
	 */
	public function count_answers( string $before ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}sortcapy_decisions WHERE answers IS NOT NULL AND created_at < %s", $before ) );
	}

	/**
	 * Decisions purge_decisions() would delete.
	 *
	 * @param string $before UTC date (`Y-m-d H:i:s`).
	 */
	public function count_decisions( string $before ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}sortcapy_decisions WHERE created_at < %s AND NOT ( status IN ( %s, %s ) AND reviewed_at IS NULL )", $before, Decision::PENDING_REVIEW, Decision::SUGGESTED ) );
	}

	/**
	 * Jobs purge_jobs() would delete.
	 *
	 * @param string $before UTC date (`Y-m-d H:i:s`).
	 */
	public function count_jobs( string $before ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}sortcapy_jobs WHERE status IN ( 'done', 'cancelled', 'failed' ) AND updated_at < %s", $before ) );
	}

	/**
	 * Feedback rows purge_feedback() would delete.
	 *
	 * @param string $before UTC date (`Y-m-d H:i:s`).
	 */
	public function count_feedback( string $before ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}sortcapy_feedback WHERE created_at < %s", $before ) );
	}

	/**
	 * Row counts of the three tables, for Site Health.
	 *
	 * @return array{decisions: int, feedback: int, jobs: int}
	 */
	public function counts(): array {
		global $wpdb;
		return array(
			'decisions' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}sortcapy_decisions" ),
			'feedback'  => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}sortcapy_feedback" ),
			'jobs'      => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}sortcapy_jobs" ),
		);
	}
}
