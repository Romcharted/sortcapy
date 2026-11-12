<?php
/**
 * Items sent to a custom Source.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\Custom;

use SortCapy\Capabilities;
use SortCapy\Db\DecisionRepository;
use SortCapy\Db\ItemRepository;
use SortCapy\Db\MetaMirror;
use SortCapy\Db\Schema;
use SortCapy\Jev\CircuitBreaker;
use SortCapy\Jev\RequestOptions;
use SortCapy\Pipeline\Decision;
use SortCapy\Pipeline\RealtimeGate;
use SortCapy\Pipeline\Shadow;
use SortCapy\Pipeline\Scheduler;
use SortCapy\Review\Reviewer;
use SortCapy\Settings\Settings;
use SortCapy\Sources\Forms\FormField;
use SortCapy\Sources\Forms\PersonalData;
use SortCapy\Sources\Item;
use SortCapy\Sources\Registry;
use SortCapy\Sources\SourceSettingsStore;
use WP_Error;

/**
 * The one way into a custom Source (lot 18 bis), shared by
 * sortcapy_classify(), `POST /sortcapy/v1/sources/{id}/items` and the
 * sortcapy/submit ability: checks, masks, stores, classifies, acts and
 * answers.
 *
 * - **Checks.** The Source exists and is enabled, SortCapy is not in demo
 *   mode and a provider is connected; the text is not empty and not longer
 *   than the selected model reads; the context has at most 20 scalar
 *   values; the hourly cap of the Source is not reached.
 * - **Masks.** E-mail addresses and phone numbers become "[provided]" in the
 *   text and the context values (PersonalData::scrub()), and so does a
 *   context value whose key looks personal (`email`, `phone`, `name`…, the
 *   form Sources' rules and filters); the `sortcapy/custom/masked_text`
 *   filter masks the rest of the text (names), and e-mail addresses are
 *   masked in the reference. Only masked values are stored.
 * - **Modes.** `sync` classifies at once (in PHP within the real-time
 *   budget, 3 s, since a visitor may be waiting; through REST or the
 *   ability within 20 s) and answers with the decision; `async` queues the
 *   item (Action Scheduler) and answers at once, the result coming through
 *   the webhook or `GET …/items/{id}`. An outage queues the item too: it is
 *   classified again in the background, never accepted without a decision.
 */
final class Submission {

	public const SYNC  = 'sync';
	public const ASYNC = 'async';

	/**
	 * Where an item comes from: code of the site (real-time budget), or
	 * REST and the ability (a longer budget).
	 */
	public const VIA_PHP  = 'php';
	public const VIA_REST = 'rest';

	public const CONTEXT_MAX_KEYS = 20;

	public const CONTEXT_KEY_MAX = 60;

	public const CONTEXT_VALUE_MAX = 1000;

	public const REFERENCE_MAX = 191;

	/**
	 * Builds the service.
	 *
	 * @param Registry            $registry  Sources.
	 * @param SourceSettingsStore $settings  Source settings.
	 * @param Settings            $plugin    Demo mode, model limit.
	 * @param RealtimeGate        $gate      Model call.
	 * @param DecisionRepository  $decisions Decisions table.
	 * @param MetaMirror          $meta      Item meta mirror.
	 * @param Scheduler           $scheduler Background queue.
	 * @param CircuitBreaker      $breaker   Global breaker.
	 * @param ItemRepository      $items     Items table.
	 * @param PersonalData        $personal  Personal data rules.
	 * @param Shadow              $shadow    Shadow model (lot 20.2).
	 */
	public function __construct(
		private Registry $registry,
		private SourceSettingsStore $settings,
		private Settings $plugin,
		private RealtimeGate $gate,
		private DecisionRepository $decisions,
		private MetaMirror $meta,
		private Scheduler $scheduler,
		private CircuitBreaker $breaker,
		private ItemRepository $items,
		private PersonalData $personal,
		private Shadow $shadow,
	) {
	}

