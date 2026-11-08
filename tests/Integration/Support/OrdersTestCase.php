<?php
/**
 * What the WooCommerce orders tests share.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration\Support;

use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;
use Automattic\WooCommerce\Utilities\OrderUtil;
use SortCapy\Db\DecisionQuery;
use SortCapy\Db\DecisionRepository;
use SortCapy\Db\MetaMirror;
use SortCapy\Sources\Registry;
use SortCapy\Sources\WooCommerce\OrderSignals;
use SortCapy\Sources\WooCommerce\OrdersSource;

require_once __DIR__ . '/SourceTestCase.php';

/**
 * Orders full of personal data, the order storage switch (HPOS or posts),
 * notes, the review queue and the e-mails sent to the customer.
 */
abstract class OrdersTestCase extends SourceTestCase {

	protected const CUSTOMER_EMAIL = 'jeanne.martin@mailinator.com';

	protected \WC_Product $product;

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not installed on the test site.' );
		}
		reset_phpmailer_instance();
		// WooCommerce's mailer adds its e-mail hooks once, when it is built;
		// the test case removes hooks added during a test: build it again.
		( new \ReflectionProperty( \WC_Emails::class, 'instance' ) )->setValue( null, null );
		$this->storage( true );
		self::forget_orders();
		$this->product = new \WC_Product_Simple();
		$this->product->set_name( 'Gift card 100 €' );
		$this->product->set_regular_price( '100' );
		$this->product->save();
		delete_transient( OrderSignals::AVERAGE_CACHE );
	}

	public function tear_down(): void {
		reset_phpmailer_instance();
		$this->storage( true );
		parent::tear_down();
	}

	/**
	 * Both storages.
	 *
	 * @return array<string, array{bool}>
	 */
	public static function storages(): array {
		return array(
			'HPOS'           => array( true ),
			'posts (legacy)' => array( false ),
		);
	}

	/**
	 * An order held by SortCapy.
	 */
	protected function held_order(): \WC_Order {
		$this->enable( 'orders' );
		$order = $this->paid_after_checkout();
		$this->http->respond( 200, FakeHttp::choice_body( 'suspicious', 0.93 ) );
		$this->run_queue( 'orders', $order->get_id() );
		$this->assertSame( 'on-hold', $this->fresh( $order )->get_status() );
		return $this->fresh( $order );
	}

	/**
	 * An order through the checkout, then paid online.
	 */
	protected function paid_after_checkout(): \WC_Order {
		$order = $this->order();
		do_action( 'woocommerce_checkout_order_processed', $order->get_id(), array(), $order );
		$order->payment_complete( 'tx_' . $order->get_id() );
		return $this->fresh( $order );
	}

	/**
	 * A pending order with personal data everywhere.
	 *
	 * @param string $method Payment method.
	 * @param string $title  Its title.
	 */
	protected function order( string $method = 'stripe', string $title = 'Credit card (Stripe)' ): \WC_Order {
		$order = wc_create_order( array( 'created_via' => 'checkout' ) );
		$order->add_product( $this->product, 3 );
		$order->set_billing_first_name( 'Jeanne' );
		$order->set_billing_last_name( 'Martin' );
		$order->set_billing_company( 'Acme Secret SARL' );
		$order->set_billing_email( self::CUSTOMER_EMAIL );
		$order->set_billing_phone( '+33 6 12 34 56 78' );
		$order->set_billing_address_1( '12 rue des Lilas' );
		$order->set_billing_city( 'Lyon' );
		$order->set_billing_postcode( '69001' );
		$order->set_billing_country( 'FR' );
		$order->set_shipping_first_name( 'Paul' );
		$order->set_shipping_address_1( '5 Allen Avenue' );
		$order->set_shipping_city( 'Lagos' );
		$order->set_shipping_country( 'NG' );
		$order->set_customer_ip_address( '198.51.100.23' );
		$order->set_customer_note( 'Please call me at +33 6 12 34 56 78' );
		$order->set_payment_method( $method );
		$order->set_payment_method_title( $title );
		$order->calculate_totals();
		$order->save();
		return $order;
	}

	/**
	 * Switches the order storage.
	 *
	 * @param bool $hpos HPOS tables or posts.
	 */
	protected function storage( bool $hpos ): void {
		if ( ! class_exists( OrderUtil::class ) ) {
			return;
		}
		// Test data lives in one storage only: no synchronisation to wait for.
		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		update_option( 'woocommerce_feature_custom_order_tables_enabled', 'yes' );
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
		update_option( CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION, $hpos ? 'yes' : 'no' );
		$this->assertSame( $hpos, OrderUtil::custom_orders_table_usage_is_enabled() );
	}

	/**
	 * Removes the orders other tests may have left (in this test's
	 * transaction): counts and lists start from none.
	 */
	protected static function forget_orders(): void {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test cleanup of WooCommerce's tables, inside the test's transaction.
		foreach ( array( 'wc_orders', 'wc_orders_meta', 'wc_order_addresses', 'wc_order_operational_data', 'woocommerce_order_items', 'woocommerce_order_itemmeta' ) as $table ) {
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . $table ) ) ) {
				$wpdb->query( "DELETE FROM {$wpdb->prefix}{$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- A constant table name.
			}
		}
		$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE post_type IN ( 'shop_order', 'shop_order_placehold' )" );
		// phpcs:enable
	}

	protected function source(): OrdersSource {
		$source = $this->container_get( Registry::class )->get( 'orders' );
		$this->assertInstanceOf( OrdersSource::class, $source );
		return $source;
	}

	protected function fresh( \WC_Order $order ): \WC_Order {
		$fresh = wc_get_order( $order->get_id() );
		$this->assertInstanceOf( \WC_Order::class, $fresh );
		return $fresh;
	}

	/**
	 * @return array{status: string, label: string, confidence: float|null, decision_id: int, action: string, pending: int}
	 */
	protected function order_mirror( int $order_id ): array {
		return $this->container_get( MetaMirror::class )->read( MetaMirror::ORDER, $order_id );
	}

	protected function notes( int $order_id ): string {
		return implode( "\n", array_map( static fn ( $note ): string => (string) $note->content, wc_get_order_notes( array( 'order_id' => $order_id ) ) ) );
	}

	/**
	 * Orders in SortCapy's review queue.
	 *
	 * @return list<int>
	 */
	protected function queue_ids(): array {
		$result = $this->container_get( DecisionRepository::class )->search( DecisionQuery::queue( 'orders', '', 1, 100 ) );
		return array_map( static fn ( array $row ): int => (int) $row['object_id'], $result['rows'] );
	}

	/**
	 * Sends the e-mails WooCommerce 11 deferred, as its Action Scheduler
	 * action would in a later request: SortCapy's memory of this request is
	 * emptied first, so only what the order itself carries can keep an
	 * e-mail quiet.
	 */
	protected function send_deferred_mails(): void {
		( new \ReflectionProperty( OrdersSource::class, 'silenced' ) )->setValue( $this->source(), array() );
		$queue = \Automattic\WooCommerce\Internal\Email\DeferredEmailQueue::class;
		if ( class_exists( $queue ) ) {
			wc_get_container()->get( $queue )->dispatch();
		}
		$actions = as_get_scheduled_actions(
			array(
				'hook'     => 'woocommerce_send_queued_transactional_email',
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 50,
			)
		);
		foreach ( $actions as $id => $action ) {
			as_unschedule_action( 'woocommerce_send_queued_transactional_email', $action->get_args(), (string) $action->get_group() );
			do_action_ref_array( 'woocommerce_send_queued_transactional_email', array_values( $action->get_args() ) );
			unset( $id );
		}
	}

	/**
	 * E-mails sent to the customer.
	 *
	 * @return list<string>
	 */
	protected function customer_mails(): array {
		$this->send_deferred_mails();
		$subjects = array();
		foreach ( tests_retrieve_phpmailer_instance()->mock_sent as $sent ) {
			foreach ( $sent['to'] as $to ) {
				if ( self::CUSTOMER_EMAIL === $to[0] ) {
					$subjects[] = (string) $sent['subject'];
				}
			}
		}
		return $subjects;
	}
}
