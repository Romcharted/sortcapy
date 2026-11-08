<?php
/**
 * Implicit feedback from forum moderation.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\Community;

use SortCapy\Db\DecisionRepository;
use SortCapy\Db\FeedbackRepository;
use SortCapy\Db\MetaMirror;
use SortCapy\Pipeline\Scheduler;
use SortCapy\Review\ReviewGuard;
use SortCapy\Sources\Registry;
use SortCapy\Sources\SourceSettingsStore;

/**
 * When a forum moderator approves or spams a topic or reply SortCapy
 * classified (bbPress' `bbp_approved_topic`, `bbp_spammed_topic` and their
 * `_reply` twins, fired by the moderation links on the forums and in
 * wp-admin), that is a label, recorded as for comments. Taking a message out
 * of the spam folder or trashing it says nothing about the category: it only
 * takes the message out of the review queue.
 *
 * SortCapy's own changes (asynchronous classification, review, bulk jobs)
 * and changes without a logged-in moderator are not feedback.
 */
final class ForumFeedback {

	/**
	 * Builds the listener.
	 *
	 * @param Registry            $registry  Sources.
	 * @param SourceSettingsStore $settings  Source settings.
	 * @param DecisionRepository  $decisions Decisions table.
	 * @param FeedbackRepository  $feedback  Feedback table.
	 * @param ReviewGuard         $guard     Raised while SortCapy changes a message.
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
	 * Adds the bbPress listeners.
	 */
	public function register(): void {
		$moves = array(
			'bbp_approved_topic'  => 'approve',
			'bbp_approved_reply'  => 'approve',
			'bbp_spammed_topic'   => 'spam',
			'bbp_spammed_reply'   => 'spam',
			'bbp_unspammed_topic' => 'unspam',
			'bbp_unspammed_reply' => 'unspam',
			'bbp_trashed_topic'   => 'trash',
			'bbp_trashed_reply'   => 'trash',
		);
		foreach ( $moves as $hook => $move ) {
			add_action(
				$hook,
				function ( $post_id = 0 ) use ( $move ): void {
					$this->on_move( $post_id, $move );
				}
			);
		}
	}

	/**
	 * A moderator moved a topic or reply.
	 *
	 * @param mixed  $post_id Post identifier (from a hook).
	 * @param string $move    approve, spam, unspam or trash.
	 */
	public function on_move( mixed $post_id, string $move ): void {
		if ( ! is_numeric( $post_id ) || doing_action( Scheduler::CLASSIFY_HOOK ) || $this->guard->active() ) {
			return;
		}
		$post_id = (int) $post_id;
		$user_id = get_current_user_id();
		if ( $post_id <= 0 || $user_id <= 0 || ! current_user_can( 'moderate', $post_id ) ) {
			return;
		}

		$decision_id = (int) get_post_meta( $post_id, MetaMirror::DECISION_ID, true );
		$row         = $decision_id > 0 ? $this->decisions->find( $decision_id ) : null;
		if ( null === $row || 'post' !== $row['object_type'] || $post_id !== (int) $row['object_id'] ) {
			return;
		}
		$source = $this->registry->get( (string) $row['source'] );
		if ( ! $source instanceof ForumsSource ) {
			return;
		}

		if ( empty( $row['reviewed_at'] ) ) {
			$this->decisions->mark_reviewed( $decision_id, $user_id );
		}
		if ( 'approve' !== $move && 'spam' !== $move ) {
			return;
		}
		$category = $this->settings->get( $source )->category_for_action( $move );
		if ( null !== $category ) {
			$this->feedback->record( $row, $category->id, FeedbackRepository::IMPLICIT_STATUS_CHANGE, $user_id );
		}
	}
}
