<?php
/**
 * Implicit feedback from term changes.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\Posts;

use SortCapy\Db\DecisionRepository;
use SortCapy\Db\FeedbackRepository;
use SortCapy\Db\MetaMirror;
use SortCapy\Pipeline\Scheduler;
use SortCapy\Review\ReviewGuard;
use SortCapy\Sources\Registry;
use SortCapy\Sources\SourceSettingsStore;
use WP_Term;

/**
 * When an editor changes the terms of a post SortCapy classified, that is a
 * label:
 *
 * - adding one of the offered terms says this term is right (the same
 *   signal twice in a row counts once);
 * - removing the term SortCapy chose, without adding another offered term,
 *   says "none of these".
 *
 * A feedback row of type implicit_status_change records it, the decision is
 * marked reviewed and background attempts stop. Terms set by SortCapy itself
 * (after_store(), a review, a background classification), saves that leave
 * the terms as they were, and changes by someone who may not edit the post
 * are not feedback.
 */
final class PostFeedback {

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
	 * Callback of set_object_terms (wp_set_object_terms(), wp-includes/taxonomy.php).
	 *
	 * @param mixed $object_id  Object.
	 * @param mixed $terms      Terms as given (unused).
	 * @param mixed $tt_ids     New term taxonomy identifiers.
	 * @param mixed $taxonomy   Taxonomy.
	 * @param mixed $append     Whether the terms were appended (no old ones are passed then).
	 * @param mixed $old_tt_ids Previous term taxonomy identifiers.
	 */
	public function on_set_terms( mixed $object_id, mixed $terms, mixed $tt_ids, mixed $taxonomy, mixed $append, mixed $old_tt_ids ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Hook signature.
		if ( ! is_numeric( $object_id ) || ! is_string( $taxonomy ) || $this->guard->active() || doing_action( Scheduler::CLASSIFY_HOOK ) ) {
			return;
		}
		$post_id = (int) $object_id;
		$new     = array_map( 'intval', is_array( $tt_ids ) ? $tt_ids : array() );
		$old     = array_map( 'intval', is_array( $old_tt_ids ) ? $old_tt_ids : array() );
		// With $append, core passes the appended terms and no old ones
		// (wp_set_object_terms(), taxonomy.php l. 2866-2877).
		$added   = true === $append ? $new : array_diff( $new, $old );
		$removed = true === $append ? array() : array_diff( $old, $new );
		if ( array() === $added && array() === $removed ) {
			return;
		}

		$reviewer = get_current_user_id();
		if ( $reviewer <= 0 || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$decision_id = $this->meta->read( 'post', $post_id )['decision_id'];
		$row         = $decision_id > 0 ? $this->decisions->find( $decision_id ) : null;
		if ( null === $row || 'post' !== $row['object_type'] || $post_id !== (int) $row['object_id'] ) {
			return;
		}
		$source = $this->registry->get( (string) $row['source'] );
		if ( ! $source instanceof TermsSource ) {
			return;
		}

		$offered = array();
		foreach ( $this->settings->get( $source )->categories as $category ) {
			$offered[ $category->id ] = true;
		}

		$label = null;
		foreach ( $added as $tt_id ) {
			$id = self::category_of( $tt_id, $taxonomy );
			if ( null !== $id && isset( $offered[ $id ] ) ) {
				$label = $id;
				break;
			}
		}
		if ( null === $label ) {
			$predicted = is_string( $row['label'] ?? null ) ? $row['label'] : '';
			foreach ( $removed as $tt_id ) {
				if ( '' !== $predicted && self::category_of( $tt_id, $taxonomy ) === $predicted ) {
					$label = TermsSource::NONE;
					break;
				}
			}
		}
		if ( null === $label || ! isset( $offered[ $label ] ) ) {
			return;
		}

		if ( empty( $row['reviewed_at'] ) ) {
			$this->decisions->mark_reviewed( $decision_id, $reviewer );
		}
		$this->meta->clear_pending( 'post', $post_id );

		// The same signal twice (a term appended again) counts once.
		$previous = $this->feedback->for_decision( $decision_id );
		$last     = end( $previous );
		if ( false !== $last && ( $last['label'] ?? null ) === $label ) {
			return;
		}
		$this->feedback->record( $row, $label, FeedbackRepository::IMPLICIT_STATUS_CHANGE, $reviewer );
	}

	/**
	 * Category identifier of a term taxonomy identifier.
	 *
	 * @param int    $tt_id    Term taxonomy identifier.
	 * @param string $taxonomy Taxonomy.
	 */
	private static function category_of( int $tt_id, string $taxonomy ): ?string {
		$term = get_term_by( 'term_taxonomy_id', $tt_id, $taxonomy );
		return $term instanceof WP_Term ? TermsSource::category_id( $term->term_id ) : null;
	}
}
