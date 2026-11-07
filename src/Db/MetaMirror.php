<?php
/**
 * Latest decision mirrored in object meta.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Db;

use SortCapy\Pipeline\Decision;

/**
 * A denormalised copy of the latest decision on the object itself (comment,
 * post or user meta), so that core list tables can filter with a meta_query
 * and other plugins can read the label without a JOIN. The decisions table
 * stays the source of truth.
 *
 * `_sortcapy_pending` holds the time an item was put on hold because no
 * decision could be made; it is removed once a decision is applied.
 */
final class MetaMirror {

	public const LABEL       = '_sortcapy_label';
	public const CONFIDENCE  = '_sortcapy_confidence';
	public const STATUS      = '_sortcapy_status';
	public const DECISION_ID = '_sortcapy_decision_id';
	public const ACTION      = '_sortcapy_action';
	public const PENDING     = '_sortcapy_pending';
	public const ATTEMPTS    = '_sortcapy_attempts';

	/**
	 * Every key this class writes (used on uninstall).
	 *
	 * @return list<string>
	 */
	public static function keys(): array {
		return array( self::LABEL, self::CONFIDENCE, self::STATUS, self::DECISION_ID, self::ACTION, self::PENDING, self::ATTEMPTS );
	}

	/**
	 * Whether the type has a WordPress meta table (comment, post, user…).
	 * Objects stored elsewhere (Fluent Forms entries, Source API 1.4) are not
	 * mirrored: writes do nothing and read() takes the latest decision row.
	 *
	 * @param string $type Object type.
	 */
	public function supports( string $type ): bool {
		return false !== _get_meta_table( $type );
	}

	/**
	 * Mirrors a decision.
	 *
	 * @param string      $type           Meta type: comment, post, user.
	 * @param int         $object_id      Object identifier.
	 * @param int         $decision_id    Decision row identifier.
	 * @param Decision    $decision       Decision.
	 * @param string|null $applied_action What was applied.
	 */
	public function write( string $type, int $object_id, int $decision_id, Decision $decision, ?string $applied_action ): void {
		if ( ! $this->supports( $type ) ) {
			return;
		}
		update_metadata( $type, $object_id, self::STATUS, $decision->status );
		update_metadata( $type, $object_id, self::DECISION_ID, $decision_id );

		if ( null === $decision->label ) {
			delete_metadata( $type, $object_id, self::LABEL );
			delete_metadata( $type, $object_id, self::CONFIDENCE );
		} else {
			update_metadata( $type, $object_id, self::LABEL, $decision->label );
			update_metadata( $type, $object_id, self::CONFIDENCE, (string) round( (float) $decision->confidence, 4 ) );
		}

		if ( null === $applied_action ) {
			delete_metadata( $type, $object_id, self::ACTION );
		} else {
			update_metadata( $type, $object_id, self::ACTION, $applied_action );
		}
	}

	/**
	 * Mirrors a reviewer's choice: the label becomes the human's, the status
	 * `confirmed` or `corrected`; the model's confidence and the decision
	 * identifier are kept.
	 *
	 * @param string      $type      Meta type.
	 * @param int         $object_id Object identifier.
	 * @param string      $label     Category chosen by the reviewer.
	 * @param string      $status    confirmed or corrected.
	 * @param string|null $applied   Action applied, if any.
	 */
	public function write_review( string $type, int $object_id, string $label, string $status, ?string $applied ): void {
		if ( ! $this->supports( $type ) ) {
			return;
		}
		update_metadata( $type, $object_id, self::LABEL, $label );
		update_metadata( $type, $object_id, self::STATUS, $status );
		if ( null !== $applied ) {
			update_metadata( $type, $object_id, self::ACTION, $applied );
		}
	}

	/**
	 * The mirrored decision of an object.
	 *
	 * @param string $type      Meta type.
	 * @param int    $object_id Object identifier.
	 * @return array{status: string, label: string, confidence: float|null, decision_id: int, action: string, pending: int}
	 */
	public function read( string $type, int $object_id ): array {
		if ( ! $this->supports( $type ) ) {
			return self::latest_row( $type, $object_id );
		}
		$confidence = get_metadata( $type, $object_id, self::CONFIDENCE, true );
		return array(
			'status'      => (string) get_metadata( $type, $object_id, self::STATUS, true ),
			'label'       => (string) get_metadata( $type, $object_id, self::LABEL, true ),
			'confidence'  => is_numeric( $confidence ) ? (float) $confidence : null,
			'decision_id' => (int) get_metadata( $type, $object_id, self::DECISION_ID, true ),
			'action'      => (string) get_metadata( $type, $object_id, self::ACTION, true ),
			'pending'     => $this->pending_since( $type, $object_id ),
		);
	}

