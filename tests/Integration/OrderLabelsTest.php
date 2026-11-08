<?php
/**
 * Order labels (Source API 1.8), in both order storages.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Capabilities;
use SortCapy\Db\MetaMirror;
use SortCapy\Pipeline\Decision;
use SortCapy\Pipeline\RealtimeGate;
use SortCapy\Plugin;
use SortCapy\Review\OrdersListTable;
use SortCapy\Sources\Forms\Webhook;
use SortCapy\Sources\WooCommerce\OrdersSource;
use SortCapy\Tests\Integration\Support\FakeHttp;
use SortCapy\Tests\Integration\Support\OrdersTestCase;

require_once __DIR__ . '/Support/OrdersTestCase.php';

/**
 * @covers \SortCapy\Sources\WooCommerce\OrdersSource
 * @covers \SortCapy\Sources\WooCommerce\OrderSignals::masked_note
 * @covers \SortCapy\Sources\Source::flags
 * @covers \SortCapy\Review\OrdersListTable
 * @covers \SortCapy\Rest\SourcesController
 */
final class OrderLabelsTest extends OrdersTestCase {

	private const SHOP = 'shop@example.com';

	private const HOOK = 'https://hooks.example.com/orders';

	/**
	 * A gift (note and e-mail), urgent (webhook and hold), business (note,
	 * high threshold).
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function flags(): array {
		return array(
			array(
				'id'          => 'gift',
				'label'       => 'Gift',
				'description' => 'The customer says the order is a gift.',
				'threshold'   => 0.85,
				'actions'     => array( 'note', 'email' ),
				'options'     => array( 'notify_to' => self::SHOP ),
			),
			array(
				'id'          => 'urgent',
				'label'       => 'Urgent',
				'description' => 'The customer asks for fast delivery.',
				'threshold'   => 0.8,
				'actions'     => array( 'note', 'webhook', 'hold' ),
				'options'     => array( 'webhook' => self::HOOK ),
			),
			array(
				'id'          => 'business',
				'label'       => 'Business customer',
				'description' => 'The order is placed for a company.',
				'threshold'   => 0.9,
				'actions'     => array( 'note' ),
			),
		);
	}

	/**
	 * A model answer: the fraud category and every label (the model answers
	 * every question; a label not given here gets a clear "no").
	 *
	 * @param string               $category   Category.
	 * @param float                $confidence Its confidence.
	 * @param array<string, float> $labels     Probability of "yes" per label.
	 */
	private static function body( string $category, float $confidence, array $labels ): string {
		$body = json_decode( FakeHttp::choice_body( $category, $confidence ), true );
		foreach ( array_column( self::flags(), 'id' ) as $id ) {
			$labels += array( $id => 0.05 );
		}
		foreach ( $labels as $id => $probability ) {
			$body['answers'][ 'flag_' . $id ] = array(
				'type' => 'noul',
				'noul' => $probability,
			);
		}
		return (string) wp_json_encode( $body );
	}

	public function set_up(): void {
		parent::set_up();
		// The test site's default sender (wordpress@localhost) is not a valid address.
		add_filter( 'wp_mail_from', static fn (): string => 'shop-robot@example.org' );
		get_role( 'administrator' )->add_cap( Capabilities::MANAGE );
		get_role( 'administrator' )->add_cap( Capabilities::REVIEW );
	}

	private function enable_labels(): void {
		$this->enable( 'orders', array( 'flags' => self::flags() ) );
	}

	/**
	 * A paid order whose customer wrote a note full of personal data.
	 */
	private function gift_order(): \WC_Order {
		$order = $this->order();
		$order->set_customer_note( 'Hello, Jeanne here: it is a gift for Paul, please hurry. Ship to 12 rue des Lilas or call +33 6 12 34 56 78, jeanne.martin@mailinator.com.' );
		$order->save();
		do_action( 'woocommerce_checkout_order_processed', $order->get_id(), array(), $order );
		$order->payment_complete( 'tx_' . $order->get_id() );
		return $this->fresh( $order );
	}

	/**
	 * Labels stored on an order.
	 *
	 * @return list<string>
	 */
	private function stored_labels( int $order_id ): array {
		$labels = array();
		foreach ( $this->fresh( wc_get_order( $order_id ) )->get_meta( OrdersSource::FLAG, false, 'edit' ) as $meta ) {
			$labels[] = (string) $meta->value;
		}
		sort( $labels );
		return $labels;
	}

