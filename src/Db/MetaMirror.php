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
	 * Object type of WooCommerce orders (Orders Source, lot 13).
	 */
	public const ORDER = 'shop_order';

	/**
	 * Every key this class writes (used on uninstall).
	 *
	 * @return list<string>
	 */
	public static function keys(): array {
		return array( self::LABEL, self::CONFIDENCE, self::STATUS, self::DECISION_ID, self::ACTION, self::PENDING, self::ATTEMPTS );
	}

	/**
	 * Whether the type has a WordPress meta table (comment, post, user…) or
	 * is a WooCommerce order (lot 13), whose meta lives in the order tables
	 * (HPOS) or in post meta, depending on the store. Objects stored
	 * elsewhere (Fluent Forms entries, Source API 1.4) are not mirrored:
	 * writes do nothing and read() takes the latest decision row.
	 *
	 * @param string $type Object type.
	 */
	public function supports( string $type ): bool {
		if ( self::ORDER === $type ) {
			return function_exists( 'wc_get_order' );
		}
		return false !== _get_meta_table( $type );
	}

	/**
	 * One mirror value.
	 *
	 * @param string $type      Object type.
	 * @param int    $object_id Object identifier.
	 * @param string $key       Meta key.
	 * @param bool   $single    Always true: one value.
	 */
	private function get( string $type, int $object_id, string $key, bool $single ): mixed {
		if ( self::ORDER !== $type ) {
			return self::with_key_column( $type, static fn () => get_metadata( $type, $object_id, $key, $single ) );
		}
		$order = self::order( $object_id );
		return null === $order ? '' : $order->get_meta( $key, true, 'edit' );
	}

	/**
	 * Writes one mirror value. An order saves its meta only, so that no
	 * order hook (status, e-mails, sync) runs because of SortCapy.
	 *
	 * @param string $type      Object type.
	 * @param int    $object_id Object identifier.
	 * @param string $key       Meta key.
	 * @param mixed  $value     Value.
	 */
	private function update( string $type, int $object_id, string $key, mixed $value ): void {
		if ( self::ORDER !== $type ) {
			self::with_key_column( $type, static fn () => update_metadata( $type, $object_id, $key, $value ) );
			return;
		}
		$order = self::order( $object_id );
		if ( null !== $order ) {
			$order->update_meta_data( $key, $value );
			$order->save_meta_data();
		}
	}

	/**
	 * Removes one mirror value.
	 *
	 * @param string $type      Object type.
	 * @param int    $object_id Object identifier.
	 * @param string $key       Meta key.
	 */
	private function delete( string $type, int $object_id, string $key ): bool {
		if ( self::ORDER !== $type ) {
			return (bool) self::with_key_column( $type, static fn () => delete_metadata( $type, $object_id, $key ) );
		}
		$order = self::order( $object_id );
		if ( null === $order || '' === $order->get_meta( $key, true, 'edit' ) ) {
			return false;
		}
		$order->delete_meta_data( $key );
		$order->save_meta_data();
		return true;
	}

	/**
	 * Runs a metadata API call. WordPress' meta functions name the key column
	 * of every meta table but the users' one `meta_id`; BuddyPress' tables
	 * (`activity`, Source API 1.9) call it `id`, and BuddyPress rewrites its
	 * own queries the same way (`bp_filter_metaid_column_name()`). For such a
	 * table, the queries of the call get `id` instead.
	 *
	 * @param string   $type Meta type.
	 * @param callable $call Metadata API call.
	 * @return mixed What the call returns.
	 */
	private static function with_key_column( string $type, callable $call ): mixed {
		if ( ! self::key_column_is_id( $type ) ) {
			return $call();
		}
		$rename = array( self::class, 'rename_key_column' );
		add_filter( 'query', $rename );
		try {
			return $call();
		} finally {
			remove_filter( 'query', $rename );
		}
	}

	/**
	 * Whether the meta table of a type has an `id` key column instead of
	 * `meta_id` (checked once per request).
	 *
	 * @param string $type Meta type.
	 */
	private static function key_column_is_id( string $type ): bool {
		static $known = array();
		if ( in_array( $type, array( 'post', 'comment', 'term', 'user', 'site', 'blog' ), true ) ) {
			return false;
		}
		if ( ! array_key_exists( $type, $known ) ) {
			global $wpdb;
			$table          = _get_meta_table( $type );
			$columns        = false === $table ? array() : $wpdb->get_col( "SHOW COLUMNS FROM {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from the meta API; once per request.
			$known[ $type ] = ! in_array( 'meta_id', $columns, true ) && in_array( 'id', $columns, true );
		}
		return $known[ $type ];
	}

	/**
	 * Renames `meta_id` to `id` in a query, outside quoted values.
	 *
	 * @param mixed $query SQL query (filter value).
	 * @return mixed
	 */
	public static function rename_key_column( mixed $query ): mixed {
		if ( ! is_string( $query ) ) {
			return $query;
		}
		$parts = preg_split( "/('[^'\\\\]*(?:\\\\.[^'\\\\]*)*')/s", $query, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( false === $parts ) {
			return $query;
		}
		foreach ( $parts as $index => $part ) {
			if ( 0 === $index % 2 ) {
				$parts[ $index ] = str_replace( 'meta_id', 'id', $part );
			}
		}
		return implode( '', $parts );
	}

	/**
	 * Whether WooCommerce keeps its orders in its own tables (HPOS).
	 */
	private static function hpos(): bool {
		return function_exists( 'wc_get_orders' ) && class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	/**
	 * A WooCommerce order (not a refund).
	 *
	 * @param int $order_id Order identifier.
	 */
	private static function order( int $order_id ): ?\WC_Order {
		$order = $order_id > 0 && function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
		return $order instanceof \WC_Order ? $order : null;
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
		$this->update( $type, $object_id, self::STATUS, $decision->status );
		$this->update( $type, $object_id, self::DECISION_ID, $decision_id );

		if ( null === $decision->label ) {
			$this->delete( $type, $object_id, self::LABEL );
			$this->delete( $type, $object_id, self::CONFIDENCE );
		} else {
			$this->update( $type, $object_id, self::LABEL, $decision->label );
			$this->update( $type, $object_id, self::CONFIDENCE, (string) round( (float) $decision->confidence, 4 ) );
		}

		if ( null === $applied_action ) {
			$this->delete( $type, $object_id, self::ACTION );
		} else {
			$this->update( $type, $object_id, self::ACTION, $applied_action );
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
		$this->update( $type, $object_id, self::LABEL, $label );
		$this->update( $type, $object_id, self::STATUS, $status );
		if ( null !== $applied ) {
			$this->update( $type, $object_id, self::ACTION, $applied );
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
		$confidence = $this->get( $type, $object_id, self::CONFIDENCE, true );
		return array(
			'status'      => (string) $this->get( $type, $object_id, self::STATUS, true ),
			'label'       => (string) $this->get( $type, $object_id, self::LABEL, true ),
			'confidence'  => is_numeric( $confidence ) ? (float) $confidence : null,
			'decision_id' => (int) $this->get( $type, $object_id, self::DECISION_ID, true ),
			'action'      => (string) $this->get( $type, $object_id, self::ACTION, true ),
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
			$this->update( $type, $object_id, self::PENDING, $time );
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
		$value = $this->get( $type, $object_id, self::PENDING, true );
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
		$this->delete( $type, $object_id, self::PENDING );
		$this->delete( $type, $object_id, self::ATTEMPTS );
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
			$removed += $this->delete( $type, $object_id, $key ) ? 1 : 0;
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
		$attempts = (int) $this->get( $type, $object_id, self::ATTEMPTS, true ) + 1;
		$this->update( $type, $object_id, self::ATTEMPTS, $attempts );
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
			// Orders: wc_get_orders() reads meta_query in the HPOS tables only.
			self::ORDER => self::hpos() ? wc_get_orders(
				array(
					'type'       => 'shop_order',
					'status'     => 'any',
					'limit'      => $limit,
					'return'     => 'ids',
					'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- A handful of rows at most.
						array(
							'key'     => self::PENDING,
							'value'   => (string) $before,
							'compare' => '<',
							'type'    => 'UNSIGNED',
						),
					),
				)
			) : get_posts(
				$query + array(
					'numberposts' => $limit,
					'post_type'   => 'shop_order',
					'post_status' => 'any',
				)
			),
			// Source API 1.9: a meta table a plugin registered (BuddyPress
			// activities, `activity` in $wpdb->activitymeta).
			default   => self::pending_in_meta_table( $type, $before, $limit ),
		};//end match

		return is_array( $ids ) ? array_values( array_map( 'intval', $ids ) ) : array();
	}

	/**
	 * Objects waiting for a decision in another meta table that follows the
	 * WordPress layout (`{$type}_id`, `meta_key`, `meta_value`), oldest first.
	 * Empty for a type without a meta table.
	 *
	 * @param string $type   Meta type.
	 * @param int    $before Unix time.
	 * @param int    $limit  Maximum number of identifiers.
	 * @return list<int>
	 */
	private static function pending_in_meta_table( string $type, int $before, int $limit ): array {
		global $wpdb;
		$table = _get_meta_table( $type );
		if ( false === $table ) {
			return array();
		}
		$column = sanitize_key( $type . '_id' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table and column names come from the meta API; a handful of rows at most.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT {$column} FROM {$table} WHERE meta_key = %s AND CAST( meta_value AS UNSIGNED ) < %d ORDER BY CAST( meta_value AS UNSIGNED ) ASC LIMIT %d", self::PENDING, $before, max( 1, $limit ) ) );
		return array_values( array_map( 'intval', $ids ) );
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
