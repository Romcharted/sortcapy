<?php
/**
 * Reads and writes bulk jobs.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Db;

use SortCapy\Jobs\Job;
use SortCapy\Jobs\Pack;
use SortCapy\Sources\BulkSelection;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table; a job changes on every object, caching would serve stale progress.

/**
 * Repository of the sortcapy_jobs table.
 *
 * Every counter moves with one UPDATE … SET n = n + 1, so a tick from the
 * browser and a batch from Action Scheduler never overwrite each other; the
 * lock keeps them from working on the same job at once anyway.
 */
final class JobRepository {

	public const PROCESSED = 'processed';
	public const SKIPPED   = 'skipped';
	public const FAILED    = 'failed';

	/**
	 * Creates a running job.
	 *
	 * @param string        $source      Source identifier.
	 * @param BulkSelection $selection   Selection.
	 * @param int           $total       Objects selected.
	 * @param int           $batch_size  Objects per batch.
	 * @param int|null      $low         Low end of the estimate, in nanodollars.
	 * @param int|null      $high        High end of the estimate, in nanodollars.
	 * @param int           $user_id     Who started it.
	 * @param int           $per_request Objects sent in one request.
	 * @return int Job identifier, 0 on failure.
	 */
	public function create( string $source, BulkSelection $selection, int $total, int $batch_size, ?int $low, ?int $high, int $user_id, int $per_request = 1 ): int {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$ok  = $wpdb->insert(
			Schema::jobs_table(),
			array(
				'source'              => $source,
				'status'              => Job::RUNNING,
				'selection'           => (string) wp_json_encode( $selection->to_array() ),
				'total'               => max( 0, $total ),
				'batch_size'          => max( 1, $batch_size ),
				'estimate_low_nanos'  => $low,
				'estimate_high_nanos' => $high,
				'user_id'             => $user_id > 0 ? $user_id : null,
				'created_at'          => $now,
				'updated_at'          => $now,
				'per_request'         => max( 1, min( Pack::MAX_ITEMS, $per_request ) ),
			),
			array( '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%s', '%s', '%d' )
		);
		return false === $ok ? 0 : (int) $wpdb->insert_id;
	}