	/**
	 * Mails sent to the shop.
	 *
	 * @return list<string> Subjects.
	 */
	private function shop_mails(): array {
		$subjects = array();
		foreach ( tests_retrieve_phpmailer_instance()->mock_sent as $sent ) {
			foreach ( $sent['to'] as $to ) {
				if ( self::SHOP === $to[0] ) {
					$subjects[] = (string) $sent['subject'];
				}
			}
		}
		return $subjects;
	}

	/**
	 * Queued label webhooks.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function webhooks(): array {
		$jobs = array();
		foreach ( as_get_scheduled_actions(
			array(
				'hook'     => Webhook::HOOK,
				'group'    => Plugin::ACTION_GROUP,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 20,
			)
		) as $action ) {
			$jobs[] = $action->get_args()[0];
		}
		return $jobs;
	}

	/**
	 * @dataProvider storages
	 */
	public function test_labels_are_asked_with_the_fraud_risk_and_act_once_each( bool $hpos ): void {
		$this->storage( $hpos );
		$this->enable_labels();
		$order = $this->gift_order();

		$this->http->respond(
			200,
			self::body(
				'normal',
				0.95,
				array(
					'gift'     => 0.93,
					'urgent'   => 0.3,
					'business' => 0.89,
				)
			)
		);
		$this->run_queue( 'orders', $order->get_id() );

		$sent = $this->http->sent_body();
		$this->assertSame( array( 'category', 'flag_gift', 'flag_urgent', 'flag_business' ), array_keys( $sent['questions'] ), 'One request, one state.' );
		$this->assertSame( 'noul', $sent['questions']['flag_gift']['type'] );
		$note = (string) $sent['state']['customer_note'];
		$this->assertStringContainsString( 'it is a gift for [provided], please hurry', $note );
		foreach ( array( 'Jeanne', 'Paul', 'Lilas', '+33', 'mailinator' ) as $personal ) {
			$this->assertStringNotContainsStringIgnoringCase( $personal, $note );
		}

		$this->assertSame( array( 'gift' ), $this->stored_labels( $order->get_id() ), 'Business is below its own threshold.' );
		$this->assertStringContainsString( 'SortCapy labels: Gift (93 %).', $this->notes( $order->get_id() ) );
		$this->assertSame( array( '[Gift] Order #' . $order->get_order_number() . ' on ' . get_bloginfo( 'name' ) ), $this->shop_mails() );
		foreach ( tests_retrieve_phpmailer_instance()->mock_sent as $mail ) {
			if ( self::SHOP === $mail['to'][0][0] ) {
				$this->assertStringContainsString( 'it is a gift for [provided]', (string) $mail['body'] );
				$this->assertStringNotContainsString( 'Jeanne', (string) $mail['body'] );
			}
		}
		$this->assertSame( 'processing', $this->fresh( $order )->get_status() );
		$this->assertSame( array(), $this->webhooks(), 'Urgent was not set.' );
	}

	public function test_a_new_classification_replaces_the_labels_but_never_acts_twice(): void {
		$this->enable_labels();
		$order = $this->gift_order();
		$this->http->respond(
			200,
			self::body(
				'normal',
				0.95,
				array(
					'gift'   => 0.93,
					'urgent' => 0.85,
				)
			)
		);
		$this->run_queue( 'orders', $order->get_id() );
		$this->assertCount( 1, $this->shop_mails() );
		$this->assertCount( 1, $this->webhooks() );
		$webhook = $this->webhooks()[0];
		$this->assertSame( self::HOOK, $webhook['url'] );
		$this->assertSame( Webhook::ORDER_EVENT, $webhook['payload']['event'] );
		$this->assertSame(
			array(
				'id'    => 'urgent',
				'label' => 'Urgent',
			),
			$webhook['payload']['label']
		);
		$this->assertSame( array( 'gift', 'urgent' ), $webhook['payload']['labels'] );
		$this->assertStringNotContainsString( 'Jeanne', (string) wp_json_encode( $webhook ) );

		// "Reclassify": the same labels again, then urgent alone.
		$this->container_get( MetaMirror::class )->mark_pending( MetaMirror::ORDER, $order->get_id(), time() );
		$this->run_queue( 'orders', $order->get_id() );
		$this->container_get( MetaMirror::class )->mark_pending( MetaMirror::ORDER, $order->get_id(), time() );
		$this->http->respond( 200, self::body( 'normal', 0.95, array( 'urgent' => 0.85 ) ) );
		$this->run_queue( 'orders', $order->get_id() );

		$this->assertCount( 1, $this->shop_mails(), 'The e-mail of a label goes once per order.' );
		$this->assertCount( 1, $this->webhooks(), 'So does its webhook.' );
		$this->assertSame( array( 'urgent' ), $this->stored_labels( $order->get_id() ), 'The labels are replaced.' );
	}

