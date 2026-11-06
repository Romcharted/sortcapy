<?php
/**
 * Implicit feedback from role changes.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\Registrations;

use SortCapy\Db\DecisionRepository;
use SortCapy\Db\FeedbackRepository;
use SortCapy\Db\MetaMirror;
use SortCapy\Pipeline\Scheduler;
use SortCapy\Review\ReviewGuard;
use SortCapy\Sources\Registry;
use SortCapy\Sources\SourceSettingsStore;

/**
 * When an administrator gives a role to an account SortCapy classified, that
 * is a label: the account is a genuine one (the category whose action is
 * "allow"). Removing every role stands for the category whose action is
 * "no_role", if there is one. A feedback row of type implicit_status_change
 * records it, the decision is marked reviewed and background attempts stop.
 *
 * Changes made by SortCapy itself (after_store(), a review, a background
 * classification), saving a profile without changing the role, and changes
 * made by someone who may not promote this user are not feedback.
 */
final class UserFeedback {

	/**
	 * Builds the listener.
	 *
	 * @param Registry            $registry  Sources.
	 * @param SourceSettingsStore $settings  Source settings.
	 * @param DecisionRepository  $decisions Decisions table.
	 * @param FeedbackRepository  $feedback  Feedback table.
	 * @param MetaMirror          $meta      Meta mirror.
	 * @param ReviewGuard         $guard     Raised while SortCapy changes an object.
	 */
	public function __construct(
		private Registry $registry,
		private SourceSettingsStore $settings,
		private DecisionRepository $decisions,
		private FeedbackRepository $feedback,
		private MetaMirror $meta,
		private ReviewGuard $guard,
	) {
	}

	/**
	 * Callback of set_user_role (WP_User::set_role(), wp-includes/class-wp-user.php).
	 *
	 * @param mixed $user_id   User.
	 * @param mixed $role      New role ('' when every role was removed).
	 * @param mixed $old_roles Previous roles.
	 */
	public function on_set_role( mixed $user_id, mixed $role, mixed $old_roles ): void {
		if ( ! is_numeric( $user_id ) || ! is_string( $role ) || $this->guard->active() || doing_action( Scheduler::CLASSIFY_HOOK ) ) {
			return;
		}
		$user_id   = (int) $user_id;
		$old_roles = is_array( $old_roles ) ? $old_roles : array();
		if ( in_array( $role, $old_roles, true ) || ( '' === $role && array() === $old_roles ) ) {
			// Nothing changed (a profile saved with the same role).
			return;
		}
		$reviewer = get_current_user_id();
		if ( $reviewer <= 0 || ! current_user_can( 'promote_user', $user_id ) ) {
			return;
		}

		$decision_id = $this->meta->read( 'user', $user_id )['decision_id'];
		$row         = $decision_id > 0 ? $this->decisions->find( $decision_id ) : null;
		if ( null === $row || 'user' !== $row['object_type'] || $user_id !== (int) $row['object_id'] ) {
			return;
		}
		$source = $this->registry->get( (string) $row['source'] );
		if ( null === $source ) {
			return;
		}

		if ( empty( $row['reviewed_at'] ) ) {
			$this->decisions->mark_reviewed( $decision_id, $reviewer );
		}
		// A human handled the account: no more background attempts.
		$this->meta->clear_pending( 'user', $user_id );

		$category = $this->settings->get( $source )->category_for_action( '' === $role ? 'no_role' : 'allow' );
		if ( null !== $category ) {
			$this->feedback->record( $row, $category->id, FeedbackRepository::IMPLICIT_STATUS_CHANGE, $reviewer );
		}
	}
}
