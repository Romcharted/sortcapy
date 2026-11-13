<?php
/**
 * Asynchronous classification of items held during an outage.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Pipeline;

use SortCapy\Db\DecisionRepository;
use SortCapy\Db\MetaMirror;
use SortCapy\Jev\CircuitBreaker;
use SortCapy\Sources\Images\SourceImages;
use SortCapy\Sources\Registry;
use SortCapy\Sources\SourceSettingsStore;

/**
 * Runs `sortcapy_classify` (Action Scheduler or WP-Cron) and the recurring
 * `sortcapy_recheck_pending` sweep, after Akismet's cron_recheck():
 *
 * - only objects still marked pending are classified; once a decision is
 *   applied, or a moderator acted, the mark is gone;
 * - a failure is recorded and retried later: 1, 2, 4… minutes up to one hour,
 *   or when the circuit breaker closes;
 * - after 15 days the item is left on hold for a human and no longer retried.
 *
 * Nothing here ever approves an item because the API failed: the item stays
 * where the real-time fallback put it (on hold).
 */
final class Reclassifier {

	public const MAX_AGE = 15 * DAY_IN_SECONDS;

	public const SWEEP_BATCH = 100;

	public const RESOLVED_ACTION = 'sortcapy/pending_resolved';

	/**
	 * Items whose attempt is younger than this are not re-queued by the sweep:
	 * their first attempt is probably still in the queue.
	 */
	public const SWEEP_GRACE = 600;

	/**
	 * Builds the reclassifier.
	 *
	 * @param Registry            $registry  Sources.
	 * @param SourceSettingsStore $settings  Source settings.
	 * @param RealtimeGate        $gate      Jev call.
	 * @param DecisionRepository  $decisions Decisions table.
	 * @param MetaMirror          $meta      Meta mirror.
	 * @param Scheduler           $scheduler Queue.
	 * @param CircuitBreaker      $breaker   Global breaker.
	 * @param Shadow              $shadow    Shadow model (lot 20.2).
	 * @param SourceImages        $images    Images of an item (lot 20.3).
	 */
	public function __construct(
		private Registry $registry,
		private SourceSettingsStore $settings,
		private RealtimeGate $gate,
		private DecisionRepository $decisions,
		private MetaMirror $meta,
		private Scheduler $scheduler,
		private CircuitBreaker $breaker,
		private Shadow $shadow,
		private SourceImages $images,
	) {
	}

	/**
	 * One attempt (callback of sortcapy_classify). Arguments come from the
	 * queue, so they are coerced rather than trusted.
	 *
	 * @param mixed $source_id Source identifier.
	 * @param mixed $object_id Object identifier.
	 */
	public function run( mixed $source_id, mixed $object_id ): void {
		$source = is_string( $source_id ) ? $this->registry->get( $source_id ) : null;
		$id     = is_numeric( $object_id ) ? (int) $object_id : 0;
		if ( null === $source || $id <= 0 || ! $this->registry->is_available( $source ) ) {
			return;
		}

		$type = $source->object_type();
		// Objects without a meta table (Source API 1.4) are never marked
		// pending: an attempt comes from a reviewer's "Reclassify" and is
		// made once.
		$mirrored = $this->meta->supports( $type );
		$since    = $this->meta->pending_since( $type, $id );
		if ( $mirrored && 0 === $since ) {
			return;
		}
		if ( $mirrored && time() - $since > self::MAX_AGE ) {
			// Left on hold for a human; no more retries.
			$this->meta->clear_pending( $type, $id );
			$this->resolved( $source->id(), $id );
			return;
		}

		$item = $source->load( $id );
		if ( null === $item ) {
			$this->meta->clear_pending( $type, $id );
			return;
		}
		// In the background, the images go with the text at once (lot 20.3).
		$item = $this->images->attach( $source, $item );

		$this->gate->reset();
		$decision = $this->gate->decide( $source, $item, Decision::CONTEXT_RECHECK );
		if ( null === $decision ) {
			// The key was removed: try again later, the item stays on hold.
			$this->scheduler->enqueue( $source->id(), $id, HOUR_IN_SECONDS, true );
			return;
		}

		if ( $decision->is_deferred() ) {
			// The mirror follows the latest row, so the review queue and the
			// list table agree on which decision a reviewer acts on.
			$failed_id = $this->decisions->insert( $source->id(), $type, $id, $item->hash(), $decision, null );
			if ( ! $mirrored ) {
				return;
			}
			$this->meta->write( $type, $id, $failed_id, $decision, null );
			$attempts = $this->meta->add_attempt( $type, $id );
			$wait     = max( (int) ceil( $this->breaker->remaining() ), self::backoff( $attempts ) );
			$this->scheduler->enqueue( $source->id(), $id, $wait, true );
			return;
		}

		$action      = $source->apply_later( $decision, $item );
		$decision_id = $this->decisions->insert( $source->id(), $type, $id, $item->hash(), $decision, $action );
		$this->meta->write( $type, $id, $decision_id, $decision, $action );
		$this->meta->clear_pending( $type, $id );
		$this->resolved( $source->id(), $id );
		$this->shadow->offer( $decision_id, $decision, $id );
	}

	/**
	 * Announces that an item no longer waits for a background decision
	 * (classified, or left on hold after MAX_AGE). The Comments Source sends
	 * the moderation e-mail it held back during the outage.
	 *
	 * @param string $source_id Source identifier.
	 * @param int    $object_id Object identifier.
	 */
	private function resolved( string $source_id, int $object_id ): void {
		/**
		 * Fires when an item held during an outage stops waiting for SortCapy.
		 *
		 * @param string $source_id Source identifier.
		 * @param int    $object_id Object identifier.
		 */
		do_action( 'sortcapy/pending_resolved', $source_id, $object_id );
	}

	/**
	 * Re-queues pending items whose attempt was lost (sortcapy_recheck_pending).
	 */
	public function sweep(): void {
		foreach ( $this->registry->all() as $source ) {
			if ( ! $this->registry->is_available( $source ) || ! $this->settings->get( $source )->enabled ) {
				continue;
			}
			$ids = $this->meta->pending_ids( $source->object_type(), time() - self::SWEEP_GRACE, self::SWEEP_BATCH );
			foreach ( $ids as $id ) {
				$this->scheduler->enqueue( $source->id(), $id, (int) ceil( $this->breaker->remaining() ) );
			}
		}
	}

	/**
	 * Delay before the next attempt: 60 s doubled per failure, at most 1 h.
	 *
	 * @param int $attempts Failed attempts so far (1 or more).
	 */
	public static function backoff( int $attempts ): int {
		$attempts = max( 1, min( $attempts, 7 ) );
		return (int) min( HOUR_IN_SECONDS, 60 * ( 2 ** ( $attempts - 1 ) ) );
	}
}