	/**
	 * @dataProvider storages
	 */
	public function test_the_fraud_risk_and_a_label_hold_the_order_once( bool $hpos ): void {
		$this->storage( $hpos );
		$this->enable_labels();
		$order = $this->gift_order();
		reset_phpmailer_instance();
		$this->http->respond( 200, self::body( 'suspicious', 0.93, array( 'urgent' => 0.9 ) ) );
		$this->run_queue( 'orders', $order->get_id() );

		$fresh = $this->fresh( $order );
		$this->assertSame( 'on-hold', $fresh->get_status() );
		$this->assertSame( 'processing', $fresh->get_meta( OrdersSource::HELD_FROM ) );
		$notes = $this->notes( $order->get_id() );
		$this->assertStringContainsString( 'Put on hold, as asked by the fraud risk, the label "Urgent".', $notes );
		$this->assertSame( 1, substr_count( $notes, 'to On hold' ), 'One status change.' );
		$this->assertSame( array(), $this->customer_mails() );
	}

	public function test_a_label_alone_holds_a_paid_order_without_the_review_queue_but_not_an_unpaid_one(): void {
		$this->enable_labels();
		$paid = $this->gift_order();
		$this->http->respond( 200, self::body( 'normal', 0.95, array( 'urgent' => 0.9 ) ) );
		$this->run_queue( 'orders', $paid->get_id() );
		$this->assertSame( 'on-hold', $this->fresh( $paid )->get_status() );
		$this->assertStringContainsString( 'Put on hold, as asked by the label "Urgent".', $this->notes( $paid->get_id() ) );
		$this->assertNotContains( $paid->get_id(), $this->queue_ids(), 'Labels never fill the review queue.' );

		$unpaid = $this->order( 'cod', 'Cash on delivery' );
		do_action( 'woocommerce_checkout_order_processed', $unpaid->get_id(), array(), $unpaid );
		$unpaid->update_status( 'processing' );
		$this->assertGreaterThan( 0, $this->order_mirror( $unpaid->get_id() )['pending'], 'Queued at checkout.' );
		$this->http->respond( 200, self::body( 'normal', 0.95, array( 'urgent' => 0.9 ) ) );
		$this->run_queue( 'orders', $unpaid->get_id() );
		$this->assertSame( 'processing', $this->fresh( $unpaid )->get_status() );
		$this->assertStringContainsString( 'Asked to hold the order (the label "Urgent"), but it is not paid online', $this->notes( $unpaid->get_id() ) );
	}

	public function test_without_labels_the_customer_note_is_not_sent(): void {
		$this->enable( 'orders' );
		$order = $this->gift_order();
		$this->http->respond( 200, FakeHttp::choice_body( 'normal', 0.95 ) );
		$this->run_queue( 'orders', $order->get_id() );

		$sent = $this->http->sent_body();
		$this->assertSame( array( 'category' ), array_keys( $sent['questions'] ) );
		$this->assertArrayNotHasKey( 'customer_note', $sent['state'] );
		$this->assertTrue( $sent['state']['has_customer_note'] );
	}

	public function test_bulk_only_notes_and_stores_labels(): void {
		$this->enable_labels();
		$order = $this->gift_order();
		$this->http->respond(
			200,
			self::body(
				'normal',
				0.95,
				array(
					'gift'   => 0.93,
					'urgent' => 0.9,
				)
			)
		);
		$source   = $this->source();
		$item     = $source->load( $order->get_id() );
		$decision = $this->container_get( RealtimeGate::class )->decide( $source, $item, Decision::CONTEXT_BULK );

		$source->apply_bulk( $decision, $item );

		$this->assertSame( array( 'gift', 'urgent' ), $this->stored_labels( $order->get_id() ) );
		$this->assertStringContainsString( 'SortCapy labels: Gift (93 %), Urgent (90 %).', $this->notes( $order->get_id() ) );
		$this->assertSame( array(), $this->shop_mails() );
		$this->assertSame( array(), $this->webhooks() );
		$this->assertSame( 'processing', $this->fresh( $order )->get_status() );
	}