	/**
	 * Sends an item to a custom Source.
	 *
	 * @param string $source_id Custom Source identifier.
	 * @param mixed  $text      Text to classify.
	 * @param mixed  $context   Optional label => value pairs sent with it.
	 * @param mixed  $options   Optional: reference (string), mode (sync or async).
	 * @param string $via       VIA_PHP or VIA_REST.
	 * @return array<string, mixed>|WP_Error The result (see result()), or why the item was refused.
	 */
	public function submit( string $source_id, mixed $text, mixed $context = array(), mixed $options = array(), string $via = self::VIA_PHP ): array|WP_Error {
		$source = $this->custom( $source_id );
		if ( $source instanceof WP_Error ) {
			return $source;
		}
		if ( ! $this->settings->get( $source )->enabled ) {
			return new WP_Error( 'sortcapy_source_disabled', __( 'This source is disabled: enable it in SortCapy > Sources.', 'sortcapy' ), array( 'status' => 409 ) );
		}
		if ( $this->plugin->demo() ) {
			return new WP_Error( 'sortcapy_demo_mode', __( 'SortCapy is in demo mode: add an API key in SortCapy > Settings to classify real text.', 'sortcapy' ), array( 'status' => 409 ) );
		}
		if ( ! $this->gate->is_configured() ) {
			return new WP_Error( 'sortcapy_not_configured', __( 'Connect a provider in SortCapy > Settings first.', 'sortcapy' ), array( 'status' => 409 ) );
		}

		$options = is_array( $options ) ? $options : array();
		$mode    = $options['mode'] ?? self::SYNC;
		if ( ! in_array( $mode, array( self::SYNC, self::ASYNC ), true ) ) {
			return new WP_Error( 'sortcapy_invalid_mode', __( 'The mode is "sync" or "async".', 'sortcapy' ), array( 'status' => 400 ) );
		}
		$reference = $options['reference'] ?? '';
		if ( ! is_string( $reference ) || mb_strlen( $reference ) > self::REFERENCE_MAX ) {
			/* translators: %d: maximum length. */
			return new WP_Error( 'sortcapy_invalid_reference', sprintf( __( 'The reference is a text of at most %d characters.', 'sortcapy' ), self::REFERENCE_MAX ), array( 'status' => 400 ) );
		}
		// An identifier, not a text: only e-mail addresses are masked, so an
		// order or ticket number stays usable.
		$reference = PersonalData::scrub_emails( sanitize_text_field( $reference ) );

		$text = is_string( $text ) ? trim( FormField::text( $text ) ) : '';
		if ( '' === $text ) {
			return new WP_Error( 'sortcapy_empty_text', __( 'Give a text to classify.', 'sortcapy' ), array( 'status' => 400 ) );
		}
		$limit = Settings::text_limit();
		if ( mb_strlen( $text ) > $limit ) {
			/* translators: %d: maximum number of characters. */
			return new WP_Error( 'sortcapy_text_too_long', sprintf( __( 'The text is longer than the %d characters the selected model reads.', 'sortcapy' ), $limit ), array( 'status' => 400 ) );
		}

		$values = $this->context( $context, $source->id() );
		if ( $values instanceof WP_Error ) {
			return $values;
		}

		$cap = $this->settings->get( $source )->option_int( CustomSource::HOURLY_CAP, CustomSource::DEFAULT_HOURLY_CAP );
		if ( $this->items->count_since( $source->id(), gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ) >= $cap ) {
			/* translators: %d: items per hour. */
			return new WP_Error( 'sortcapy_rate_limited', sprintf( __( 'This source already received %d items in the last hour. Try again later, or raise "Items per hour" in its settings.', 'sortcapy' ), $cap ), array( 'status' => 429 ) );
		}

		$masked = $this->masked_text( $text, $source->id(), $values );
		if ( '' === $masked ) {
			return new WP_Error( 'sortcapy_empty_text', __( 'Give a text to classify.', 'sortcapy' ), array( 'status' => 400 ) );
		}
		$id = $this->items->insert( $source->id(), $reference, $masked, $values, get_current_user_id() );
		if ( $id <= 0 ) {
			return new WP_Error( 'sortcapy_store_failed', __( 'The item could not be stored. Try again later.', 'sortcapy' ), array( 'status' => 500 ) );
		}
		$item = new Item( $source->state( $masked, $values ), CustomSource::correlation( $id ), $id );
		$type = Schema::ITEM_TYPE;

		if ( self::ASYNC === $mode ) {
			$this->meta->mark_pending( $type, $id, time() );
			$this->scheduler->enqueue( $source->id(), $id );
			return $this->answer( $source, $id );
		}

		$decision = $this->gate->decide( $source, $item, Decision::CONTEXT_REALTIME, self::VIA_REST === $via ? new RequestOptions( timeout: 10.0, budget: 20.0, max_retries: 1 ) : null );
		if ( null === $decision || $decision->is_deferred() ) {
			if ( null !== $decision ) {
				$decision_id = $this->decisions->insert( $source->id(), $type, $id, $item->hash(), $decision, null );
				$this->meta->write( $type, $id, $decision_id, $decision, null );
			}
			$this->meta->mark_pending( $type, $id, time() );
			$this->scheduler->enqueue( $source->id(), $id, (int) ceil( $this->breaker->remaining() ) );
			return $this->answer( $source, $id );
		}

		$action      = $source->apply_later( $decision, $item );
		$decision_id = $this->decisions->insert( $source->id(), $type, $id, $item->hash(), $decision, $action );
		$this->meta->write( $type, $id, $decision_id, $decision, $action );
		$this->shadow->offer( $decision_id, $decision, $id );
		return $this->answer( $source, $id );
	}

