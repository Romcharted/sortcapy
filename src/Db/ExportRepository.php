<?php
/**
 * Rows of the labelled dataset.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Db;

// The plugin's own tables: no core API or object cache exists for them.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Reads the feedback table (kept without limit, holds no text), joined to the
 * decision while it still exists. Only the columns of the export are
 * selected: never the text, the object identifier or hash, the raw answers,
 * nor who reviewed.
 */
final class ExportRepository {

	/**
	 * One page of rows, by ascending feedback identifier.
	 *
	 * @param int         $after        Last feedback identifier already read.
	 * @param int         $limit        Rows per page.
	 * @param bool        $all_feedback Every feedback row, instead of the latest of each decision.
	 * @param string|null $source       Only this Source.
	 * @param string|null $since        UTC datetime (feedback date), included.
	 * @param string|null $until        UTC datetime (feedback date), excluded.
	 * @return list<array<string, string|null>>
	 */
	public function page( int $after, int $limit, bool $all_feedback, ?string $source, ?string $since, ?string $until ): array {
		global $wpdb;
		$latest = $all_feedback ? '' : "LEFT JOIN {$wpdb->prefix}sortcapy_feedback g ON g.decision_id = f.decision_id AND f.decision_id > 0 AND g.id > f.id";
		$where  = $all_feedback ? 'f.id > %d' : 'g.id IS NULL AND f.id > %d';
		$args   = array( $after );
		if ( null !== $source ) {
			$where .= ' AND f.source = %s';
			$args[] = $source;
		}
		if ( null !== $since ) {
			$where .= ' AND f.created_at >= %s';
			$args[] = $since;
		}
		if ( null !== $until ) {
			$where .= ' AND f.created_at < %s';
			$args[] = $until;
		}
		$args[] = $limit;

		$sql = "SELECT f.id AS feedback_id, f.decision_id, d.created_at AS decided_at, f.created_at AS feedback_at, f.source, d.object_type, d.context, d.provider, f.model, f.prompt_version, f.predicted, f.confidence, d.status, d.applied_action, f.label AS human_label, f.is_correct, f.feedback_type, d.cost_nanos, d.latency_ms
			FROM {$wpdb->prefix}sortcapy_feedback f
			{$latest}
			LEFT JOIN {$wpdb->prefix}sortcapy_decisions d ON d.id = f.decision_id AND f.decision_id > 0
			WHERE {$where}
			ORDER BY f.id ASC
			LIMIT %d";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Placeholders only; the joins and conditions are constants.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$args ), ARRAY_A );
		return is_array( $rows ) ? array_values( $rows ) : array();
	}
}
