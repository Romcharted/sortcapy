<?php
/**
 * WooCommerce orders Source.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\WooCommerce;

use SortCapy\Db\MetaMirror;
use SortCapy\Jev\ChoiceAnswer;
use SortCapy\Pipeline\Decision;
use SortCapy\Pipeline\RealtimeGate;
use SortCapy\Pipeline\Scheduler;
use SortCapy\Sources\Applied;
use SortCapy\Sources\BulkSelection;
use SortCapy\Sources\Category;
use SortCapy\Sources\Field;
use SortCapy\Sources\Flag;
use SortCapy\Sources\Forms\Webhook;
use SortCapy\Sources\Item;
use SortCapy\Sources\Preview;
use SortCapy\Sources\Requirement;
use SortCapy\Sources\Source;
use SortCapy\Sources\SourceSettings;
use SortCapy\Sources\SourceSettingsStore;
use WC_Order;

/**
 * Scores the risk of new WooCommerce orders (checked in WooCommerce 11.2.2,
 * HPOS and orders stored as posts).
 *
 * When: after the order is created, in the background. The checkout hooks
 * (`woocommerce_checkout_order_processed`, class-wc-checkout.php l. 1450, and
 * `woocommerce_store_api_checkout_order_processed`, StoreApi Checkout.php
 * l. 708 and CheckoutOrder.php l. 160) only mark the order as waiting and
 * queue it (Scheduler, then Reclassifier, load() and apply_later()): the
 * customer never waits for the model, and the payment never depends on it.
 * Orders created in wp-admin or through the REST API, and the orders of the
 * shop's staff, are not classified.
 *
 * What happens (never a cancellation or a refund):
 *
 * | Decision        | "Hold for review" category                              | Other category |
 * | --------------- | ------------------------------------------------------- | -------------- |
 * | auto (≥ 0.85)   | paid online and still Processing: On hold; otherwise    | note           |
 * |                 | a note only. Both join the review queue (`review`).     |                |
 * | suggested       | note "possibly risky"                                   | note           |
 * | pending_review  | note, review queue                                      | note, queue    |
 * | error (outage)  | waits, retried; the order is never held                 | same           |
 *
 * - The previous status is kept in HELD_FROM: a reviewer who confirms the
 *   order is legitimate puts it back, with a note.
 * - A status changed by a person between the checkout and the decision
 *   (TOUCHED) is never changed: the order only gets the note.
 * - WooCommerce's "Order on-hold" and "Processing order" e-mails to the
 *   customer are not sent when SortCapy itself changes the status.
 * - The state holds derived signals only (OrderSignals): no name, e-mail
 *   address, postal address, phone number or IP address.
 */
final class OrdersSource extends Source {

	public const ACCEPT = 'accept';

	/**
	 * Order meta: the status SortCapy put the order on hold from.
	 */
	public const HELD_FROM = '_sortcapy_held_from';

	/**
	 * Order meta: a person changed the status while the order waited for
	 * its decision.
	 */
	public const TOUCHED = '_sortcapy_touched';

	/**
	 * Order meta: one row per label SortCapy set (Source API 1.8), for the
	 * orders list filter.
	 */
	public const FLAG = '_sortcapy_flag';

	/**
	 * Order meta: the labels set and their probability (JSON).
	 */
	public const FLAGS = '_sortcapy_flags';

	/**
	 * Order meta: the labels whose actions already ran on this order (JSON
	 * list): each label acts once per order.
	 */
	public const FLAGS_DONE = '_sortcapy_flags_done';

	/**
	 * Payment methods paid on delivery or by hand: their orders are never
	 * held, only noted.
	 */
	public const OFFLINE_METHODS = array( 'cod', 'bacs', 'cheque' );

	/**
	 * Order meta: the status SortCapy last set and when ("on-hold:1700000000").
	 * WooCommerce 11 may send its e-mails later, from an Action Scheduler
	 * action (DeferredEmailQueue): the customer e-mail of that very change is
	 * still recognised then.
	 */
	public const QUIET = '_sortcapy_quiet';

	/**
	 * Customer e-mails SortCapy keeps quiet, by the status they announce.
	 */
	private const QUIET_EMAILS = array(
		'woocommerce_email_enabled_customer_on_hold_order' => 'on-hold',
		'woocommerce_email_enabled_customer_processing_order' => 'processing',
	);

	/**
	 * Orders whose status SortCapy changed during this request: the customer
	 * e-mails of that change are not sent.
	 *
	 * @var array<int, true>
	 */
	private array $silenced = array();

	/**
	 * Whether SortCapy is changing an order's status now.
	 *
	 * @var bool
	 */
	private bool $changing = false;

