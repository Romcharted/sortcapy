<?php
/**
 * WooCommerce orders Source, in both order storages.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;
use Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer;
use Automattic\WooCommerce\Utilities\OrderUtil;
use SortCapy\Db\DecisionQuery;
use SortCapy\Db\DecisionRepository;
use SortCapy\Db\MetaMirror;
use SortCapy\Sources\BulkSelection;
use SortCapy\Sources\Registry;
use SortCapy\Sources\WooCommerce\OrderSignals;
use SortCapy\Sources\WooCommerce\OrdersSource;
use SortCapy\Tests\Integration\Support\FakeHttp;
use SortCapy\Tests\Integration\Support\SourceTestCase;

require_once __DIR__ . '/Support/SourceTestCase.php';

/**
 * @covers \SortCapy\Sources\WooCommerce\OrdersSource
 * @covers \SortCapy\Sources\WooCommerce\OrderSignals
 * @covers \SortCapy\Sources\WooCommerce\OrderTables
 * @covers \SortCapy\Db\MetaMirror
 */
final class OrdersSourceTest extends SourceTestCase {

	private const CUSTOMER_EMAIL = 'jeanne.martin@mailinator.com';

	/**
	 * Values that must never reach the model.
	 */
	private const PERSONAL = array( 'Jeanne', 'Martin', 'jeanne.martin', 'mailinator', '12 rue des Lilas', 'Lyon', '69001', '+33 6 12 34 56 78', '198.51.100.23', 'Acme Secret', 'Allen Avenue', 'Lagos', 'call me' );

	private \WC_Product $product;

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
	 * @dataProvider storages
	 */
	public function test_a_risky_order_paid_online_is_held_noted_and_queued_for_review( bool $hpos ): void {
		$this->storage( $hpos );
		$this->enable( 'orders' );
		add_filter( 'woocommerce_geolocate_ip', $geo = static fn (): string => 'US' );

		$order = $this->order();
		do_action( 'woocommerce_checkout_order_processed', $order->get_id(), array(), $order );
		remove_filter( 'woocommerce_geolocate_ip', $geo );

		$this->assertCount( 0, $this->http->requests, 'The customer never waits for the model.' );
		$this->assertTrue( $this->is_queued( 'orders', $order->get_id() ) );
		$this->assertGreaterThan( 0, $this->order_mirror( $order->get_id() )['pending'] );

		$order->payment_complete( 'tx_1' );
		$this->assertSame( 'processing', $this->fresh( $order )->get_status() );
		reset_phpmailer_instance();

		$this->http->respond( 200, FakeHttp::choice_body( 'suspicious', 0.93, array( 'normal' => 0.07 ) ) );
		$this->run_queue( 'orders', $order->get_id() );

		$fresh = $this->fresh( $order );
		$this->assertSame( 'on-hold', $fresh->get_status() );
		$this->assertSame( 'processing', $fresh->get_meta( OrdersSource::HELD_FROM ) );
		$this->assertSame( array(), $this->customer_mails(), 'No e-mail to the customer.' );

		$state = $this->sent_state();
		$json  = (string) wp_json_encode( $state, JSON_UNESCAPED_UNICODE );
		foreach ( self::PERSONAL as $personal ) {
			$this->assertStringNotContainsStringIgnoringCase( $personal, $json, "{$personal} is never sent." );
		}
		$this->assertSame( 'disposable', $state['email_domain'] );
		$this->assertSame( 'FR', $state['billing_country'] );
		$this->assertSame( 'NG', $state['shipping_country'] );
		$this->assertSame( 'US', $state['ip_country'] );
		$this->assertFalse( $state['countries_match'] );
		$this->assertFalse( $state['shipping_same_as_billing'] );
		$this->assertTrue( $state['has_customer_note'] );
		$this->assertSame( 3, $state['item_count'] );
		$this->assertSame( 'Gift card 100 €', $state['items'][0]['product'] );
		$this->assertSame( 'guest', $state['customer']['account'] );

		$notes = $this->notes( $order->get_id() );
		$this->assertStringContainsString( 'Suspicious, risk 93%', $notes );
		$this->assertStringContainsString( 'throwaway e-mail domain', $notes );
		$this->assertStringContainsString( 'Put on hold', $notes );

		$mirror = $this->order_mirror( $order->get_id() );
		$this->assertSame( 'suspicious', $mirror['label'] );
		$this->assertSame( OrdersSource::REVIEW, $mirror['action'] );
		$this->assertSame( 0, $mirror['pending'] );
		$this->assertContains( $order->get_id(), $this->queue_ids(), 'Listed on SortCapy > Review.' );
	}