	/**
	 * Marks an object as waiting for a decision (keeps the first time).
	 *
	 * @param string $type      Meta type.
	 * @param int    $object_id Object identifier.
	 * @param int    $time      Unix time.
	 */
	public function mark_pending( string $type, int $object_id, int $time ): void {
		if ( ! $this->supports( $type ) ) {
			return;
		}
		if ( 0 === $this->pending_since( $type, $object_id ) ) {
			update_metadata( $type, $object_id, self::PENDING, $time );
		}
	}

	/**
	 * When the object was put on hold, 0 if it is not waiting.
	 *
	 * @param string $type      Meta type.
	 * @param int    $object_id Object identifier.
	 */
	public function pending_since( string $type, int $object_id ): int {
		if ( ! $this->supports( $type ) ) {
			return 0;
		}
		$value = get_metadata( $type, $object_id, self::PENDING, true );
		return is_numeric( $value ) ? (int) $value : 0;
	}

	/**
	 * Clears the waiting state and the attempt counter.
	 *
	 * @param string $type      Meta type.
	 * @param int    $object_id Object identifier.
	 */
	public function clear_pending( string $type, int $object_id ): void {
		if ( ! $this->supports( $type ) ) {
			return;
		}
		delete_metadata( $type, $object_id, self::PENDING );
		delete_metadata( $type, $object_id, self::ATTEMPTS );
	}

	/**
	 * Removes the whole mirror of an object (privacy eraser).
	 *
	 * @param string $type      Meta type.
	 * @param int    $object_id Object identifier.
	 * @return int Keys removed.
	 */
	public function forget( string $type, int $object_id ): int {
		if ( ! $this->supports( $type ) ) {
			return 0;
		}
		$removed = 0;
		foreach ( self::keys() as $key ) {
			$removed += delete_metadata( $type, $object_id, $key ) ? 1 : 0;
		}
		return $removed;
	}

	/**
	 * Increments and returns the number of failed classification attempts.
	 *
	 * @param string $type      Meta type.
	 * @param int    $object_id Object identifier.
	 */
	public function add_attempt( string $type, int $object_id ): int {
		if ( ! $this->supports( $type ) ) {
			return 1;
		}
		$attempts = (int) get_metadata( $type, $object_id, self::ATTEMPTS, true ) + 1;
		update_metadata( $type, $object_id, self::ATTEMPTS, $attempts );
		return $attempts;
	}

	/**
	 * Objects waiting for a decision since before $before, oldest first.
	 *
	 * @param string $type   Meta type.
	 * @param int    $before Unix time.
	 * @param int    $limit  Maximum number of identifiers.
	 * @return list<int>
	 */
	public function pending_ids( string $type, int $before, int $limit ): array {
		// A handful of rows at most (items held during an outage).
		// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		$query = array(
			'meta_key'     => self::PENDING,
			'meta_value'   => (string) $before,
			'meta_compare' => '<',
			'meta_type'    => 'UNSIGNED',
			'orderby'      => 'meta_value_num',
			'order'        => 'ASC',
			'fields'       => 'ids',
		);
		// phpcs:enable

		$ids = match ( $type ) {
			'comment' => get_comments(
				$query + array(
					'number' => $limit,
					'status' => 'all',
				)
			),
			'post'    => get_posts(
				$query + array(
					'numberposts' => $limit,
					'post_type'   => 'any',
					'post_status' => 'any',
				)
			),
			'user'    => get_users( $query + array( 'number' => $limit ) ),
			default   => array(),
		};

		return is_array( $ids ) ? array_values( array_map( 'intval', $ids ) ) : array();
	}

	/**
	 * The mirror of an object without a meta table: its latest decision row.
	 *
	 * @param string $type      Object type.
	 * @param int    $object_id Object identifier.
	 * @return array{status: string, label: string, confidence: float|null, decision_id: int, action: string, pending: int}
	 */
	private static function latest_row( string $type, int $object_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin table, one row by index.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, label, confidence, status, applied_action FROM {$wpdb->prefix}sortcapy_decisions WHERE object_type = %s AND object_id = %d ORDER BY id DESC LIMIT 1", $type, $object_id ), ARRAY_A );
		$row = is_array( $row ) ? $row : array();
		return array(
			'status'      => is_string( $row['status'] ?? null ) ? $row['status'] : '',
			'label'       => is_string( $row['label'] ?? null ) ? $row['label'] : '',
			'confidence'  => is_numeric( $row['confidence'] ?? null ) ? (float) $row['confidence'] : null,
			'decision_id' => is_numeric( $row['id'] ?? null ) ? (int) $row['id'] : 0,
			'action'      => is_string( $row['applied_action'] ?? null ) ? $row['applied_action'] : '',
			'pending'     => 0,
		);
	}
}
