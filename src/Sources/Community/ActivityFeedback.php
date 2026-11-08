<?php
/**
 * Implicit feedback from activity moderation.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\Community;

use BP_Activity_Activity;
use SortCapy\Db\DecisionRepository;
use SortCapy\Db\FeedbackRepository;
use SortCapy\Db\MetaMirror;
use SortCapy\Pipeline\Scheduler;
use SortCapy\Review\ReviewGuard;
use SortCapy\Sources\Registry;
use SortCapy\Sources\SourceSettingsStore;

/**
 * When a community moderator marks an activity SortCapy classified as spam,
 * or as not spam (BuddyPress' `bp_activity_mark_as_spam` and
 * `bp_activity_mark_as_ham`, source `by_a_person`: the Activity screen and
 * the "Spam" link of the streams), that is a label, recorded as for comments.
 * Either way the activity is no longer "held for review": a human decided.
 *
 * SortCapy's own changes use the source `sortcapy` and are not feedback.
 */
final class ActivityFeedback {

	/**
	 * Builds the listener.
	 *
	 * @param Registry            $registry  Sources.
	 * @param SourceSettingsStore $settings  Source settings.
	 * @param DecisionRepository  $decisions Decisions table.
	 * @param FeedbackRepository  $feedback  Feedback table.
	 * @param ReviewGuard         $guard     Raised while SortCapy changes an activity.
	 */
	public function __construct(
		private Registry $registry,
		private SourceSettingsStore $settings,
		private DecisionRepository $decisions,
		private FeedbackRepository $feedback,
		private ReviewGuard $guard,
	) {
	}

	/**
	 * Adds the BuddyPress listeners.
	 */
	public function register(): void {
		add_action(
			'bp_activity_mark_as_spam',
			function ( $activity = null, $source = '' ): void {
				$this->on_mark( $activity, $source, 'spam' );
			},
			10,
			2
		);
		add_action(
			'bp_activity_mark_as_ham',
			function ( $activity = null, $source = '' ): void {
				$this->on_mark( $activity, $source, 'approve' );
			},
			10,
			2
		);
	}

	/**
	 * A moderator marked an activity.
	 *
	 * @param mixed  $activity Activity (from a hook).
	 * @param mixed  $source   by_a_person, by_akismet or sortcapy.
	 * @param string $action   spam or approve.
	 */
	public function on_mark( mixed $activity, mixed $source, string $action ): void {
		if ( ! $activity instanceof BP_Activity_Activity || 'by_a_person' !== $source || doing_action( Scheduler::CLASSIFY_HOOK ) || $this->guard->active() ) {
			return;
		}
		$activity_id = (int) $activity->id;
		$user_id     = get_current_user_id();
		if ( $activity_id <= 0 || $user_id <= 0 || ! current_user_can( 'bp_moderate' ) ) {
			return;
		}

		bp_activity_delete_meta( $activity_id, ActivitySource::HELD );

		$decision_id = (int) bp_activity_get_meta( $activity_id, MetaMirror::DECISION_ID, true );
		$row         = $decision_id > 0 ? $this->decisions->find( $decision_id ) : null;
		if ( null === $row || 'activity' !== $row['object_type'] || $activity_id !== (int) $row['object_id'] ) {
			return;
		}
		$sortcapy_source = $this->registry->get( (string) $row['source'] );
		if ( ! $sortcapy_source instanceof ActivitySource ) {
			return;
		}
		if ( empty( $row['reviewed_at'] ) ) {
			$this->decisions->mark_reviewed( $decision_id, $user_id );
		}
		$category = $this->settings->get( $sortcapy_source )->category_for_action( $action );
		if ( null !== $category ) {
			$this->feedback->record( $row, $category->id, FeedbackRepository::IMPLICIT_STATUS_CHANGE, $user_id );
		}
	}
}