	/**
	 * @dataProvider storages
	 */
	public function test_a_reviewer_who_confirms_the_order_puts_its_status_back_without_customer_email( bool $hpos ): void {
		$this->storage( $hpos );
		$order = $this->held_order();
		reset_phpmailer_instance();

		$this->assertSame( OrdersSource::ACCEPT, $this->source()->apply_review( OrdersSource::ACCEPT, $order->get_id() ) );

		$fresh = $this->fresh( $order );
		$this->assertSame( 'processing', $fresh->get_status() );
		$this->assertSame( '', $fresh->get_meta( OrdersSource::HELD_FROM ) );
		$this->assertStringContainsString( 'a reviewer confirmed this order is legitimate; status put back to Processing', $this->notes( $order->get_id() ) );
		$this->assertSame( array(), $this->customer_mails(), 'SortCapy\'s change sends no "Processing order" e-mail.' );

		// Control: the same change on an order SortCapy never touched sends it.
		$other = $this->paid_after_checkout();
		$other->update_status( 'on-hold' );
		reset_phpmailer_instance();
		$this->fresh( $other )->update_status( 'processing' );
		$this->assertCount( 1, $this->customer_mails() );
	}

	public function test_the_customer_on_hold_email_is_off_only_for_the_order_sortcapy_changed(): void {
		$held  = $this->held_order();
		$other = $this->order();
		$this->assertFalse( apply_filters( 'woocommerce_email_enabled_customer_on_hold_order', true, $held, null ) );
		$this->assertFalse( apply_filters( 'woocommerce_email_enabled_customer_processing_order', true, $held, null ) );
		$this->assertTrue( apply_filters( 'woocommerce_email_enabled_customer_on_hold_order', true, $other, null ) );

		// Sent later by WooCommerce's deferred queue, in another request:
		// only the order's own meta is left.
		( new \ReflectionProperty( OrdersSource::class, 'silenced' ) )->setValue( $this->source(), array() );
		$later = $this->fresh( $held );
		$this->assertFalse( apply_filters( 'woocommerce_email_enabled_customer_on_hold_order', true, $later, null ), 'The on-hold e-mail of SortCapy\'s change.' );
		$this->assertTrue( apply_filters( 'woocommerce_email_enabled_customer_processing_order', true, $later, null ), 'Not a change SortCapy made.' );
		$later->update_meta_data( OrdersSource::QUIET, 'on-hold:' . ( time() - 2 * HOUR_IN_SECONDS ) );
		$this->assertTrue( apply_filters( 'woocommerce_email_enabled_customer_on_hold_order', true, $later, null ), 'An hour later, a new on-hold is someone else\'s.' );
	}

