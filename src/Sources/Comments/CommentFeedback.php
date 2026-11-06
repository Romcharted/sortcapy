<?php
/**
 * Implicit feedback from comment moderation.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\Comments;

use SortCapy\Db\DecisionRepository;
use SortCapy\Db\FeedbackRepository;
use SortCapy\Db\MetaMirror;
use SortCapy\Pipeline\Scheduler;
use SortCapy\Review\ReviewGuard;
use SortCapy\Sources\Registry;
use SortCapy\Sources\SourceSettingsStore;
use WP_Comment;

/**
 * When a moderator approves or spams a comment SortCapy classified, that is a
 * label: a feedback row of type implicit_status_change records what the model
 * predicted and what the human chose, as Akismet records its
 * status-changed-{status} events. Approve stands for the category whose
 * action is "approve", spam for the one whose action is "spam"; other moves
 * (hold, trash) say nothing about the category and are ignored.
 *
 * Approving, spamming or trashing also takes the comment out of the review
 * queue: a moderator handled it.
 *
 * Changes made by SortCapy itself (asynchronous classification), by a review
 * (the explicit feedback row already records it) or without a logged-in
 * moderator (cron, imports) are not feedback.
 */
final class CommentFeedback {

	/**
	 * Builds the listener.
	 *
	 * @param Registry            $registry  Sources.
	 * @param SourceSettingsStore $settings  Source settings.
	 * @param DecisionRepository  $decisions Decisions table.
	 * @param FeedbackRepository  $feedback  Feedback table.
	 * @param ReviewGuard         $guard     Raised while a review is applied.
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
	 * Callback of transition_comment_status. Arguments come from a hook, so
	 * they are checked rather than typed.
	 *
	 * @param mixed $new_status New status.
	 * @param mixed $old_status Old status.
	 * @param mixed $comment    Comment.
	 */
	public function on_transition( mixed $new_status, mixed $old_status, mixed $comment ): void {
		if ( ! $comment instanceof WP_Comment || $new_status === $old_status || doing_action( Scheduler::CLASSIFY_HOOK ) || $this->guard->active() ) {
			return;
		}
		$user_id = get_current_user_id();
		if ( $user_id <= 0 || ! current_user_can( 'moderate_comments' ) ) {
			return;
		}

		$action = match ( $new_status ) {
			'approved' => 'approve',
			'spam'     => 'spam',
			'trash'    => 'trash',
			default    => null,
		};
		if ( null === $action ) {
			return;
		}

		$comment_id  = (int) $comment->comment_ID;
		$decision_id = (int) get_comment_meta( $comment_id, MetaMirror::DECISION_ID, true );
		$row         = $decision_id > 0 ? $this->decisions->find( $decision_id ) : null;
		if ( null === $row || 'comment' !== $row['object_type'] || $comment_id !== (int) $row['object_id'] ) {
			return;
		}

		if ( empty( $row['reviewed_at'] ) ) {
			$this->decisions->mark_reviewed( $decision_id, $user_id );
		}

		$source = $this->registry->get( (string) $row['source'] );
		if ( null === $source || 'trash' === $action ) {
			return;
		}
		$category = $this->settings->get( $source )->category_for_action( $action );
		if ( null === $category ) {
			return;
		}

		$this->feedback->record( $row, $category->id, FeedbackRepository::IMPLICIT_STATUS_CHANGE, $user_id );
	}
}
