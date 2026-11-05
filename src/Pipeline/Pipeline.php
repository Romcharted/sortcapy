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
use SortCapy\Sources\Hook;
use SortCapy\Sources\Item;
use SortCapy\Sources\Registry;
use SortCapy\Sources\Source;
use SortCapy\Sources\SourceSettingsStore;

/**
 * Adds the hooks declared by every available Source, and runs them while
 * the Source is enabled:
 *
 * - pre:  Source::extract() → RealtimeGate::decide() → Source::apply(). The
 *         decision waits in memory for the object to be created.
 * - post: Source::extract() identifies the object; the decision is written
 *         (table + meta mirror). A deferred decision marks the object as
 *         pending and queues an asynchronous attempt.
 *
 * Objects created without going through the pre stage (imports, order notes)
 * are left alone.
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
	 * Whether boot() already ran.
	 *
	 * @var bool
	 */
	private bool $booted = false;

	/**
	 * Builds the pipeline.
	 *
	 * @param Registry            $registry  Sources.
	 * @param SourceSettingsStore $settings  Source settings.
	 * @param RealtimeGate        $gate      Jev call.
	 * @param DecisionRepository  $decisions Decisions table.
	 * @param MetaMirror          $meta      Meta mirror.
	 * @param Scheduler           $scheduler Background queue.
	 * @param CircuitBreaker      $breaker   Global breaker.
	 */
	public function __construct(
		private Registry $registry,
		private SourceSettingsStore $settings,
		private RealtimeGate $gate,
		private DecisionRepository $decisions,
		private MetaMirror $meta,
		private Scheduler $scheduler,
		private CircuitBreaker $breaker,
	) {
	}

	/**
	 * Adds the hooks of every available Source, once. Whether the Source is
	 * enabled is read when the hook runs, so a change made during the request
	 * (or between tests) applies at once.
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		foreach ( $this->registry->all() as $source ) {
			if ( ! $this->registry->is_available( $source ) ) {
				continue;
			}
			foreach ( $source->hooks() as $hook ) {
				if ( Hook::PRE === $hook->stage ) {
					add_filter(
						$hook->name,
						fn ( ...$args ) => $this->pre( $source, $args ),
						$hook->priority,
						$hook->accepted_args
					);
				} else {
					add_action(
						$hook->name,
						function ( ...$args ) use ( $source ): void {
							$this->post( $source, $args );
						},
						$hook->priority,
						$hook->accepted_args
					);
				}
			}
		}//end foreach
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

		$decision = $this->gate->decide( $source, $item, Decision::CONTEXT_REALTIME );
		if ( null === $decision ) {
			return $value;
		}

		$applied = $source->apply( $decision, $item, $args );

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
		if ( null === $target || $target->object_id <= 0 ) {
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
		$this->meta->write( $type, $target->object_id, $decision_id, $decision, $entry['action'] );

		if ( $decision->is_deferred() ) {
			$this->meta->mark_pending( $type, $target->object_id, time() );
			$this->scheduler->enqueue( $source->id(), $target->object_id, (int) ceil( $this->breaker->remaining() ) );
		}
	}
}