	/**
	 * The result of an item, as the three ways in answer it (and
	 * `GET …/items/{id}`). Null when the item does not exist or belongs to
	 * another Source.
	 *
	 * - `status`: `queued` (waiting for its first attempt), `error` (an
	 *   outage, classified again in the background: `queued` stays true),
	 *   `auto`, `suggested`, `pending_review` or `reviewed`.
	 * - `action`: what the sender should do (`accept`, `reject`, `review`),
	 *   null while there is no decision.
	 * - `done`: e-mails sent, webhook queued, review queue joined.
	 *
	 * @param CustomSource $source Source.
	 * @param int          $id     Item identifier.
	 * @return array<string, mixed>|null
	 */
	public function result( CustomSource $source, int $id ): ?array {
		$row = $this->items->get( $id );
		if ( null === $row || $row['source'] !== $source->id() ) {
			return null;
		}
		$type     = Schema::ITEM_TYPE;
		$mirror   = $this->meta->read( $type, $id );
		$settings = $this->settings->get( $source );
		$decision = $mirror['decision_id'] > 0 ? $this->decisions->find( $mirror['decision_id'] ) : null;

		$status = $mirror['status'];
		if ( '' === $status ) {
			$status = 'queued';
		} elseif ( in_array( $status, array( Reviewer::STATUS_CONFIRMED, Reviewer::STATUS_CORRECTED ), true ) ) {
			$status = 'reviewed';
		}

		$category = '' === $mirror['label'] ? null : $settings->category( $mirror['label'] );
		$labels   = array();
		foreach ( CustomSource::stored_flags( $id ) as $flag_id => $probability ) {
			$flag     = $settings->flag( $flag_id );
			$labels[] = array(
				'id'          => $flag_id,
				'label'       => null === $flag ? $flag_id : $flag->label,
				'probability' => $probability,
			);
		}

		return array(
			'item_id'     => $id,
			'reference'   => $row['reference'],
			'source'      => $source->id(),
			'status'      => $status,
			'queued'      => $mirror['pending'] > 0,
			'category'    => '' === $mirror['label'] ? null : array(
				'id'    => $mirror['label'],
				'label' => null === $category ? $mirror['label'] : $category->label,
			),
			'confidence'  => 'reviewed' === $status ? null : $mirror['confidence'],
			'action'      => '' === $mirror['action'] ? null : $mirror['action'],
			'labels'      => $labels,
			'done'        => CustomSource::done( $id ),
			'decision_id' => $mirror['decision_id'] > 0 ? $mirror['decision_id'] : null,
			'model'       => is_array( $decision ) && is_string( $decision['model'] ?? null ) ? $decision['model'] : null,
			'latency_ms'  => is_array( $decision ) && is_numeric( $decision['latency_ms'] ?? null ) ? (int) $decision['latency_ms'] : null,
			'created_at'  => mysql_to_rfc3339( $row['created_at'] ),
		);
	}

	/**
	 * Whether a user may read the result of an item (`GET …/items/{id}`):
	 * those who manage or review SortCapy read every item; a user who may
	 * only send items (the SortCapy integration role) reads the items it
	 * sent, so two automations sharing a site never see each other's.
	 *
	 * @param int $id      Item identifier.
	 * @param int $user_id User identifier.
	 */
	public function can_read( int $id, int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		if ( user_can( $user_id, Capabilities::MANAGE ) || user_can( $user_id, Capabilities::REVIEW ) ) {
			return true;
		}
		$row = $this->items->get( $id );
		return null !== $row && $row['submitted_by'] === $user_id;
	}