	/**
	 * A job, or null.
	 *
	 * @param int $id Job identifier.
	 */
	public function get( int $id ): ?Job {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}sortcapy_jobs WHERE id = %d", $id ), ARRAY_A );
		return is_array( $row ) ? Job::from_row( $row ) : null;
	}

	/**
	 * The most recent jobs, newest first.
	 *
	 * @param int $limit Most jobs returned.
	 * @return list<Job>
	 */
	public function latest( int $limit = 20 ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}sortcapy_jobs ORDER BY id DESC LIMIT %d", max( 1, $limit ) ), ARRAY_A );
		return is_array( $rows ) ? array_values( array_map( array( Job::class, 'from_row' ), $rows ) ) : array();
	}

	/**
	 * The running or paused job of a Source, if any.
	 *
	 * @param string $source Source identifier.
	 */
	public function active_for( string $source ): ?Job {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}sortcapy_jobs WHERE source = %s AND status IN ( 'running', 'paused' ) ORDER BY id DESC LIMIT 1", $source ), ARRAY_A );
		return is_array( $row ) ? Job::from_row( $row ) : null;
	}

	/**
	 * Identifiers of the jobs with a status.
	 *
	 * @param string $status Status.
	 * @return list<int>
	 */
	public function ids_with_status( string $status ): array {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}sortcapy_jobs WHERE status = %s ORDER BY id ASC", $status ) );
		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Changes the status. A final status (done, cancelled, failed) sets
	 * finished_at; an error code is kept for the screen.
	 *
	 * @param int         $id     Job identifier.
	 * @param string      $status New status.
	 * @param string|null $error  Error code, or null to keep the last one.
	 * @param string[]    $from   Only if the current status is one of these (empty: any).
	 * @return bool Whether a row changed.
	 */
	public function set_status( int $id, string $status, ?string $error = null, array $from = array() ): bool {
		global $wpdb;
		$final = in_array( $status, array( Job::DONE, Job::CANCELLED, Job::FAILED ), true );
		$now   = current_time( 'mysql', true );
		$in    = array() === $from ? '' : ' AND status IN ( ' . implode( ', ', array_fill( 0, count( $from ), '%s' ) ) . ' )';
		$args  = array_merge( array( $status, null === $error ? 0 : 1, (string) $error, $final ? 1 : 0, $now, $now, $id ), array_values( $from ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Generated placeholders.
		$changed = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}sortcapy_jobs SET status = %s, last_error = IF( %d = 1, %s, last_error ), finished_at = IF( %d = 1, %s, NULL ), updated_at = %s WHERE id = %d{$in}", ...$args ) );
		return is_int( $changed ) && $changed > 0;
	}

	/**
	 * Restarts a paused or failed job: no wait, no error count.
	 *
	 * @param int $id Job identifier.
	 * @return bool Whether it was resumable.
	 */
	public function resume( int $id ): bool {
		global $wpdb;
		$changed = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}sortcapy_jobs SET status = 'running', next_allowed_at = 0, consecutive_failures = 0, last_error = NULL, finished_at = NULL, updated_at = %s WHERE id = %d AND status IN ( 'paused', 'failed' )", current_time( 'mysql', true ), $id ) );
		return is_int( $changed ) && $changed > 0;
	}

	/**
	 * Takes the job's lock until $until, unless someone holds it.
	 *
	 * @param int $id    Job identifier.
	 * @param int $now   Unix time.
	 * @param int $until Unix time the lock expires (a crashed runner frees it then).
	 * @return string|null Lock token, or null if the job is locked.
	 */
	public function lock( int $id, int $now, int $until ): ?string {
		global $wpdb;
		$token   = wp_generate_password( 32, false );
		$changed = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}sortcapy_jobs SET lock_token = %s, locked_until = %d WHERE id = %d AND locked_until < %d", $token, $until, $id, $now ) );
		return 1 === $changed ? $token : null;
	}

	/**
	 * Frees the lock, if this token still holds it.
	 *
	 * @param int    $id    Job identifier.
	 * @param string $token Lock token.
	 */
	public function unlock( int $id, string $token ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}sortcapy_jobs SET lock_token = NULL, locked_until = 0 WHERE id = %d AND lock_token = %s", $id, $token ) );
	}

	/**
	 * Moves the cursor past one object and counts it. A classified object
	 * resets the error count; a failed one adds to it.
	 *
	 * @param int         $id        Job identifier.
	 * @param int         $object_id Object handled.
	 * @param string      $outcome   PROCESSED, SKIPPED or FAILED.
	 * @param int         $tokens    Input tokens used.
	 * @param int         $nanos     Cost, in nanodollars.
	 * @param string|null $error     Error code of a failed object.
	 */
	public function advance( int $id, int $object_id, string $outcome, int $tokens = 0, int $nanos = 0, ?string $error = null ): void {
		global $wpdb;
		$processed = self::PROCESSED === $outcome ? 1 : 0;
		$skipped   = self::SKIPPED === $outcome ? 1 : 0;
		$failed    = self::FAILED === $outcome ? 1 : 0;
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}sortcapy_jobs SET
				last_id = GREATEST( last_id, %d ),
				processed = processed + %d,
				skipped = skipped + %d,
				failed = failed + %d,
				consecutive_failures = IF( %d = 1, consecutive_failures + 1, IF( %d = 1, 0, consecutive_failures ) ),
				last_error = IF( %d = 1, %s, last_error ),
				spent_tokens = spent_tokens + %d,
				spent_nanos = spent_nanos + %d,
				updated_at = %s
				WHERE id = %d",
				$object_id,
				$processed,
				$skipped,
				$failed,
				$failed,
				$processed,
				$failed,
				(string) $error,
				max( 0, $tokens ),
				max( 0, $nanos ),
				current_time( 'mysql', true ),
				$id
			)
		);
	}

	/**
	 * Waits before the next batch (rate limit or a temporary error).
	 *
	 * @param int    $id         Job identifier.
	 * @param int    $until      Unix time of the next batch.
	 * @param int    $batch_size New batch size.
	 * @param string $error      Error code.
	 * @param bool   $count      Whether the error counts towards the consecutive limit.
	 * @return int Consecutive errors after this one.
	 */
	public function throttle( int $id, int $until, int $batch_size, string $error, bool $count = false ): int {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}sortcapy_jobs SET next_allowed_at = %d, batch_size = %d, last_error = %s, consecutive_failures = consecutive_failures + %d, updated_at = %s WHERE id = %d", $until, max( 1, $batch_size ), $error, $count ? 1 : 0, current_time( 'mysql', true ), $id ) );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT consecutive_failures FROM {$wpdb->prefix}sortcapy_jobs WHERE id = %d", $id ) );
	}

	/**
	 * Changes the batch size.
	 *
	 * @param int $id         Job identifier.
	 * @param int $batch_size Objects per batch.
	 */
	public function set_batch_size( int $id, int $batch_size ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}sortcapy_jobs SET batch_size = %d WHERE id = %d", max( 1, $batch_size ), $id ) );
	}
}
