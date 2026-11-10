<?php
/**
 * Queries on WooCommerce orders, in either storage.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\WooCommerce;

use Automattic\WooCommerce\Utilities\OrderUtil;
use SortCapy\Db\MetaMirror;
use SortCapy\Sources\BulkSelection;

/**
 * The few aggregate queries the Orders Source needs that `wc_get_orders()`
 * cannot answer cheaply (keyset pagination, an average). WooCommerce stores
 * orders in its own tables (HPOS, `{prefix}wc_orders`, the default since 8.2)
 * or as `shop_order` posts; each query has both forms, chosen with
 * `OrderUtil::custom_orders_table_usage_is_enabled()` (WooCommerce 11.2.2).
 * Statuses are stored with their `wc-` prefix in both.
 */
final class OrderTables {

	/**
	 * Whether orders live in the HPOS tables.
	 */
	public function hpos(): bool {
		return class_exists( OrderUtil::class ) && OrderUtil::custom_orders_table_usage_is_enabled();
	}

	/**
	 * Average total of the orders created since $since (GMT) with one of the
	 * statuses (without `wc-`), in the store's currency; 0 when there are none.
	 *
	 * @param string[] $statuses Statuses.
	 * @param string   $since    Y-m-d H:i:s, GMT.
	 */
	public function average_total( array $statuses, string $since ): float {
		global $wpdb;
		$in = self::in( $statuses );
		if ( $this->hpos() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- WooCommerce's order table; $in is built with prepare(); cached by the caller.
			$average = $wpdb->get_var( $wpdb->prepare( "SELECT AVG( total_amount ) FROM {$wpdb->prefix}wc_orders WHERE type = 'shop_order' AND date_created_gmt >= %s", $since ) . " AND status {$in}" );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Orders stored as posts; $in is built with prepare(); cached by the caller.
			$average = $wpdb->get_var( $wpdb->prepare( "SELECT AVG( CAST( m.meta_value AS DECIMAL( 26, 8 ) ) ) FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_order_total' WHERE p.post_type = 'shop_order' AND p.post_date_gmt >= %s", $since ) . " AND p.post_status {$in}" );
		}
		return is_numeric( $average ) ? (float) $average : 0.0;
	}

	/**
	 * Identifiers of the selected orders after $after_id, ascending.
	 *
	 * @param string[]      $statuses  Statuses, without `wc-`.
	 * @param BulkSelection $selection Period and "not classified yet".
	 * @param string        $source_id Source identifier.
	 * @param int           $after_id  Last identifier handled.
	 * @param int           $limit     Most identifiers returned.
	 * @return list<int>
	 */
	public function ids( array $statuses, BulkSelection $selection, string $source_id, int $after_id, int $limit ): array {
		global $wpdb;
		$from = $this->from( $statuses, $selection, $source_id );
		$id   = $this->hpos() ? 'o.id' : 'o.ID';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Keyset pagination on a constant column; from() is built with prepare().
		$ids = $wpdb->get_col( "SELECT {$id} " . $from . $wpdb->prepare( " AND {$id} > %d ORDER BY {$id} ASC LIMIT %d", $after_id, max( 1, $limit ) ) );
		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Number of selected orders.
	 *
	 * @param string[]      $statuses  Statuses, without `wc-`.
	 * @param BulkSelection $selection Period and "not classified yet".
	 * @param string        $source_id Source identifier.
	 */
	public function count( array $statuses, BulkSelection $selection, string $source_id ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- from() is built with prepare().
		return (int) $wpdb->get_var( 'SELECT COUNT(*) ' . $this->from( $statuses, $selection, $source_id ) );
	}

	/**
	 * FROM and WHERE of a selection.
	 *
	 * @param string[]      $statuses  Statuses, without `wc-`.
	 * @param BulkSelection $selection Selection.
	 * @param string        $source_id Source identifier.
	 */
	private function from( array $statuses, BulkSelection $selection, string $source_id ): string {
		global $wpdb;
		if ( $this->hpos() ) {
			return "FROM {$wpdb->prefix}wc_orders o WHERE o.type = 'shop_order' AND o.status " . self::in( $statuses )
				. $selection->date_sql( 'o.date_created_gmt' ) . $selection->unclassified_sql( $source_id, MetaMirror::ORDER, 'o.id' );
		}
		return "FROM {$wpdb->posts} o WHERE o.post_type = 'shop_order' AND o.post_status " . self::in( $statuses )
			. $selection->date_sql( 'o.post_date' ) . $selection->unclassified_sql( $source_id, MetaMirror::ORDER, 'o.ID' );
	}

	/**
	 * `IN ( 'wc-…', … )`, prepared.
	 *
	 * @param string[] $statuses Statuses, without `wc-`.
	 */
	private static function in( array $statuses ): string {
		global $wpdb;
		$statuses = array() === $statuses ? array( 'processing' ) : $statuses;
		$prefixed = array_map( static fn ( string $status ): string => 'wc-' . $status, $statuses );
		return (string) $wpdb->prepare( 'IN ( ' . implode( ', ', array_fill( 0, count( $prefixed ), '%s' ) ) . ' )', ...$prefixed );
	}
}
