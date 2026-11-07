<?php
/**
 * What a bulk job classifies: a status, a period, and whether to skip what
 * SortCapy already classified.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources;

use SortCapy\Db\Schema;

/**
 * Selection of a bulk job, sanitised against the statuses its Source offers.
 *
 * Dates are inclusive days (`Y-m-d`), compared with the object's local date
 * column (`post_date`, `comment_date`) or `user_registered` (UTC).
 */
final class BulkSelection {

	/**
	 * Builds a selection.
	 *
	 * @param string $status       One of the Source's bulk statuses.
	 * @param string $after        First day (`Y-m-d`), or '' for no limit.
	 * @param string $before       Last day (`Y-m-d`), or '' for no limit.
	 * @param bool   $unclassified Skip objects SortCapy already classified.
	 */
	public function __construct(
		public readonly string $status,
		public readonly string $after = '',
		public readonly string $before = '',
		public readonly bool $unclassified = true,
	) {
	}

	/**
	 * Sanitises user input: an unknown status becomes the first one offered,
	 * an invalid date is dropped, and swapped dates are put back in order.
	 *
	 * @param array<mixed>          $data     Input (status, after, before, unclassified).
	 * @param array<string, string> $statuses Statuses the Source offers, value => label.
	 */
	public static function from_array( array $data, array $statuses ): self {
		$status = is_string( $data['status'] ?? null ) && isset( $statuses[ $data['status'] ] ) ? $data['status'] : (string) array_key_first( $statuses );
		$after  = self::day( $data['after'] ?? '' );
		$before = self::day( $data['before'] ?? '' );
		if ( '' !== $after && '' !== $before && $after > $before ) {
			$first  = $before;
			$before = $after;
			$after  = $first;
		}
		$unclassified = $data['unclassified'] ?? true;

		return new self( $status, $after, $before, false !== $unclassified && 'false' !== $unclassified && '0' !== $unclassified && 0 !== $unclassified );
	}

	/**
	 * The selection as stored with the job and returned by REST.
	 *
	 * @return array{status: string, after: string, before: string, unclassified: bool}
	 */
	public function to_array(): array {
		return array(
			'status'       => $this->status,
			'after'        => $this->after,
			'before'       => $this->before,
			'unclassified' => $this->unclassified,
		);
	}

	/**
	 * SQL conditions on a date column, each starting with " AND ".
	 *
	 * @param string $column Column name, a constant of the calling Source.
	 */
	public function date_sql( string $column ): string {
		global $wpdb;
		$sql = '';
		if ( '' !== $this->after ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The column is a constant of the calling Source.
			$sql .= $wpdb->prepare( " AND {$column} >= %s", $this->after . ' 00:00:00' );
		}
		if ( '' !== $this->before ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The column is a constant of the calling Source.
			$sql .= $wpdb->prepare( " AND {$column} <= %s", $this->before . ' 23:59:59' );
		}
		return $sql;
	}

	/**
	 * SQL condition that leaves out objects this Source already classified
	 * (a decision that is not an error), or '' when they are kept.
	 *
	 * @param string $source_id   Source identifier.
	 * @param string $object_type comment, post or user.
	 * @param string $id_column   Qualified identifier column, a constant of the calling Source.
	 */
	public function unclassified_sql( string $source_id, string $object_type, string $id_column ): string {
		global $wpdb;
		if ( ! $this->unclassified ) {
			return '';
		}
		$decisions = Schema::decisions_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table name and a constant column.
		return $wpdb->prepare( " AND NOT EXISTS ( SELECT 1 FROM {$decisions} sortcapy_d WHERE sortcapy_d.source = %s AND sortcapy_d.object_type = %s AND sortcapy_d.object_id = {$id_column} AND sortcapy_d.status <> 'error' )", $source_id, $object_type );
	}

	/**
	 * A valid `Y-m-d` day, or ''.
	 *
	 * @param mixed $value Input.
	 */
	private static function day( mixed $value ): string {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts ) ) {
			return '';
		}
		return checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ? $value : '';
	}
}
