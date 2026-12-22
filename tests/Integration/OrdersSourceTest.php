<?php
/**
 * WooCommerce orders Source, in both order storages.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Db\MetaMirror;
use SortCapy\Sources\BulkSelection;
use SortCapy\Sources\WooCommerce\OrderSignals;
use SortCapy\Sources\WooCommerce\OrdersSource;
use SortCapy\Tests\Integration\Support\FakeHttp;
use SortCapy\Tests\Integration\Support\OrdersTestCase;

require_once __DIR__ . '/Support/OrdersTestCase.php';

/**
 * @covers \SortCapy\Sources\WooCommerce\OrdersSource
 * @covers \SortCapy\Sources\WooCommerce\OrderSignals
 * @covers \SortCapy\Sources\WooCommerce\OrderTables
 * @covers \SortCapy\Db\MetaMirror
 */
final class OrdersSourceTest extends OrdersTestCase {

	/**
	 * Values that must never reach the model.
	 */
	private const PERSONAL = array( 'Jeanne', 'Martin', 'jeanne.martin', 'mailinator', '12 rue des Lilas', 'Lyon', '69001', '+33 6 12 34 56 78', '198.51.100.23', 'Acme Secret', 'Allen Avenue', 'Lagos', 'call me' );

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
		$this->assertContains( $order->get_id(), $this->queue_ids(), 'Listed on SortCapy > To review.' );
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

	/**
	 * @dataProvider storages
	 */
	public function test_order_counts_leave_the_order_itself_out( bool $hpos ): void {
		$this->storage( $hpos );
		$this->paid_after_checkout();
		$this->paid_after_checkout();
		$order = $this->paid_after_checkout();

		$state = $this->container_get( OrderSignals::class )->state( $order );

		$this->assertSame( 2, $state['customer']['previous_paid_orders'], 'The two earlier paid orders, not this one.' );
		$this->assertSame( 2, $state['orders_same_ip_24h'] );
		$this->assertSame( 0, $state['failed_orders_same_customer_24h'] );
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
}