	/**
	 * Builds the Source.
	 *
	 * @param SourceSettingsStore $settings Source settings.
	 * @param MetaMirror          $meta     Meta mirror.
	 * @param Scheduler           $queue    Background classification queue.
	 * @param RealtimeGate        $gate     Whether a key is configured.
	 * @param OrderSignals        $signals  Signals.
	 * @param OrderTables         $tables   Order queries.
	 * @param Webhook             $webhook  Signed webhook queue (labels).
	 */
	public function __construct(
		private SourceSettingsStore $settings,
		private MetaMirror $meta,
		private Scheduler $queue,
		private RealtimeGate $gate,
		private OrderSignals $signals,
		private OrderTables $tables,
		private Webhook $webhook,
	) {
	}

	/**
	 * Identifier.
	 */
	public function id(): string {
		return 'orders';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return __( 'WooCommerce orders', 'sortcapy' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Scores the fraud risk of new orders from signals that contain no personal data: a private note on each order, and risky paid orders put on hold for review. Never cancels or refunds.', 'sortcapy' );
	}

	/**
	 * Source API 1.8: the `review` applied action (1.7) and labels (1.8).
	 */
	public function min_core_version(): string {
		return '1.8';
	}

	/**
	 * WooCommerce orders (HPOS or posts).
	 */
	public function object_type(): string {
		return MetaMirror::ORDER;
	}

	/**
	 * WooCommerce.
	 *
	 * @return list<Requirement>
	 */
	public function requires(): array {
		return array( new Requirement( 'class', 'WooCommerce', 'WooCommerce' ) );
	}

	/**
	 * No real-time stage: boot() queues the orders.
	 *
	 * @return list<\SortCapy\Sources\Hook>
	 */
	public function hooks(): array {
		return array();
	}

	/**
	 * Actions.
	 *
	 * @return array<string, string>
	 */
	public function outcomes(): array {
		return array(
			self::ACCEPT => __( 'Accept (note only)', 'sortcapy' ),
			self::REVIEW => __( 'Hold for review', 'sortcapy' ),
		);
	}

	/**
	 * Defaults: disabled, two categories, risky paid orders held.
	 */
	public function default_settings(): SourceSettings {
		return new SourceSettings(
			false,
			SourceSettings::DEFAULT_AUTO_THRESHOLD,
			SourceSettings::DEFAULT_REVIEW_FLOOR,
			array(
				new Category( 'normal', __( 'Looks normal', 'sortcapy' ), 'An ordinary order: the amounts, products, countries and customer history are consistent with genuine shopping.', self::ACCEPT ),
				new Category( 'suspicious', __( 'Suspicious', 'sortcapy' ), 'Signs of fraud or abuse: stolen card testing, a throwaway e-mail domain, countries that do not match, an unusually large or repeated order, many orders or failed payments in a short time, goods easy to resell such as gift cards.', self::REVIEW ),
			),
			array(
				'hold'     => true,
				'note_all' => true,
			)
		);
	}

	/**
	 * Instructions of the Choice question.
	 */
	public function instructions(): string {
		return 'Assess the fraud risk of this online store order from the signals below, computed by the store. They contain no personal data.';
	}

	/**
	 * "Put risky paid orders on hold" and "Add a note to every order".
	 *
	 * @return list<Field>
	 */
	public function settings_fields(): array {
		return array(
			new Field( 'hold', Field::TOGGLE, __( 'Put risky paid orders on hold', 'sortcapy' ), __( 'Only orders paid online and still Processing, when the model is sure (the automatic threshold): they wait On hold until someone checks them, without an e-mail to the customer. Unpaid orders (cash on delivery, bank transfer, cheque) only get a note. Either way they are listed on SortCapy > To review. SortCapy never cancels or refunds an order.', 'sortcapy' ), true ),
			new Field( 'note_all', Field::TOGGLE, __( 'Add a note to every order', 'sortcapy' ), __( 'A private note with the risk score, normal orders included. Risky orders always get one. Customers never see these notes.', 'sortcapy' ), true ),
		);
	}

	/**
	 * Source API 1.8: what a label can do.
	 *
	 * @return array<string, string>
	 */
	public function flag_actions(): array {
		return array(
			'note'    => __( 'Add a private note', 'sortcapy' ),
			'email'   => __( 'Send an e-mail', 'sortcapy' ),
			'webhook' => __( 'Call the webhook', 'sortcapy' ),
			'hold'    => __( 'Put the order on hold (orders paid online only)', 'sortcapy' ),
		);
	}

	/**
	 * Source API 1.8: the addresses and the webhook of each label.
	 *
	 * @return list<Field>
	 */
	public function flag_fields(): array {
		return array(
			new Field( 'notify_to', Field::EMAIL, __( 'Send to', 'sortcapy' ), __( 'Addresses that receive the e-mail of this label, separated by commas.', 'sortcapy' ), '' ),
			new Field( 'webhook', Field::URL, __( 'Webhook', 'sortcapy' ), __( 'An https:// address called with the order number and the label (never the customer), signed with the site\'s webhook secret.', 'sortcapy' ), '' ),
		);
	}

	/**
	 * Source API 1.8: labels to add in one click.
	 *
	 * @return list<array{label: string, description: string}>
	 */
	public function flag_examples(): array {
		return array(
			array(
				'label'       => __( 'Gift', 'sortcapy' ),
				'description' => 'The customer says the order is a gift, or asks for gift wrapping or a gift message.',
			),
			array(
				'label'       => __( 'Urgent', 'sortcapy' ),
				'description' => 'The customer asks for fast delivery, or needs the order by a given date.',
			),
			array(
				'label'       => __( 'Special instructions', 'sortcapy' ),
				'description' => 'The customer gives special instructions for the delivery or the preparation of the order.',
			),
			array(
				'label'       => __( 'Business customer', 'sortcapy' ),
				'description' => 'The order is placed for a company or for professional use: a company name is given, or the note mentions a purchase order, an invoice or a VAT number.',
			),
		);
	}

	/**
	 * Checkout hooks, the status watch and the customer e-mails.
	 */
	public function boot(): void {
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'on_checkout' ), 20, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'on_checkout' ), 20, 1 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'on_status_changed' ), 10, 4 );
		add_filter( 'woocommerce_email_enabled_customer_on_hold_order', array( $this, 'filter_customer_email' ), 20, 2 );
		add_filter( 'woocommerce_email_enabled_customer_processing_order', array( $this, 'filter_customer_email' ), 20, 2 );
	}

	/**
	 * A checkout created an order: marks it as waiting and queues it.
	 *
	 * @param mixed $order_or_id Order (Store API), or its identifier (classic checkout).
	 * @param mixed $posted      Posted data (classic checkout).
	 * @param mixed $order       Order (classic checkout).
	 */
	public function on_checkout( mixed $order_or_id, mixed $posted = null, mixed $order = null ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Hook signature.
		if ( ! $order instanceof WC_Order ) {
			$order = $order_or_id instanceof WC_Order ? $order_or_id : self::order( is_numeric( $order_or_id ) ? (int) $order_or_id : 0 );
		}
		if ( null === $order || ! $this->settings->get( $this )->enabled || ! $this->gate->is_configured() ) {
			return;
		}
		$id = $order->get_id();
		if ( $this->meta->read( $this->object_type(), $id )['decision_id'] > 0 || $this->meta->pending_since( $this->object_type(), $id ) > 0 ) {
			// Paying an existing order goes through the checkout again.
			return;
		}
		$customer = (int) $order->get_customer_id();
		if ( $customer > 0 && user_can( $customer, 'manage_woocommerce' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's own capability.
			// The shop's staff (tests, orders taken by phone).
			return;
		}
		OrderSignals::remember_ip_country( $order );
		$this->meta->mark_pending( $this->object_type(), $id, time() );
		$this->queue->enqueue( $this->id(), $id );
	}

	/**
	 * Notes that a person changed the status of an order that waits for its
	 * decision: SortCapy will not change it.
	 *
	 * @param mixed $order_id Order identifier.
	 * @param mixed $from     Previous status.
	 * @param mixed $to       New status.
	 * @param mixed $order    Order.
	 */
	public function on_status_changed( mixed $order_id, mixed $from = '', mixed $to = '', mixed $order = null ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Hook signature.
		if ( $this->changing || ! $order instanceof WC_Order || ! self::by_a_person() ) {
			return;
		}
		if ( $this->meta->pending_since( $this->object_type(), $order->get_id() ) > 0 ) {
			$order->update_meta_data( self::TOUCHED, '1' );
			$order->save_meta_data();
		}
	}

	/**
	 * The customer e-mail of a status SortCapy set is not sent: "Order
	 * on-hold" after SortCapy held the order, "Processing order" after a
	 * reviewer had SortCapy put it back. Sent now or later (deferred), the
	 * e-mail is recognised by the order's QUIET meta, for an hour, as long as
	 * the order still has that status.
	 *
	 * @param mixed $enabled Whether the e-mail is enabled.
	 * @param mixed $order   Order.
	 * @return mixed
	 */
	public function filter_customer_email( mixed $enabled, mixed $order = null ): mixed {
		if ( ! $order instanceof WC_Order ) {
			return $enabled;
		}
		if ( isset( $this->silenced[ $order->get_id() ] ) ) {
			return false;
		}
		$status = self::QUIET_EMAILS[ current_filter() ] ?? '';
		$quiet  = explode( ':', (string) $order->get_meta( self::QUIET, true, 'edit' ), 2 );
		$recent = 2 === count( $quiet ) && time() - (int) $quiet[1] < HOUR_IN_SECONDS;
		return '' !== $status && $recent && $quiet[0] === $status && $order->has_status( $status ) ? false : $enabled;
	}

	/**
	 * No real-time stage.
	 *
	 * @param string       $stage Stage.
	 * @param array<mixed> $args  Hook arguments.
	 */
	public function extract( string $stage, array $args ): ?Item { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- No hooks.
		return null;
	}

	/**
	 * The signals of a stored order.
	 *
	 * @param int $object_id Order identifier.
	 */
	public function load( int $object_id ): ?Item {
		$order = self::order( $object_id );
		if ( null === $order ) {
			return null;
		}
		// The customer's note only matters to labels: sent only when there are some.
		$labels = array() !== $this->settings->get( $this )->flags;
		return new Item( $this->signals->state( $order, $labels ), 'order:' . $object_id, $object_id );
	}

	/**
	 * No real-time stage.
	 *
	 * @param Decision     $decision Decision.
	 * @param Item         $item     Item.
	 * @param array<mixed> $args     Hook arguments.
	 */
	public function apply( Decision $decision, Item $item, array $args ): Applied { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Never called: no hooks.
		return new Applied( $args[0] ?? null, self::ACCEPT );
	}

	/**
	 * The decision, in the background: a note, and On hold for a risky order
	 * paid online that nobody touched.
	 *
	 * @param Decision $decision Decision.
	 * @param Item     $item     Item from load().
	 */
	public function apply_later( Decision $decision, Item $item ): ?string {
		$order = self::order( $item->object_id );
		if ( null === $order ) {
			return null;
		}
		$settings = $this->settings->get( $this );
		$touched  = '' !== (string) $order->get_meta( self::TOUCHED, true, 'edit' );
		if ( $touched ) {
			$order->delete_meta_data( self::TOUCHED );
			$order->save_meta_data();
		}

		$fraud  = $this->fraud( $decision, $settings, $item->state, $order, $touched );
		$labels = $this->set_flags( $order, $decision, $settings, true );
		$lines  = array_values( array_filter( array( $fraud['note'], $labels['note'] ) ) );

		// One hold at most, whoever asked for it: the fraud risk, labels or both.
		$askers = $fraud['hold'] ? array( __( 'the fraud risk', 'sortcapy' ) ) : array();
		foreach ( $labels['hold'] as $flag ) {
			/* translators: %s: label name, e.g. Urgent. */
			$askers[] = sprintf( __( 'the label "%s"', 'sortcapy' ), $flag->label );
		}
		if ( array() !== $askers ) {
			if ( ! $touched && self::paid_online( $order ) ) {
				$lines[] = array( __( 'the fraud risk', 'sortcapy' ) ) === $askers
					? __( 'Put on hold until someone checks it on SortCapy > To review.', 'sortcapy' )
					/* translators: %s: who asked, e.g. the fraud risk, the label "Urgent". */
					: sprintf( __( 'Put on hold, as asked by %s.', 'sortcapy' ), implode( ', ', $askers ) );
				$this->hold( $order, implode( ' ', $lines ) );
				return $fraud['action'];
			}
			/* translators: %s: who asked, e.g. the label "Urgent". */
			$lines[] = sprintf( __( 'Asked to hold the order (%s), but it is not paid online or its status was changed by hand, so the status is unchanged.', 'sortcapy' ), implode( ', ', $askers ) );
		}
		if ( array() !== $lines ) {
			$this->note( $order, implode( ' ', $lines ) );
		}
		return $fraud['action'];
	}

	/**
	 * Part A, the fraud risk: the note it leaves, whether it asks for a hold,
	 * and the action recorded.
	 *
	 * @param Decision             $decision Decision.
	 * @param SourceSettings       $settings Settings.
	 * @param array<string, mixed> $state    State sent.
	 * @param WC_Order             $order    Order.
	 * @param bool                 $touched  Whether a person changed its status meanwhile.
	 * @return array{note: string|null, hold: bool, action: string}
	 */
	private function fraud( Decision $decision, SourceSettings $settings, array $state, WC_Order $order, bool $touched ): array {
		$summary = $this->summary( $decision, $settings, $state );
		$result  = static fn ( ?string $note, bool $hold, string $action ): array => array(
			'note'   => $note,
			'hold'   => $hold,
			'action' => $action,
		);

		if ( self::REVIEW !== $decision->action ) {
			if ( Decision::AUTO !== $decision->status || $settings->option_bool( 'note_all' ) ) {
				/* translators: %s: category and risk. */
				return $result( Decision::PENDING_REVIEW === $decision->status ? sprintf( __( 'SortCapy is unsure: %s. Listed on SortCapy > To review.', 'sortcapy' ), $summary ) : 'SortCapy: ' . $summary . '.', false, self::ACCEPT );
			}
			return $result( null, false, self::ACCEPT );
		}
		if ( Decision::SUGGESTED === $decision->status ) {
			/* translators: %s: category and risk. */
			return $result( sprintf( __( 'SortCapy: possibly risky, %s. Not sure enough to hold the order.', 'sortcapy' ), $summary ), false, self::ACCEPT );
		}
		if ( Decision::AUTO !== $decision->status ) {
			/* translators: %s: category and risk. */
			return $result( sprintf( __( 'SortCapy is unsure: %s. Listed on SortCapy > To review.', 'sortcapy' ), $summary ), false, self::ACCEPT );
		}
		if ( $touched ) {
			/* translators: %s: category and risk. */
			return $result( sprintf( __( 'SortCapy: %s. Its status was changed by hand since the checkout, so SortCapy left it unchanged. Listed on SortCapy > To review.', 'sortcapy' ), $summary ), false, self::REVIEW );
		}
		if ( ! self::paid_online( $order ) ) {
			/* translators: %s: category and risk. */
			return $result( sprintf( __( 'SortCapy: %s. Not paid online, so the status is unchanged. Listed on SortCapy > To review.', 'sortcapy' ), $summary ), false, self::REVIEW );
		}
		if ( ! $settings->option_bool( 'hold' ) ) {
			/* translators: %s: category and risk. */
			return $result( sprintf( __( 'SortCapy: %s. "Put risky paid orders on hold" is off, so the status is unchanged. Listed on SortCapy > To review.', 'sortcapy' ), $summary ), false, self::REVIEW );
		}
		return $result( 'SortCapy: ' . $summary . '.', true, self::REVIEW );
	}

	/**
	 * Part B, the labels (Source API 1.8): stores the labels the model set
	 * (one `_sortcapy_flag` meta each, replaced on every classification, and
	 * their probabilities in `_sortcapy_flags`) and takes the actions of each
	 * label once per order (`_sortcapy_flags_done`): a new classification of
	 * the order never sends the same e-mail or webhook again. A bulk job
	 * ($send false) only notes and stores.
	 *
	 * @param WC_Order       $order    Order.
	 * @param Decision       $decision Decision.
	 * @param SourceSettings $settings Settings.
	 * @param bool           $send     Whether e-mails, webhooks and holds may follow.
	 * @return array{note: string|null, hold: list<Flag>}
	 */
	private function set_flags( WC_Order $order, Decision $decision, SourceSettings $settings, bool $send ): array {
		if ( array() === $settings->flags || null === $decision->result ) {
			return array(
				'note' => null,
				'hold' => array(),
			);
		}
		$found = $this->flags( $decision->result, $settings );
		$done  = json_decode( (string) $order->get_meta( self::FLAGS_DONE, true, 'edit' ), true );
		$done  = is_array( $done ) ? array_values( array_filter( $done, 'is_string' ) ) : array();

		$order->delete_meta_data( self::FLAG );
		foreach ( array_keys( $found ) as $id ) {
			$order->add_meta_data( self::FLAG, $id, false );
		}
		$order->update_meta_data( self::FLAGS, (string) wp_json_encode( $found ) );

		$noted = array();
		$hold  = array();
		foreach ( $found as $id => $probability ) {
			$flag = $settings->flag( $id );
			if ( null === $flag || in_array( $id, $done, true ) ) {
				continue;
			}
			$done[] = $id;
			if ( $flag->has_action( 'note' ) ) {
				/* translators: 1: label name, 2: probability in percent. */
				$noted[] = sprintf( __( '%1$s (%2$d %%)', 'sortcapy' ), $flag->label, (int) round( 100 * $probability ) );
			}
			if ( ! $send ) {
				continue;
			}
			if ( $flag->has_action( 'email' ) ) {
				$this->mail( $order, $flag, $probability, $found, $settings );
			}
			if ( $flag->has_action( 'webhook' ) && '' !== $flag->option( 'webhook' ) ) {
				$this->webhook->queue( $flag->option( 'webhook' ), $this->webhook_payload( $order, $flag, $probability, $found ) );
			}
			if ( $flag->has_action( 'hold' ) ) {
				$hold[] = $flag;
			}
		}//end foreach
		$order->update_meta_data( self::FLAGS_DONE, (string) wp_json_encode( $done ) );
		$order->save_meta_data();

		return array(
			/* translators: %s: labels with their probability, e.g. Gift (93 %). */
			'note' => array() === $noted ? null : sprintf( __( 'SortCapy labels: %s.', 'sortcapy' ), implode( ', ', $noted ) ),
			'hold' => $hold,
		);
	}

	/**
	 * The e-mail of a label: the order number, its labels and the customer's
	 * note without personal data, with a link to the order.
	 *
	 * @param WC_Order             $order       Order.
	 * @param Flag                 $flag        Label.
	 * @param float                $probability Probability of "yes".
	 * @param array<string, float> $found       Every label set on the order.
	 * @param SourceSettings       $settings    Settings.
	 */
	private function mail( WC_Order $order, Flag $flag, float $probability, array $found, SourceSettings $settings ): void {
		$to = array();
		foreach ( explode( ',', $flag->option( 'notify_to' ) ) as $address ) {
			$address = sanitize_email( trim( $address ) );
			if ( '' !== $address && false !== is_email( $address ) ) {
				$to[] = $address;
			}
		}
		if ( array() === $to ) {
			return;
		}
		$names = array();
		foreach ( array_keys( $found ) as $id ) {
			$names[] = null === $settings->flag( $id ) ? $id : $settings->flag( $id )->label;
		}
		/* translators: 1: label name, 2: order number, 3: site name. */
		$subject = sprintf( __( '[%1$s] Order #%2$s on %3$s', 'sortcapy' ), $flag->label, $order->get_order_number(), wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) );
		$note    = OrderSignals::masked_note( $order );
		$lines   = array(
			/* translators: 1: label name, 2: probability in percent, 3: order number. */
			sprintf( __( 'SortCapy set the label "%1$s" (%2$d %%) on order #%3$s.', 'sortcapy' ), $flag->label, (int) round( 100 * $probability ), $order->get_order_number() ),
			/* translators: %s: label names. */
			sprintf( __( 'Labels of this order: %s.', 'sortcapy' ), implode( ', ', $names ) ),
		);
		if ( '' !== $note ) {
			/* translators: %s: the customer's note, personal data removed. */
			$lines[] = sprintf( __( 'Customer\'s note (personal data removed): %s', 'sortcapy' ), $note );
		}
		$lines[] = $order->get_edit_order_url();
		wp_mail( $to, (string) preg_replace( '/[\r\n]+/', ' ', $subject ), implode( "\n\n", $lines ) );
	}

	/**
	 * Body of the label webhook: what was decided, never the customer.
	 *
	 * @param WC_Order             $order       Order.
	 * @param Flag                 $flag        Label.
	 * @param float                $probability Probability of "yes".
	 * @param array<string, float> $found       Every label set on the order.
	 * @return array<string, mixed>
	 */
	private function webhook_payload( WC_Order $order, Flag $flag, float $probability, array $found ): array {
		return array(
			'event'       => Webhook::ORDER_EVENT,
			'source'      => $this->id(),
			'site'        => home_url( '/' ),
			'order'       => array(
				'id'     => $order->get_id(),
				'number' => (string) $order->get_order_number(),
			),
			'label'       => array(
				'id'    => $flag->id,
				'label' => $flag->label,
			),
			'probability' => $probability,
			'labels'      => array_keys( $found ),
			'created_at'  => gmdate( 'c' ),
		);
	}

	/**
	 * Review: "Accept" puts back the status SortCapy held the order from;
	 * "Hold for review" holds a paid order. Every change leaves a note.
	 *
	 * @param string $action    accept or review.
	 * @param int    $object_id Order identifier.
	 */
	public function apply_review( string $action, int $object_id ): ?string {
		$order = self::order( $object_id );
		if ( null === $order || ! in_array( $action, array( self::ACCEPT, self::REVIEW ), true ) ) {
			return null;
		}

		if ( self::REVIEW === $action ) {
			if ( self::paid_online( $order ) ) {
				$this->hold( $order, __( 'SortCapy: a reviewer put this order on hold.', 'sortcapy' ) );
			} else {
				$this->note( $order, __( 'SortCapy: a reviewer marked this order as risky.', 'sortcapy' ) );
			}
			return self::REVIEW;
		}

		$from = (string) $order->get_meta( self::HELD_FROM, true, 'edit' );
		if ( '' !== $from ) {
			$order->delete_meta_data( self::HELD_FROM );
			$order->save_meta_data();
		}
		if ( '' !== $from && $order->has_status( 'on-hold' ) ) {
			/* translators: %s: order status, e.g. Processing. */
			$this->change_status( $order, $from, sprintf( __( 'SortCapy: a reviewer confirmed this order is legitimate; status put back to %s.', 'sortcapy' ), wc_get_order_status_name( $from ) ) );
		} else {
			$this->note( $order, __( 'SortCapy: a reviewer confirmed this order is legitimate.', 'sortcapy' ) );
		}
		return self::ACCEPT;
	}

	/**
	 * Review: the reviewer must be allowed to edit orders.
	 *
	 * @param int $object_id Order identifier.
	 */
	public function can_review( int $object_id ): bool {
		return parent::can_review( $object_id ) && current_user_can( 'edit_shop_orders' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's own capability (class-wc-install.php).
	}

	/**
	 * Review: number, total, items and payment method, never the customer.
	 *
	 * @param int $object_id Order identifier.
	 */
	public function preview( int $object_id ): ?Preview {
		$order = self::order( $object_id );
		if ( null === $order ) {
			return null;
		}
		$excerpt = sprintf(
			/* translators: 1: number of items, 2: order total, 3: payment method. */
			_n( '%1$d item, %2$s, %3$s', '%1$d items, %2$s, %3$s', $order->get_item_count(), 'sortcapy' ),
			$order->get_item_count(),
			html_entity_decode( wp_strip_all_tags( (string) wc_price( (float) $order->get_total(), array( 'currency' => $order->get_currency() ) ) ), ENT_QUOTES, 'UTF-8' ),
			$order->get_payment_method_title()
		);
		return new Preview(
			/* translators: %s: order number. */
			sprintf( __( 'Order #%s', 'sortcapy' ), $order->get_order_number() ),
			Preview::excerpt( $excerpt ),
			'',
			$order->get_edit_order_url(),
			wc_get_order_status_name( $order->get_status() )
		);
	}

	/**
	 * Bulk: orders paid and not shipped yet, on hold, or completed too.
	 *
	 * @return array<string, string>
	 */
	public function bulk_statuses(): array {
		return array(
			'processing' => __( 'Processing', 'sortcapy' ),
			'on-hold'    => __( 'On hold', 'sortcapy' ),
			'all'        => __( 'Processing, on hold and completed', 'sortcapy' ),
		);
	}

	/**
	 * Bulk: selected order identifiers after $after_id.
	 *
	 * @param BulkSelection $selection Selection.
	 * @param int           $after_id  Last identifier handled.
	 * @param int           $limit     Most identifiers returned.
	 * @return list<int>
	 */
	public function bulk_ids( BulkSelection $selection, int $after_id, int $limit ): array {
		return $this->tables->ids( self::bulk_status_list( $selection->status ), $selection, $this->id(), $after_id, $limit );
	}

	/**
	 * Bulk: number of selected orders.
	 *
	 * @param BulkSelection $selection Selection.
	 */
	public function bulk_count( BulkSelection $selection ): int {
		return $this->tables->count( self::bulk_status_list( $selection->status ), $selection, $this->id() );
	}

	/**
	 * Bulk: a note, never a status change; risky orders join the review
	 * queue.
	 *
	 * @param Decision $decision Decision.
	 * @param Item     $item     Item from load().
	 */
	public function apply_bulk( Decision $decision, Item $item ): ?string {
		$order = self::order( $item->object_id );
		if ( null === $order ) {
			return null;
		}
		$settings = $this->settings->get( $this );
		$risky    = self::REVIEW === $decision->action;
		$lines    = array();
		if ( $risky || $settings->option_bool( 'note_all' ) ) {
			/* translators: %s: category and risk. */
			$lines[] = sprintf( __( 'SortCapy (bulk check): %s. The status is unchanged.', 'sortcapy' ), $this->summary( $decision, $settings, $item->state ) );
		}
		// Labels: stored and noted, never an e-mail, a webhook or a hold.
		$labels = $this->set_flags( $order, $decision, $settings, false );
		if ( null !== $labels['note'] ) {
			$lines[] = $labels['note'];
		}
		if ( array() !== $lines ) {
			$this->note( $order, implode( ' ', $lines ) );
		}
		return $risky && Decision::AUTO === $decision->status ? self::REVIEW : self::ACCEPT;
	}

	/**
	 * Privacy: the orders billed to this e-mail address.
	 *
	 * @param string $email    E-mail address.
	 * @param int    $page     Page, from 1.
	 * @param int    $per_page Most identifiers returned.
	 * @return list<int>
	 */
	public function personal_objects( string $email, int $page, int $per_page ): array {
		$ids = wc_get_orders(
			array(
				'billing_email' => $email,
				'type'          => 'shop_order',
				'status'        => 'any',
				'orderby'       => 'ID',
				'order'         => 'ASC',
				'limit'         => max( 1, $per_page ),
				'page'          => max( 1, $page ),
				'return'        => 'ids',
			)
		);
		return array_values( array_map( static fn ( $id ): int => $id instanceof WC_Order ? $id->get_id() : (int) $id, $ids ) );
	}

	/**
	 * Onboarding: orders created over the period, whatever their status.
	 *
	 * @param int $days Days counted back from now.
	 */
	public function recent_count( int $days ): int {
		$since = gmdate( 'Y-m-d', time() - max( 1, $days ) * DAY_IN_SECONDS );
		return $this->tables->count( array( 'pending', 'processing', 'on-hold', 'completed', 'cancelled', 'refunded', 'failed' ), new BulkSelection( 'all', $since, '', false ), $this->id() );
	}

	/**
	 * Risk score: the share of the model's probabilities on the categories
	 * that hold an order, in percent. Without probabilities, the confidence
	 * of the choice (or its complement for a harmless category).
	 *
	 * @param Decision       $decision Decision.
	 * @param SourceSettings $settings Settings.
	 */
	public function risk( Decision $decision, SourceSettings $settings ): int {
		$risky = array();
		foreach ( $settings->categories as $category ) {
			if ( self::REVIEW === $category->action ) {
				$risky[ $category->id ] = true;
			}
		}
		$answer = null === $decision->result ? null : $this->choice( $decision->result, $settings );
		if ( $answer instanceof ChoiceAnswer && array() !== $answer->probabilities ) {
			$sum = 0.0;
			foreach ( $answer->probabilities as $choice => $probability ) {
				$sum += isset( $risky[ (string) $choice ] ) && is_numeric( $probability ) ? (float) $probability : 0.0;
			}
			return (int) round( 100 * max( 0.0, min( 1.0, $sum ) ) );
		}
		$confidence = max( 0.0, min( 1.0, (float) $decision->confidence ) );
		return (int) round( 100 * ( isset( $risky[ (string) $decision->label ] ) ? $confidence : 1 - $confidence ) );
	}

	/**
	 * "Suspicious, risk 92% (throwaway e-mail domain, countries differ)".
	 *
	 * @param Decision             $decision Decision.
	 * @param SourceSettings       $settings Settings.
	 * @param array<string, mixed> $state    State sent.
	 */
	private function summary( Decision $decision, SourceSettings $settings, array $state ): string {
		$category = null === $decision->label ? null : $settings->category( $decision->label );
		$text     = sprintf(
			/* translators: 1: category, e.g. Suspicious, 2: risk in percent. */
			__( '%1$s, risk %2$d%%', 'sortcapy' ),
			null === $category ? (string) $decision->label : $category->label,
			$this->risk( $decision, $settings )
		);
		$flags = OrderSignals::flags( $state );
		return array() === $flags ? $text : $text . ' (' . implode( ', ', $flags ) . ')';
	}

	/**
	 * Puts an order on hold, remembering its status, without customer e-mail.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $note  Note.
	 */
	private function hold( WC_Order $order, string $note ): void {
		if ( $order->has_status( 'on-hold' ) ) {
			$this->note( $order, $note );
			return;
		}
		$order->update_meta_data( self::HELD_FROM, $order->get_status() );
		$this->change_status( $order, 'on-hold', $note );
	}

	/**
	 * Changes an order's status with a note, without customer e-mail.
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $status New status, without `wc-`.
	 * @param string   $note   Note.
	 */
	private function change_status( WC_Order $order, string $status, string $note ): void {
		$this->silenced[ $order->get_id() ] = true;
		$this->changing                     = true;
		// Saved with the status: the e-mails may be sent in another request.
		$order->update_meta_data( self::QUIET, $status . ':' . time() );
		try {
			$order->update_status( $status, $note );
		} finally {
			$this->changing = false;
		}
	}

	/**
	 * Adds a private note (never shown to the customer).
	 *
	 * @param WC_Order $order Order.
	 * @param string   $note  Note.
	 */
	private function note( WC_Order $order, string $note ): void {
		$order->add_order_note( $note, 0, false );
	}

	/**
	 * Whether an order was paid online and is waiting to be shipped: the
	 * only orders SortCapy holds. Cash on delivery also reaches Processing,
	 * unpaid: the methods of `sortcapy/orders/offline_methods` never count.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function paid_online( WC_Order $order ): bool {
		/**
		 * Payment methods that are not paid online: their orders are never
		 * put on hold.
		 *
		 * @param list<string> $methods Payment method identifiers.
		 */
		$offline = (array) apply_filters( 'sortcapy/orders/offline_methods', self::OFFLINE_METHODS );
		return $order->has_status( 'processing' ) && $order->is_paid() && ! in_array( $order->get_payment_method(), $offline, true );
	}

	/**
	 * Whether the current request is a person working in wp-admin or the
	 * REST API (not a payment gateway's callback, nor a scheduled task).
	 */
	private static function by_a_person(): bool {
		return is_user_logged_in() && current_user_can( 'edit_shop_orders' ) && ! wp_doing_cron() && ! doing_action( Scheduler::CLASSIFY_HOOK ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's own capability.
	}

	/**
	 * Statuses of a bulk selection.
	 *
	 * @param string $status Bulk status.
	 * @return list<string>
	 */
	private static function bulk_status_list( string $status ): array {
		return match ( $status ) {
			'on-hold' => array( 'on-hold' ),
			'all'     => array( 'processing', 'on-hold', 'completed' ),
			default   => array( 'processing' ),
		};
	}

	/**
	 * An order (not a refund).
	 *
	 * @param int $order_id Order identifier.
	 */
	private static function order( int $order_id ): ?WC_Order {
		$order = $order_id > 0 ? wc_get_order( $order_id ) : false;
		return $order instanceof WC_Order ? $order : null;
	}
}
