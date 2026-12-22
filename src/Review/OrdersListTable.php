<?php
/**
 * SortCapy on the list of WooCommerce orders.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Review;

use SortCapy\Db\MetaMirror;
use SortCapy\Sources\WooCommerce\OrdersSource;
use WC_Order;

/**
 * The SortCapy column (category, confidence, status) on the list of orders,
 * in both storages (checked in WooCommerce 11.2.2):
 *
 * - HPOS (`admin.php?page=wc-orders`): `woocommerce_shop_order_list_table_columns`
 *   (src/Internal/Admin/Orders/ListTable.php l. 1039) and
 *   `woocommerce_shop_order_list_table_custom_column` (l. 195, with the order);
 * - orders stored as posts (`edit.php?post_type=shop_order`):
 *   `manage_edit-shop_order_columns` and `manage_shop_order_posts_custom_column`.
 *
 * Only the column: the orders list is WooCommerce's own table, with its own
 * filters and bulk actions; risky orders are reviewed on SortCapy > To review.
 */
final class OrdersListTable extends ListTable {

	/**
	 * Query argument of the order label filter (Source API 1.8).
	 */
	public const FILTER_FLAG = 'sortcapy_flag';

	/**
	 * Object type.
	 */
	public function object_type(): string {
		return MetaMirror::ORDER;
	}

	/**
	 * Screen identifier (HPOS).
	 */
	public function screen_id(): string {
		return 'woocommerce_page_wc-orders';
	}

	/**
	 * No bulk action of SortCapy here.
	 */
	protected function bulk_nonce_action(): string {
		return 'bulk-orders';
	}

	/**
	 * The column only.
	 */
	public function register(): void {
		$this->register_table_hooks();
	}

	/**
	 * Column and cell, on both lists.
	 */
	protected function register_table_hooks(): void {
		add_filter( 'woocommerce_shop_order_list_table_columns', fn ( $columns ) => $this->add_column( $columns, 'wc_actions' ) );
		add_filter( 'manage_edit-shop_order_columns', fn ( $columns ) => $this->add_column( $columns, 'wc_actions' ) );
		$render = function ( $column, $order ): void {
			$id = $order instanceof WC_Order ? $order->get_id() : ( is_numeric( $order ) ? (int) $order : 0 );
			if ( self::COLUMN === $column && $id > 0 && $this->visible() ) {
				echo $this->cell( $id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in cell().
			}
		};
		add_action( 'woocommerce_shop_order_list_table_custom_column', $render, 10, 2 );
		add_action( 'manage_shop_order_posts_custom_column', $render, 10, 2 );

		// The label filter (Source API 1.8): HPOS, then orders stored as posts.
		add_action(
			'woocommerce_order_list_table_restrict_manage_orders',
			function ( $order_type = '', $which = 'top' ): void {
				if ( 'shop_order' === $order_type && 'top' === $which ) {
					$this->flag_filter();
				}
			},
			10,
			2
		);
		add_filter( 'woocommerce_order_list_table_prepare_items_query_args', array( $this, 'hpos_query' ) );
		add_action(
			'restrict_manage_posts',
			function ( $post_type = '', $which = 'top' ): void {
				if ( 'shop_order' === $post_type && 'top' === $which ) {
					$this->flag_filter();
				}
			},
			10,
			2
		);
		add_action( 'pre_get_posts', array( $this, 'posts_query' ) );
	}

	/**
	 * The labels of an order, under its status.
	 *
	 * @param int $object_id Order identifier.
	 */
	protected function extra( int $object_id ): string {
		$order = wc_get_order( $object_id );
		if ( ! $order instanceof WC_Order ) {
			return '';
		}
		$found = json_decode( (string) $order->get_meta( OrdersSource::FLAGS, true, 'edit' ), true );
		if ( ! is_array( $found ) || array() === $found ) {
			return '';
		}
		$names = $this->flag_names();
		$html  = '';
		foreach ( array_keys( $found ) as $id ) {
			// A label deleted since keeps its identifier.
			$html .= '<span class="sortcapy-flag">' . esc_html( $names[ (string) $id ] ?? (string) $id ) . '</span> ';
		}
		return '<div class="sortcapy-flags">' . trim( $html ) . '</div>';
	}

	/**
	 * Prints the label filter: the labels defined now (one deleted since is
	 * no longer offered, though its orders keep it).
	 */
	public function flag_filter(): void {
		$names = $this->flag_names();
		if ( ! $this->visible() || array() === $names ) {
			return;
		}
		$current = self::requested( self::FILTER_FLAG );
		printf( '<label class="screen-reader-text" for="%1$s">%2$s</label><select name="%1$s" id="%1$s">', esc_attr( self::FILTER_FLAG ), esc_html__( 'Filter by order label', 'sortcapy' ) );
		printf( '<option value="">%s</option>', esc_html__( 'All order labels', 'sortcapy' ) );
		foreach ( $names as $id => $name ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $id ), selected( $current, $id, false ), esc_html( $name ) );
		}
		echo '</select>';
	}

	/**
	 * HPOS list: orders with the requested label.
	 *
	 * @param mixed $args wc_get_orders() arguments.
	 * @return mixed
	 */
	public function hpos_query( mixed $args ): mixed {
		$clause = $this->flag_clause();
		if ( ! is_array( $args ) || null === $clause ) {
			return $args;
		}
		$existing           = is_array( $args['meta_query'] ?? null ) ? $args['meta_query'] : array();
		$args['meta_query'] = array_merge( array( 'relation' => 'AND' ), array() === $existing ? array() : array( $existing ), array( $clause ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Filter chosen by the reviewer.
		return $args;
	}

	/**
	 * Orders stored as posts: the main query of edit.php?post_type=shop_order.
	 *
	 * @param mixed $query Query.
	 */
	public function posts_query( mixed $query ): void {
		$clause = $this->flag_clause();
		if ( null === $clause || ! $query instanceof \WP_Query || ! $query->is_main_query() || ! is_admin() || 'shop_order' !== $query->get( 'post_type' ) ) {
			return;
		}
		$existing = $query->get( 'meta_query' );
		$query->set( 'meta_query', array_merge( array( 'relation' => 'AND' ), is_array( $existing ) && array() !== $existing ? array( $existing ) : array(), array( $clause ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Filter chosen by the reviewer.
	}

	/**
	 * The meta clause of the requested label, null when none is requested.
	 *
	 * @return array{key: string, value: string}|null
	 */
	public function flag_clause(): ?array {
		$id = self::requested( self::FILTER_FLAG );
		if ( '' === $id || ! $this->visible() || ! isset( $this->flag_names()[ $id ] ) ) {
			return null;
		}
		return array(
			'key'   => OrdersSource::FLAG,
			'value' => $id,
		);
	}

	/**
	 * The labels defined now: id => name.
	 *
	 * @return array<string, string>
	 */
	private function flag_names(): array {
		$source = $this->registry->get( 'orders' );
		if ( null === $source || ! $this->registry->is_available( $source ) ) {
			return array();
		}
		$names = array();
		foreach ( $this->settings->get( $source )->flags as $flag ) {
			$names[ $flag->id ] = $flag->label;
		}
		return $names;
	}
}
