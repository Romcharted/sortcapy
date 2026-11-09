<?php
/**
 * Aggregates over the decisions and feedback tables.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Db;

// The plugin's own tables: no core API or object cache exists for them.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Every figure is computed from the tables, never from counters that could
 * drift (research report § 6). Volume, statuses, cost and errors are read
 * from the daily groups since lot 15 (Stats\PeriodGroups); what remains here
 * reads the feedback table and the exact latency of raw decisions.
 *
 * Accuracy uses the latest feedback row of each decision: a reviewer who
 * changes their mind, or a moderator who later undoes a confirmed decision,
 * counts once, with their last word. Rows detached from an erased decision
 * (decision_id 0) each count on their own. Feedback about failed attempts (no
 * prediction) is a label but not a measure of the model, so it is left out.
 */
final class StatsRepository {

	/**
	 * Latency percentiles of the answered calls (nearest-rank method:
	 * the smallest value with at least p % of the samples at or below it).
	 *
	 * @param string $since UTC datetime.
	 * @return array{p50: int|null, p95: int|null, samples: int}
	 */
	public function latency( string $since ): array {
		global $wpdb;
		$samples = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}sortcapy_decisions WHERE status <> 'error' AND latency_ms IS NOT NULL AND created_at >= %s", $since ) );
		if ( 0 === $samples ) {
			return array(
				'p50'     => null,
				'p95'     => null,
				'samples' => 0,
			);
		}

		$at = static function ( int $offset ) use ( $wpdb, $since ): int {
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT latency_ms FROM {$wpdb->prefix}sortcapy_decisions WHERE status <> 'error' AND latency_ms IS NOT NULL AND created_at >= %s ORDER BY latency_ms ASC LIMIT 1 OFFSET %d", $since, $offset ) );
		};

		return array(
			'p50'     => $at( self::rank( $samples, 0.5 ) ),
			'p95'     => $at( self::rank( $samples, 0.95 ) ),
			'samples' => $samples,
		);
	}

	/**
	 * Zero-based offset of the p-th percentile in n sorted samples
	 * (nearest rank: ceil( p × n ) − 1).
	 *
	 * @param int   $samples Number of samples (1 or more).
	 * @param float $p       Percentile, between 0 and 1.
	 */
	public static function rank( int $samples, float $p ): int {
		return max( 0, min( $samples - 1, (int) ceil( round( $p * $samples, 6 ) ) - 1 ) );
	}

	/**
	 * Agreement between the model and the humans per Source, model and
	 * prompt version, from the latest feedback row of each decision.
	 *
	 * @param string      $since UTC datetime (date of the feedback).
	 * @param string|null $until UTC datetime, excluded (lot 15: before / after a model change).
	 * @return list<array{source: string, model: string, prompt_version: string, feedback: int, correct: int}>
	 */
	public function accuracy( string $since, ?string $until = null ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT f.source, f.model, f.prompt_version, COUNT(*) AS total, SUM( f.is_correct ) AS correct
				FROM {$wpdb->prefix}sortcapy_feedback f
				LEFT JOIN {$wpdb->prefix}sortcapy_feedback g ON g.decision_id = f.decision_id AND f.decision_id > 0 AND g.id > f.id
				WHERE g.id IS NULL AND f.predicted IS NOT NULL AND f.created_at >= %s AND f.created_at < %s
				GROUP BY f.source, f.model, f.prompt_version
				ORDER BY f.source, total DESC, f.model, f.prompt_version",
				$since,
				$until ?? '9999-12-31 23:59:59'
			),
			ARRAY_A
		);

		$groups = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$groups[] = array(
				'source'         => (string) $row['source'],
				'model'          => (string) $row['model'],
				'prompt_version' => (string) $row['prompt_version'],
				'feedback'       => (int) $row['total'],
				'correct'        => (int) $row['correct'],
			);
		}
		return $groups;
	}

	/**
	 * Calibration: for each confidence band of 0.1, how often the model was
	 * right (latest feedback row of each decision). A confidence of 1.0 falls
	 * in the 0.9 band.
	 *
	 * @param string $since UTC datetime (date of the feedback).
	 * @return array<int, array{feedback: int, correct: int, mean_confidence: float}> band (0 to 9) => figures
	 */
	public function calibration( string $since ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT LEAST( FLOOR( f.confidence * 10 ), 9 ) AS band, COUNT(*) AS total, SUM( f.is_correct ) AS correct, AVG( f.confidence ) AS mean
				FROM {$wpdb->prefix}sortcapy_feedback f
				LEFT JOIN {$wpdb->prefix}sortcapy_feedback g ON g.decision_id = f.decision_id AND f.decision_id > 0 AND g.id > f.id
				WHERE g.id IS NULL AND f.predicted IS NOT NULL AND f.confidence IS NOT NULL AND f.created_at >= %s
				GROUP BY band
				ORDER BY band",
				$since
			),
			ARRAY_A
		);

		$bands = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$bands[ (int) $row['band'] ] = array(
				'feedback'        => (int) $row['total'],
				'correct'         => (int) $row['correct'],
				'mean_confidence' => round( (float) $row['mean'], 4 ),
			);
		}
		return $bands;
	}
}
