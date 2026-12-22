<?php
/**
 * Feedback table access.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Db;

// The plugin's own tables: no core API or object cache exists for them.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * One row per human signal about a decision: what the model predicted, what
 * the human chose, and whether they agree. No text, so it is kept forever and
 * is what calibrates the thresholds later.
 */
final class FeedbackRepository {

	public const IMPLICIT_STATUS_CHANGE = 'implicit_status_change';

	/**
	 * A reviewer agreed with the label (SortCapy > To review, the Comments
	 * screen, REST or WP-CLI).
	 */
	public const CONFIRMED = 'confirmed';

	/**
	 * A reviewer chose another label.
	 */
	public const CORRECTED = 'corrected';

	/**
	 * Records a signal about a decision row.
	 *
	 * @param array<string, mixed> $decision      Decision row (from DecisionRepository).
	 * @param string               $label         Category the human's action stands for.
	 * @param string               $feedback_type Kind of signal.
	 * @param int                  $user_id       Who acted (0 if unknown).
	 * @return int Row identifier, 0 on failure.
	 */
	public function record( array $decision, string $label, string $feedback_type, int $user_id ): int {
		global $wpdb;

		$predicted = isset( $decision['label'] ) && is_string( $decision['label'] ) ? $decision['label'] : null;
		$ok        = $wpdb->insert(
			Schema::feedback_table(),
			array(
				'decision_id'    => (int) $decision['id'],
				'source'         => (string) $decision['source'],
				'model'          => (string) $decision['model'],
				'prompt_version' => (string) $decision['prompt_version'],
				'predicted'      => $predicted,
				'label'          => $label,
				'confidence'     => isset( $decision['confidence'] ) && is_numeric( $decision['confidence'] ) ? (float) $decision['confidence'] : null,
				'is_correct'     => $predicted === $label ? 1 : 0,
				'feedback_type'  => $feedback_type,
				'user_id'        => $user_id > 0 ? $user_id : null,
				'created_at'     => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%f', '%d', '%s', '%d', '%s' )
		);
		return false === $ok ? 0 : (int) $wpdb->insert_id;
	}

	/**
	 * What people last answered about some decisions.
	 *
	 * @param int[] $decision_ids Decision row identifiers.
	 * @phpstan-param list<int> $decision_ids
	 * @return array<int, string> Category, by decision identifier.
	 */
	public function latest_labels( array $decision_ids ): array {
		global $wpdb;
		if ( array() === $decision_ids ) {
			return array();
		}
		$in   = implode( ', ', array_fill( 0, count( $decision_ids ), '%d' ) );
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in only holds %d placeholders.
				"SELECT decision_id, label FROM {$wpdb->prefix}sortcapy_feedback WHERE decision_id IN ( {$in} ) ORDER BY id ASC",
				$decision_ids
			),
			ARRAY_A
		);

		$labels = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$labels[ (int) $row['decision_id'] ] = (string) $row['label'];
		}
		return $labels;
	}

	/**
	 * Rows about one decision, oldest first.
	 *
	 * @param int $decision_id Decision row identifier.
	 * @return list<array<string, mixed>>
	 */
	public function for_decision( int $decision_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}sortcapy_feedback WHERE decision_id = %d ORDER BY id ASC", $decision_id ), ARRAY_A );
		return is_array( $rows ) ? array_values( $rows ) : array();
	}
}
