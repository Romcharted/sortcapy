<?php
/**
 * Confidence histograms of a Source, for the calibration.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Db;

// The plugin's own tables: no core API or object cache exists for them.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Counts per predicted category and confidence bin of 0.01 (bin 0 to 99; a
 * confidence of 1.0 falls in bin 99):
 *
 * - from the feedback table, the latest row of each decision (as the
 *   Dashboard's accuracy), with how many were right: what humans checked;
 * - from the decisions table, every answered decision: what the thresholds
 *   act on.
 */
final class CalibrationRepository {

	/**
	 * Checked answers per category and bin.
	 *
	 * @param string $source Source identifier.
	 * @param string $since  UTC datetime (date of the feedback).
	 * @return array<string, array<int, array{total: int, correct: int, confidence_sum: float}>> category => bin => counts
	 */
	public function feedback_bins( string $source, string $since ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT f.predicted, LEAST( FLOOR( f.confidence * 100 ), 99 ) AS bin, COUNT(*) AS total, SUM( f.is_correct ) AS correct, SUM( f.confidence ) AS confidence_sum
				FROM {$wpdb->prefix}sortcapy_feedback f
				LEFT JOIN {$wpdb->prefix}sortcapy_feedback g ON g.decision_id = f.decision_id AND f.decision_id > 0 AND g.id > f.id
				WHERE g.id IS NULL AND f.source = %s AND f.predicted IS NOT NULL AND f.confidence IS NOT NULL AND f.created_at >= %s
				GROUP BY f.predicted, bin",
				$source,
				$since
			),
			ARRAY_A
		);

		$bins = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$bins[ (string) $row['predicted'] ][ (int) $row['bin'] ] = array(
				'total'          => (int) $row['total'],
				'correct'        => (int) $row['correct'],
				'confidence_sum' => (float) $row['confidence_sum'],
			);
		}
		return $bins;
	}

	/**
	 * Answered decisions per category and bin.
	 *
	 * @param string $source Source identifier.
	 * @param string $since  UTC datetime.
	 * @return array<string, array<int, int>> category => bin => decisions
	 */
	public function decision_bins( string $source, string $since ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT label, LEAST( FLOOR( confidence * 100 ), 99 ) AS bin, COUNT(*) AS total
				FROM {$wpdb->prefix}sortcapy_decisions
				WHERE source = %s AND created_at >= %s AND status <> 'error' AND label IS NOT NULL AND confidence IS NOT NULL
				GROUP BY label, bin",
				$source,
				$since
			),
			ARRAY_A
		);

		$bins = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$bins[ (string) $row['label'] ][ (int) $row['bin'] ] = (int) $row['total'];
		}
		return $bins;
	}
}