	/**
	 * @dataProvider storages
	 */
	public function test_the_orders_list_filters_by_label_and_a_deleted_label_stays_on_its_orders( bool $hpos ): void {
		$this->storage( $hpos );
		$this->enable_labels();
		$gift  = $this->gift_order();
		$other = $this->gift_order();
		$this->http->respond( 200, self::body( 'normal', 0.95, array( 'gift' => 0.93 ) ) );
		$this->run_queue( 'orders', $gift->get_id() );
		$this->http->respond( 200, self::body( 'normal', 0.95, array() ) );
		$this->run_queue( 'orders', $other->get_id() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertTrue( current_user_can( Capabilities::REVIEW ) );
		$_GET[ OrdersListTable::FILTER_FLAG ] = 'gift';
		$table                                = $this->container_get( OrdersListTable::class );
		$clause                               = $table->flag_clause();
		$this->assertSame(
			array(
				'key'   => OrdersSource::FLAG,
				'value' => 'gift',
			),
			$clause
		);
		$args = $table->hpos_query(
			array(
				'type'   => 'shop_order',
				'return' => 'ids',
			)
		);
		if ( $hpos ) {
			$found = wc_get_orders( $args + array( 'status' => 'any' ) );
		} else {
			// Orders stored as posts: the list's own WP_Query, with posts_query()'s clause.
			$found = get_posts(
				array(
					'post_type'   => 'shop_order',
					'post_status' => 'any',
					'fields'      => 'ids',
					'meta_query'  => array( $clause ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Test of the list filter.
				)
			);
		}
		$this->assertSame( array( $gift->get_id() ), array_map( 'intval', $found ) );
		$this->assertStringContainsString( 'Gift', $table->cell( $gift->get_id() ) );

		// Deleted from the settings: kept on the order, no longer offered.
		$this->enable( 'orders', array( 'flags' => array_slice( self::flags(), 1 ) ) );
		$this->assertNull( $table->flag_clause() );
		$this->assertSame( array( 'gift' ), $this->stored_labels( $gift->get_id() ) );
		$this->assertStringContainsString( 'gift', $table->cell( $gift->get_id() ), 'Shown by its identifier.' );
		unset( $_GET[ OrdersListTable::FILTER_FLAG ] );
	}

	public function test_rest_exposes_and_checks_the_labels(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$request = new \WP_REST_Request( 'POST', '/sortcapy/v1/sources/orders' );
		$request->set_body_params( array( 'flags' => self::flags() ) );
		$saved = rest_do_request( $request );
		$this->assertSame( 200, $saved->get_status(), (string) wp_json_encode( $saved->get_data() ) );
		$data = $saved->get_data();
		$this->assertSame( 'gift', $data['settings']['flags'][0]['id'] );
		$this->assertSame( 10, $data['max_flags'] );
		$this->assertSame( array( 'note', 'email', 'webhook', 'hold' ), array_column( $data['flag_actions'], 'id' ) );
		$this->assertSame( array( 'Gift', 'Urgent', 'Special instructions', 'Business customer' ), array_column( $data['flag_examples'], 'label' ) );

		$bad               = self::flags();
		$bad[0]['actions'] = array( 'cancel' );
		$refused           = new \WP_REST_Request( 'POST', '/sortcapy/v1/sources/orders' );
		$refused->set_body_params( array( 'flags' => $bad ) );
		$this->assertSame( 400, rest_do_request( $refused )->get_status() );

		$all   = rest_do_request( new \WP_REST_Request( 'GET', '/sortcapy/v1/sources' ) )->get_data();
		$posts = array_values( array_filter( $all['sources'], static fn ( array $source ): bool => 'posts' === $source['id'] ) );
		$this->assertSame( 0, $posts[0]['max_flags'], 'No labels for posts.' );
	}
}
