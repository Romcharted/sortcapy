<?php
/**
 * Confirmations, corrections and reclassification requests.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Review;

use SortCapy\Db\DecisionRepository;
use SortCapy\Db\FeedbackRepository;
use SortCapy\Db\MetaMirror;
use SortCapy\Pipeline\RealtimeGate;
use SortCapy\Pipeline\Scheduler;
use SortCapy\Sources\Registry;
use SortCapy\Sources\SourceSettingsStore;
use WP_Error;

/**
 * The one place where a human acts on a decision, whatever the screen (the
 * Comments list table, SortCapy > To review, REST, WP-CLI):
 *
 * - confirm:    the label is right. A `confirmed` feedback row is written and
 *               the category's action is applied (a held spam goes to spam).
 * - correct:    another category is right. A `corrected` feedback row is
 *               written (`confirmed` if it is the same label) and the new
 *               category's action is applied.
 * - reclassify: the object is classified again by Jev, in the background
 *               (Action Scheduler, the same queue as rechecks). Only the
 *               selected objects: bulk processing is SortCapy > Existing content.
 *
 * Callers check review_sortcapy and the nonce; the Source checks the object's
 * own capability (can_review()). Only the latest decision of an object can be
 * confirmed or corrected: an older one would apply an outdated label.
 */
final class Reviewer {

	public const CONFIRM    = 'confirm';
	public const CORRECT    = 'correct';
	public const RECLASSIFY = 'reclassify';

	/**
	 * Mirrored status of a reviewed object.
	 */
	public const STATUS_CONFIRMED = 'confirmed';
	public const STATUS_CORRECTED = 'corrected';

	/**
	 * Builds the reviewer.
	 *
	 * @param Registry            $registry  Sources.
	 * @param SourceSettingsStore $settings  Source settings.
	 * @param DecisionRepository  $decisions Decisions table.
	 * @param FeedbackRepository  $feedback  Feedback table.
	 * @param MetaMirror          $meta      Meta mirror.
	 * @param Scheduler           $scheduler Background queue.
	 * @param RealtimeGate        $gate      Whether a key is configured.
	 * @param ReviewGuard         $guard     Silences implicit feedback.
	 */
	public function __construct(
		private Registry $registry,
		private SourceSettingsStore $settings,
		private DecisionRepository $decisions,
		private FeedbackRepository $feedback,
		private MetaMirror $meta,
		private Scheduler $scheduler,
		private RealtimeGate $gate,
		private ReviewGuard $guard,
	) {
	}

	/**
	 * Every review action.
	 *
	 * @return list<string>
	 */
	public static function actions(): array {
		return array( self::CONFIRM, self::CORRECT, self::RECLASSIFY );
	}

	/**
	 * Acts on one decision.
	 *
	 * @param int         $decision_id Decision row.
	 * @param string      $action      confirm, correct or reclassify.
	 * @param string|null $label       Category, for correct.
	 * @param int         $user_id     Reviewer.
	 * @return array{decision_id: int, source: string, object_type: string, object_id: int, action: string, label: string|null, applied: string|null}|WP_Error
	 */
	public function review( int $decision_id, string $action, ?string $label, int $user_id ): array|WP_Error {
		$row = $this->decisions->find( $decision_id );
		if ( null === $row ) {
			return new WP_Error( 'sortcapy_decision_not_found', __( 'This decision does not exist.', 'sortcapy' ), array( 'status' => 404 ) );
		}

		$source = $this->registry->get( (string) $row['source'] );
		if ( null === $source ) {
			return new WP_Error( 'sortcapy_source_not_found', __( 'The source of this decision is not registered.', 'sortcapy' ), array( 'status' => 404 ) );
		}

		$type      = (string) $row['object_type'];
		$object_id = (int) $row['object_id'];
		if ( $object_id <= 0 ) {
			// A log of an entry nothing stored (Source API 1.4).
			return new WP_Error( 'sortcapy_nothing_to_review', __( 'This entry was not stored by its form plugin: there is nothing to review.', 'sortcapy' ), array( 'status' => 409 ) );
		}
		if ( ! $source->can_review( $object_id ) ) {
			return new WP_Error( 'sortcapy_review_forbidden', __( 'Sorry, you are not allowed to review this item.', 'sortcapy' ), array( 'status' => rest_authorization_required_code() ) );
		}

		$result = array(
			'decision_id' => $decision_id,
			'source'      => $source->id(),
			'object_type' => $type,
			'object_id'   => $object_id,
			'action'      => $action,
			'label'       => null,
			'applied'     => null,
		);

		if ( self::RECLASSIFY === $action ) {
			if ( ! $this->gate->is_configured() ) {
				return new WP_Error( 'sortcapy_no_key', __( 'Connect a provider in SortCapy > Settings before checking again.', 'sortcapy' ), array( 'status' => 409 ) );
			}
			$this->meta->mark_pending( $type, $object_id, time() );
			if ( ! $this->scheduler->enqueue( $source->id(), $object_id ) ) {
				return new WP_Error( 'sortcapy_queue_failed', __( 'The item could not be queued. Try again later.', 'sortcapy' ), array( 'status' => 500 ) );
			}
			return $result;
		}

		if ( self::CONFIRM !== $action && self::CORRECT !== $action ) {
			return new WP_Error( 'sortcapy_invalid_review_action', __( 'Unknown review action.', 'sortcapy' ), array( 'status' => 400 ) );
		}

		if ( $this->meta->read( $type, $object_id )['decision_id'] !== $decision_id ) {
			return new WP_Error( 'sortcapy_decision_outdated', __( 'This item was checked again since: reload the page to see its latest decision.', 'sortcapy' ), array( 'status' => 409 ) );
		}

		$predicted = isset( $row['label'] ) && is_string( $row['label'] ) ? $row['label'] : null;
		$chosen    = self::CONFIRM === $action ? $predicted : $label;
		if ( null === $chosen || '' === $chosen ) {
			return new WP_Error(
				self::CONFIRM === $action ? 'sortcapy_nothing_to_confirm' : 'sortcapy_label_required',
				self::CONFIRM === $action ? __( 'This item has no label to confirm: choose its category instead.', 'sortcapy' ) : __( 'Choose a category.', 'sortcapy' ),
				array( 'status' => 400 )
			);
		}

		$category = $this->settings->get( $source )->category( $chosen );
		if ( null === $category ) {
			return new WP_Error( 'sortcapy_invalid_label', __( 'This category does not exist for this source.', 'sortcapy' ), array( 'status' => 400 ) );
		}

		$applied = $this->guard->run( static fn (): ?string => $source->apply_category( $category, $object_id ) );

		$type_of_feedback = $predicted === $category->id ? FeedbackRepository::CONFIRMED : FeedbackRepository::CORRECTED;
		$this->feedback->record( $row, $category->id, $type_of_feedback, $user_id );
		$this->decisions->mark_reviewed( $decision_id, $user_id );
		$this->meta->write_review(
			$type,
			$object_id,
			$category->id,
			FeedbackRepository::CONFIRMED === $type_of_feedback ? self::STATUS_CONFIRMED : self::STATUS_CORRECTED,
			$applied
		);
		// A human decided: no more background attempts.
		$this->meta->clear_pending( $type, $object_id );

		$result['label']   = $category->id;
		$result['applied'] = $applied;
		return $result;
	}
}
