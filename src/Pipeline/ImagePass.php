<?php
/**
 * Classifies an item again with its images, in the background.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Pipeline;

use SortCapy\Db\DecisionRepository;
use SortCapy\Db\MetaMirror;
use SortCapy\Jev\RequestOptions;
use SortCapy\Plugin;
use SortCapy\Review\ReviewGuard;
use SortCapy\Settings\Settings;
use SortCapy\Sources\Images\SourceImages;
use SortCapy\Sources\Registry;

/**
 * Real time stays text only (owner decision of 2026-11-13, lot 20.3): a
 * visitor never waits for images, and the photos of a review only exist once
 * the comment does (photo plugins attach them after `pre_comment_approved`).
 * When a Source sends images and the active model reads them, every decision
 * on a stored object queues `sortcapy_images` with the decision ID only. In
 * the background the item is read again with its images and classified
 * again (15 s per attempt); the new decision replaces the text one, and a
 * confident one acts on the object as a review would
 * (Source::apply_images()): a review approved on its text whose photo is
 * spam goes to spam.
 *
 * Nothing happens when the item has no image after all, when a person or a
 * later decision has handled the object since, or when the call fails: the
 * text decision stands.
 */
final class ImagePass {

	/**
	 * Action Scheduler hook; its only argument is the decision identifier.
	 */
	public const HOOK = 'sortcapy_images';

	/**
	 * Right after the active model's background work (Scheduler: 5), before
	 * the shadow model (10).
	 */
	private const PRIORITY = 6;

	/**
	 * Builds the pass.
	 *
	 * @param Settings           $settings  Provider and model.
	 * @param Registry           $registry  Sources.
	 * @param SourceImages       $images    Images of an item.
	 * @param DecisionRepository $decisions Decisions table.
	 * @param MetaMirror         $meta      Meta mirror.
	 * @param RealtimeGate       $gate      Model call.
	 * @param ReviewGuard        $guard     Raised while the Source acts on the object.
	 * @param Shadow             $shadow    Shadow model.
	 */
	public function __construct(
		private Settings $settings,
		private Registry $registry,
		private SourceImages $images,
		private DecisionRepository $decisions,
		private MetaMirror $meta,
		private RealtimeGate $gate,
		private ReviewGuard $guard,
		private Shadow $shadow,
	) {
	}

	/**
	 * Queues the images pass for a decision just stored on its text.
	 *
	 * @param string   $source_id   Source identifier.
	 * @param int      $decision_id Stored decision.
	 * @param Decision $decision    The decision.
	 * @param int      $object_id   Object.
	 */
	public function offer( string $source_id, int $decision_id, Decision $decision, int $object_id ): bool {
		$source = $this->registry->get( $source_id );
		if ( null === $source || $decision_id <= 0 || $object_id <= 0 || $decision->images_sent > 0 || $decision->is_deferred() || null !== $decision->error_code ) {
			return false;
		}
		if ( $source->images_in_realtime() || ! $this->images->wanted( $source ) || ! $this->settings->model_profile()->images->sends() ) {
			return false;
		}

		$args = array( $decision_id );
		if ( Scheduler::action_scheduler_ready() ) {
			return as_enqueue_async_action( self::HOOK, $args, Plugin::ACTION_GROUP, false, self::PRIORITY ) > 0;
		}
		return true === wp_schedule_single_event( time(), self::HOOK, $args );
	}

	/**
	 * The pass itself (callback of sortcapy_images).
	 *
	 * @param mixed $decision_id Decision identifier (from the queue).
	 */
	public function run( mixed $decision_id ): void {
		$row    = is_numeric( $decision_id ) ? $this->decisions->find( (int) $decision_id ) : null;
		$source = null === $row ? null : $this->registry->get( (string) $row['source'] );
		if ( null === $row || null === $source || ! $this->registry->is_available( $source ) || ! empty( $row['reviewed_at'] ) ) {
			return;
		}
		$type = (string) $row['object_type'];
		$id   = (int) $row['object_id'];
		if ( $this->meta->read( $type, $id )['decision_id'] !== (int) $row['id'] ) {
			// A person, a recheck or a bulk job decided since.
			return;
		}

		$item = $source->load( $id );
		$item = null === $item ? null : $this->images->attach( $source, $item );
		if ( null === $item || array() === $item->images ) {
			return;
		}

		$this->gate->reset();
		$decision = $this->gate->decide( $source, $item, Decision::CONTEXT_IMAGES, new RequestOptions( timeout: 15.0, budget: 40.0, max_retries: 2 ) );
		if ( null === $decision || $decision->is_deferred() || 0 === $decision->images_sent ) {
			// No key, a failure, or no image the model could take: the text
			// decision stands.
			return;
		}

		$action      = $this->guard->run( static fn () => $source->apply_images( $decision, $item ) );
		$decision_id = $this->decisions->insert( $source->id(), $type, $id, $item->hash(), $decision, is_string( $action ) ? $action : null );
		if ( $this->meta->supports( $type ) ) {
			$this->meta->write( $type, $id, $decision_id, $decision, is_string( $action ) ? $action : null );
		}
		$this->shadow->offer( $decision_id, $decision, $id );
	}
}
