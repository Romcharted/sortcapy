<?php
/**
 * Real-time pipeline.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Pipeline;

use SortCapy\Db\DecisionRepository;
use SortCapy\Db\MetaMirror;
use SortCapy\Jev\CircuitBreaker;
use SortCapy\Review\ReviewGuard;
use SortCapy\Sources\Hook;
use SortCapy\Sources\Images\SourceImages;
use SortCapy\Sources\Item;
use SortCapy\Sources\Source;
use SortCapy\Sources\SourceSettingsStore;

/**
 * Runs the hooks declared by the Sources (Plugin adds them for every
 * available Source; nothing happens while a Source is disabled):
 *
 * - pre:  Source::extract() → RealtimeGate::decide() → Source::apply(). The
 *         decision waits in memory for the object to be created.
 * - post: Source::extract() identifies the object; the decision is written
 *         (table + meta mirror) and Source::after_store() acts on the new
 *         object (Source API 1.2). A deferred decision marks the object as
 *         pending and queues an asynchronous attempt.
 *
 * Objects created without going through the pre stage (imports, order notes)
 * are left alone. A post-stage Item with object_id 0 (Source API 1.4: a form
 * plugin that stores nothing) is recorded as a log row; objects without a
 * meta table are recorded without mirror or new attempt.
 */
final class Pipeline {

	/**
	 * Pre-stage decisions waiting for their object, keyed by Source and
	 * correlation key (a list: two identical submissions in one request).
	 *
	 * @var array<string, list<array{item: Item, decision: Decision, action: string|null}>>
	 */
	private array $waiting = array();


	/**
	 * Builds the pipeline.
	 *
	 * @param SourceSettingsStore $settings  Source settings.
	 * @param RealtimeGate        $gate      Jev call.
	 * @param DecisionRepository  $decisions Decisions table.
	 * @param MetaMirror          $meta      Meta mirror.
	 * @param Scheduler           $scheduler Background queue.
	 * @param CircuitBreaker      $breaker   Global breaker.
	 * @param ReviewGuard         $guard     Raised while the Source acts on the new object.
	 * @param Shadow              $shadow    Shadow model (lot 20.2).
	 * @param SourceImages        $images    Images of an item (lot 20.3).
	 * @param ImagePass           $pass      The background images pass (lot 20.3).
	 */
	public function __construct(
		private SourceSettingsStore $settings,
		private RealtimeGate $gate,
		private DecisionRepository $decisions,
		private MetaMirror $meta,
		private Scheduler $scheduler,
		private CircuitBreaker $breaker,
		private ReviewGuard $guard,
		private Shadow $shadow,
		private SourceImages $images,
		private ImagePass $pass,
	) {
	}

	/**
	 * Pre stage: returns the filter value.
	 *
	 * @param Source       $source Source.
	 * @param array<mixed> $args   Filter arguments.
	 * @return mixed
	 */
	public function pre( Source $source, array $args ): mixed {
		$value = $args[0] ?? null;
		if ( ! $this->settings->get( $source )->enabled ) {
			return $value;
		}
		$item = $source->extract( Hook::PRE, $args );
		if ( null === $item || $item->trusted || array() === $item->state ) {
			return $value;
		}
		if ( $source->images_in_realtime() ) {
			// Files that are gone once the request ends (Contact Form 7).
			$item = $this->images->attach( $source, $item );
		}

		$decision = $this->gate->decide( $source, $item, Decision::CONTEXT_REALTIME );
		if ( null === $decision ) {
			return $value;
		}

		$applied = $source->apply( $decision, $item, $args );

		if ( $applied->is_final ) {
			// Nothing follows (Source API 1.4): the row is a log of object 0.
			$this->decisions->insert( $source->id(), $source->object_type(), 0, $item->hash(), $decision, $applied->action );
			return $applied->value;
		}

		// Core runs the filter twice for one comment: keep one waiting entry.
		$key   = $source->id() . '|' . $item->correlation;
		$queue = $this->waiting[ $key ] ?? array();
		$entry = array(
			'item'     => $item,
			'decision' => $decision,
			'action'   => $applied->action,
		);
		$last  = array_key_last( $queue );
		if ( null !== $last && $queue[ $last ]['item']->hash() === $item->hash() ) {
			$queue[ $last ] = $entry;
		} else {
			$queue[] = $entry;
		}
		$this->waiting[ $key ] = $queue;

		return $applied->value;
	}

	/**
	 * Post stage: records the decision about the new object.
	 *
	 * @param Source       $source Source.
	 * @param array<mixed> $args   Action arguments.
	 */
	public function post( Source $source, array $args ): void {
		$target = $source->extract( Hook::POST, $args );
		if ( null === $target || $target->object_id < 0 ) {
			return;
		}

		$key = $source->id() . '|' . $target->correlation;
		if ( empty( $this->waiting[ $key ] ) ) {
			return;
		}
		$entry = array_shift( $this->waiting[ $key ] );

		$type        = $source->object_type();
		$decision    = $entry['decision'];
		$decision_id = $this->decisions->insert( $source->id(), $type, $target->object_id, $entry['item']->hash(), $decision, $entry['action'] );
		// Object 0: nothing was stored (Source API 1.4), the row is a log.
		$mirrored = $target->object_id > 0 && $this->meta->supports( $type );
		if ( $mirrored ) {
			$this->meta->write( $type, $target->object_id, $decision_id, $decision, $entry['action'] );
		}
		$this->guard->run( static fn () => $source->after_store( $decision, $target, $entry['action'] ) );
		// With an images pass to come, the shadow model compares with its
		// decision instead of the text one.
		if ( ! $this->pass->offer( $source->id(), $decision_id, $decision, $target->object_id ) ) {
			$this->shadow->offer( $decision_id, $decision, $target->object_id );
		}

		if ( $mirrored && $decision->is_deferred() ) {
			$this->meta->mark_pending( $type, $target->object_id, time() );
			$this->scheduler->enqueue( $source->id(), $target->object_id, (int) ceil( $this->breaker->remaining() ) );
		}
	}
}
