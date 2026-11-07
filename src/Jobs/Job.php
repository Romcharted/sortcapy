<?php
/**
 * A bulk job, as stored in the sortcapy_jobs table.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jobs;

/**
 * Read-only state of a bulk job.
 *
 * Statuses: running (a batch is due or in progress), paused, cancelled,
 * done and failed (stopped by an error; it can be resumed). Costs are in
 * nanodollars (1e-9 USD), like the decisions table.
 */
final class Job {

	public const RUNNING   = 'running';
	public const PAUSED    = 'paused';
	public const CANCELLED = 'cancelled';
	public const DONE      = 'done';
	public const FAILED    = 'failed';

	/**
	 * Builds a job.
	 *
	 * @param int                  $id                   Identifier.
	 * @param string               $source               Source identifier.
	 * @param string               $status               Status.
	 * @param array<string, mixed> $selection            Selection (BulkSelection::to_array()).
	 * @param int                  $total                Objects selected when the job started.
	 * @param int                  $processed            Objects classified.
	 * @param int                  $skipped              Objects skipped (gone, empty, or already classified by this job).
	 * @param int                  $failed               Objects the provider could not classify.
	 * @param int                  $last_id              Cursor: the last object identifier handled.
	 * @param int                  $batch_size           Objects per batch.
	 * @param int                  $next_allowed_at      Unix time before which no batch runs (rate limit).
	 * @param int                  $consecutive_failures Errors in a row.
	 * @param int|null             $estimate_low_nanos   Low end of the estimate.
	 * @param int|null             $estimate_high_nanos  High end of the estimate.
	 * @param int                  $spent_tokens         Input tokens used.
	 * @param int                  $spent_nanos          Cost so far.
	 * @param string|null          $last_error           Last error code.
	 * @param int                  $user_id              Who started it.
	 * @param string               $created_at           UTC datetime.
	 * @param string               $updated_at           UTC datetime.
	 * @param string|null          $finished_at          UTC datetime.
	 * @param int                  $per_request          Objects sent in one request (Pack).
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $source,
		public readonly string $status,
		public readonly array $selection,
		public readonly int $total,
		public readonly int $processed,
		public readonly int $skipped,
		public readonly int $failed,
		public readonly int $last_id,
		public readonly int $batch_size,
		public readonly int $next_allowed_at,
		public readonly int $consecutive_failures,
		public readonly ?int $estimate_low_nanos,
		public readonly ?int $estimate_high_nanos,
		public readonly int $spent_tokens,
		public readonly int $spent_nanos,
		public readonly ?string $last_error,
		public readonly int $user_id,
		public readonly string $created_at,
		public readonly string $updated_at,
		public readonly ?string $finished_at,
		public readonly int $per_request = 1,
	) {
	}

	/**
	 * Builds a job from a database row.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	public static function from_row( array $row ): self {
		$selection = is_string( $row['selection'] ?? null ) ? json_decode( $row['selection'], true ) : null;
		$int       = static fn ( string $key ): int => (int) ( $row[ $key ] ?? 0 );
		$nullable  = static fn ( string $key ): ?int => isset( $row[ $key ] ) && is_numeric( $row[ $key ] ) ? (int) $row[ $key ] : null;

		return new self(
			$int( 'id' ),
			(string) ( $row['source'] ?? '' ),
			(string) ( $row['status'] ?? '' ),
			is_array( $selection ) ? $selection : array(),
			$int( 'total' ),
			$int( 'processed' ),
			$int( 'skipped' ),
			$int( 'failed' ),
			$int( 'last_id' ),
			max( 1, $int( 'batch_size' ) ),
			$int( 'next_allowed_at' ),
			$int( 'consecutive_failures' ),
			$nullable( 'estimate_low_nanos' ),
			$nullable( 'estimate_high_nanos' ),
			$int( 'spent_tokens' ),
			$int( 'spent_nanos' ),
			isset( $row['last_error'] ) && '' !== $row['last_error'] ? (string) $row['last_error'] : null,
			$int( 'user_id' ),
			(string) ( $row['created_at'] ?? '' ),
			(string) ( $row['updated_at'] ?? '' ),
			isset( $row['finished_at'] ) && '' !== $row['finished_at'] ? (string) $row['finished_at'] : null,
			max( 1, min( Pack::MAX_ITEMS, isset( $row['per_request'] ) ? $int( 'per_request' ) : 1 ) ),
		);
	}

	/**
	 * Objects handled so far (classified, skipped or failed).
	 */
	public function handled(): int {
		return $this->processed + $this->skipped + $this->failed;
	}

	/**
	 * Whether the job still holds its Source (running or paused): only one
	 * such job per Source.
	 */
	public function is_active(): bool {
		return in_array( $this->status, array( self::RUNNING, self::PAUSED ), true );
	}

	/**
	 * Whether resume() may restart it.
	 */
	public function is_resumable(): bool {
		return in_array( $this->status, array( self::PAUSED, self::FAILED ), true );
	}
}
