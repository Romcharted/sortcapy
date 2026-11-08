<?php
/**
 * SortCapy on the list of WooCommerce orders.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Review;

use SortCapy\Db\MetaMirror;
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
 * filters and bulk actions; risky orders are reviewed on SortCapy > Review.
 */
final class OrdersListTable extends ListTable {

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
	}
}