	/**
	 * The text sent to the model and stored: e-mail addresses and phone
	 * numbers masked, then the `sortcapy/custom/masked_text` filter, for what
	 * SortCapy cannot recognise (names, postal addresses, customer numbers).
	 *
	 * @param string                $text      Text as sent.
	 * @param string                $source_id Custom Source identifier.
	 * @param array<string, string> $context   Context, already masked.
	 */
	private function masked_text( string $text, string $source_id, array $context ): string {
		$masked = PersonalData::scrub( $text );
		/**
		 * Filters the text of an item sent to a custom Source, before it is
		 * sent to the provider and stored. SortCapy has already replaced
		 * e-mail addresses and phone numbers by "[provided]"; mask here what
		 * it cannot find, such as the names of your customers.
		 *
		 * @param string                $masked    Text, e-mail addresses and phone numbers masked.
		 * @param string                $text      Text as sent (never stored).
		 * @param string                $source_id Custom Source identifier (`custom_…`).
		 * @param array<string, string> $context   Context values, already masked.
		 */
		$filtered = apply_filters( 'sortcapy/custom/masked_text', $masked, $text, $source_id, $context );
		return is_string( $filtered ) ? trim( $filtered ) : $masked;
	}

	/**
	 * The result of an item just stored.
	 *
	 * @param CustomSource $source Source.
	 * @param int          $id     Item identifier.
	 * @return array<string, mixed>|WP_Error
	 */
	private function answer( CustomSource $source, int $id ): array|WP_Error {
		return $this->result( $source, $id ) ?? new WP_Error( 'sortcapy_store_failed', __( 'The item could not be stored. Try again later.', 'sortcapy' ), array( 'status' => 500 ) );
	}

	/**
	 * A custom Source by identifier, or a 404.
	 *
	 * @param string $source_id Identifier.
	 */
	public function custom( string $source_id ): CustomSource|WP_Error {
		$source = $this->registry->get( $source_id );
		if ( ! $source instanceof CustomSource ) {
			return new WP_Error( 'sortcapy_source_not_found', __( 'This custom source does not exist.', 'sortcapy' ), array( 'status' => 404 ) );
		}
		return $source;
	}

	/**
	 * The context, checked and masked: label => plain text.
	 *
	 * @param mixed  $context   Input.
	 * @param string $source_id Source identifier (for the personal data filters).
	 * @return array<string, string>|WP_Error
	 */
	private function context( mixed $context, string $source_id ): array|WP_Error {
		if ( null === $context || array() === $context ) {
			return array();
		}
		if ( is_object( $context ) ) {
			$context = get_object_vars( $context );
		}
		if ( ! is_array( $context ) || count( $context ) > self::CONTEXT_MAX_KEYS ) {
			return self::invalid_context();
		}
		$values = array();
		foreach ( $context as $key => $value ) {
			$key = is_string( $key ) ? trim( sanitize_text_field( $key ) ) : '';
			if ( '' === $key || mb_strlen( $key ) > self::CONTEXT_KEY_MAX || ( null !== $value && ! is_scalar( $value ) ) ) {
				return self::invalid_context();
			}
			$text = FormField::text( is_bool( $value ) ? ( $value ? 'yes' : 'no' ) : $value );
			if ( mb_strlen( $text ) > self::CONTEXT_VALUE_MAX ) {
				return self::invalid_context();
			}
			if ( '' === $text ) {
				continue;
			}
			$field          = new FormField( $key, $key, 'text', $text );
			$values[ $key ] = $this->personal->is_personal( $field, $source_id ) ? PersonalData::PROVIDED : PersonalData::scrub( $text );
		}
		return $values;
	}

	/**
	 * The error of an invalid context.
	 */
	private static function invalid_context(): WP_Error {
		return new WP_Error(
			'sortcapy_invalid_context',
			sprintf(
				/* translators: 1: most values, 2: longest key, 3: longest value. */
				__( 'The context holds at most %1$d values, each a text, number or yes/no under a key of at most %2$d characters, and at most %3$d characters long.', 'sortcapy' ),
				self::CONTEXT_MAX_KEYS,
				self::CONTEXT_KEY_MAX,
				self::CONTEXT_VALUE_MAX
			),
			array( 'status' => 400 )
		);
	}
}