	/**
	 * @dataProvider storages
	 */
	public function test_an_unpaid_risky_order_only_gets_a_note_and_joins_the_queue( bool $hpos ): void {
		$this->storage( $hpos );
		$this->enable( 'orders' );
		$order = $this->order( 'cod', 'Cash on delivery' );
		do_action( 'woocommerce_checkout_order_processed', $order->get_id(), array(), $order );
		$order->update_status( 'processing' );

		$this->http->respond( 200, FakeHttp::choice_body( 'suspicious', 0.95, array( 'normal' => 0.05 ) ) );
		$this->run_queue( 'orders', $order->get_id() );

		$this->assertSame( 'processing', $this->fresh( $order )->get_status() );
		$this->assertStringContainsString( 'Not paid online, so the status is unchanged', $this->notes( $order->get_id() ) );
		$this->assertSame( OrdersSource::REVIEW, $this->order_mirror( $order->get_id() )['action'] );
		$this->assertContains( $order->get_id(), $this->queue_ids() );
	}

	public function test_a_status_changed_by_hand_meanwhile_is_left_alone(): void {
		$this->enable( 'orders' );
		$order = $this->order();
		do_action( 'woocommerce_checkout_order_processed', $order->get_id(), array(), $order );
		$order->payment_complete( 'tx_2' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		$this->fresh( $order )->update_status( 'completed', 'Shipped.' );
		wp_set_current_user( 0 );

		$this->http->respond( 200, FakeHttp::choice_body( 'suspicious', 0.97 ) );
		$this->run_queue( 'orders', $order->get_id() );

		$fresh = $this->fresh( $order );
		$this->assertSame( 'completed', $fresh->get_status() );
		$this->assertSame( '', $fresh->get_meta( OrdersSource::TOUCHED ) );
		$this->assertStringContainsString( 'changed by hand since the checkout', $this->notes( $order->get_id() ) );
		$this->assertContains( $order->get_id(), $this->queue_ids() );
	}

	public function test_a_doubtful_risk_only_notes_and_a_normal_order_gets_its_score(): void {
		$this->enable( 'orders' );
		$doubtful = $this->paid_after_checkout();
		$this->http->respond( 200, FakeHttp::choice_body( 'suspicious', 0.7, array( 'normal' => 0.3 ) ) );
		$this->run_queue( 'orders', $doubtful->get_id() );
		$this->assertSame( 'processing', $this->fresh( $doubtful )->get_status() );
		$this->assertStringContainsString( 'possibly risky', $this->notes( $doubtful->get_id() ) );

		$normal = $this->paid_after_checkout();
		$this->http->respond( 200, FakeHttp::choice_body( 'normal', 0.96, array( 'suspicious' => 0.04 ) ) );
		$this->run_queue( 'orders', $normal->get_id() );
		$this->assertSame( 'processing', $this->fresh( $normal )->get_status() );
		$this->assertStringContainsString( 'SortCapy: Looks normal, risk 4%', $this->notes( $normal->get_id() ) );
		$this->assertNotContains( $normal->get_id(), $this->queue_ids() );
	}

	public function test_an_outage_never_holds_the_order_and_retries(): void {
		$this->enable( 'orders' );
		$order = $this->paid_after_checkout();
		$this->http->respond( 503, '{"error":"unavailable"}' );
		$this->run_queue( 'orders', $order->get_id() );

		$this->assertSame( 'processing', $this->fresh( $order )->get_status() );
		$this->assertGreaterThan( 0, $this->order_mirror( $order->get_id() )['pending'] );
		$this->assertTrue( $this->is_queued( 'orders', $order->get_id() ), 'Retried later.' );
		$this->assertContains( $order->get_id(), $this->container_get( MetaMirror::class )->pending_ids( MetaMirror::ORDER, time() + 1, 10 ) );
	}

	public function test_staff_orders_and_disabled_source_are_not_classified(): void {
		$order = $this->order();
		do_action( 'woocommerce_checkout_order_processed', $order->get_id(), array(), $order );
		$this->assertFalse( $this->is_queued( 'orders', $order->get_id() ), 'Disabled by default.' );

		$this->enable( 'orders' );
		$staff = $this->order();
		$staff->set_customer_id( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		$staff->save();
		do_action( 'woocommerce_store_api_checkout_order_processed', $staff );
		$this->assertFalse( $this->is_queued( 'orders', $staff->get_id() ) );
	}

	/**
	 * @dataProvider storages
	 */
	public function test_bulk_selects_paid_orders_and_never_changes_their_status( bool $hpos ): void {
		$this->storage( $hpos );
		$this->enable( 'orders' );
		$paid = $this->order();
		$paid->payment_complete( 'tx_3' );
		$this->order()->update_status( 'cancelled' );
		$source    = $this->source();
		$selection = new BulkSelection( 'processing', '', '', true );

		$this->assertSame( 1, $source->bulk_count( $selection ) );
		$this->assertSame( array( $paid->get_id() ), $source->bulk_ids( $selection, 0, 10 ) );
		$this->assertSame( array(), $source->bulk_ids( $selection, $paid->get_id(), 10 ) );
		$this->assertSame( 2, $source->recent_count( 30 ) );

		$this->http->respond( 200, FakeHttp::choice_body( 'suspicious', 0.99 ) );
		$item     = $source->load( $paid->get_id() );
		$decision = $this->container_get( \SortCapy\Pipeline\RealtimeGate::class )->decide( $source, $item, \SortCapy\Pipeline\Decision::CONTEXT_BULK );
		$this->assertSame( OrdersSource::REVIEW, $source->apply_bulk( $decision, $item ) );
		$this->assertSame( 'processing', $this->fresh( $paid )->get_status() );
		$this->assertStringContainsString( 'bulk check', $this->notes( $paid->get_id() ) );
	}

	public function test_privacy_finds_the_orders_billed_to_an_address(): void {
		$first  = $this->order();
		$second = $this->order();
		$this->assertSame( array( $first->get_id(), $second->get_id() ), $this->source()->personal_objects( self::CUSTOMER_EMAIL, 1, 10 ) );
		$this->assertSame( array(), $this->source()->personal_objects( 'nobody@example.org', 1, 10 ) );
	}

	/**
	 * An order held by SortCapy.
	 */
	private function held_order(): \WC_Order {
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
	private function paid_after_checkout(): \WC_Order {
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
	private function order( string $method = 'stripe', string $title = 'Credit card (Stripe)' ): \WC_Order {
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
	private function storage( bool $hpos ): void {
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
	private static function forget_orders(): void {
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

	private function source(): OrdersSource {
		$source = $this->container_get( Registry::class )->get( 'orders' );
		$this->assertInstanceOf( OrdersSource::class, $source );
		return $source;
	}

	private function fresh( \WC_Order $order ): \WC_Order {
		$fresh = wc_get_order( $order->get_id() );
		$this->assertInstanceOf( \WC_Order::class, $fresh );
		return $fresh;
	}

	/**
	 * @return array{status: string, label: string, confidence: float|null, decision_id: int, action: string, pending: int}
	 */
	private function order_mirror( int $order_id ): array {
		return $this->container_get( MetaMirror::class )->read( MetaMirror::ORDER, $order_id );
	}

	private function notes( int $order_id ): string {
		return implode( "\n", array_map( static fn ( $note ): string => (string) $note->content, wc_get_order_notes( array( 'order_id' => $order_id ) ) ) );
	}

	/**
	 * Orders in SortCapy's review queue.
	 *
	 * @return list<int>
	 */
	private function queue_ids(): array {
		$result = $this->container_get( DecisionRepository::class )->search( DecisionQuery::queue( 'orders', '', 1, 100 ) );
		return array_map( static fn ( array $row ): int => (int) $row['object_id'], $result['rows'] );
	}

	/**
	 * Sends the e-mails WooCommerce 11 deferred, as its Action Scheduler
	 * action would in a later request: SortCapy's memory of this request is
	 * emptied first, so only what the order itself carries can keep an
	 * e-mail quiet.
	 */
	private function send_deferred_mails(): void {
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
	private function customer_mails(): array {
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
