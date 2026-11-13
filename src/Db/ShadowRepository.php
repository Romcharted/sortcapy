<?php
/**
 * Shadow table access.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Db;

// The plugin's own tables: no core API or object cache exists for them.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * One row per item the shadow model classified again (or skipped), tied to
 * the decision it is compared with (lot 20.2). Nothing here ever acts: the
 * rows are only read by the Quality screen, the privacy tools and the purge.
 * Every write is bounded (LIMIT).
 *
 * @phpstan-type ShadowRow array{decision_id: int, source: string, object_type: string, object_id: int, provider: string, requested_model: string, model: string, prompt_version: string, label: ?string, confidence: ?float, would_status: ?string, answers: ?string, input_tokens: int, output_tokens: int, cost_nanos: int, latency_ms: ?int, error_code: ?string, images_sent?: int}
 * @phpstan-type Pair array{id: int, source: string, provider: string, requested_model: string, model: string, label: ?string, confidence: ?float, would_status: ?string, latency_ms: ?int, cost_nanos: int, error_code: ?string, created_at: string, images_sent: int, active_images_sent: int, active_provider: string, active_model: string, active_label: ?string, active_confidence: ?float, active_status: string, active_latency_ms: ?int, active_cost_nanos: int, human: ?string}
 */
final class ShadowRepository {

	/**
	 * Records a shadow answer, or why there is none.
	 *
	 * @param array<string, mixed> $row Columns (see ShadowRow).
	 * @phpstan-param ShadowRow $row
	 * @return int Row identifier, 0 on failure.
	 */
	public function insert( array $row ): int {
		global $wpdb;
		$ok = $wpdb->insert(
			Schema::shadow_table(),
			array(
				'decision_id'     => $row['decision_id'],
				'source'          => $row['source'],
				'object_type'     => $row['object_type'],
				'object_id'       => $row['object_id'],
				'provider'        => $row['provider'],
				'requested_model' => substr( $row['requested_model'], 0, 64 ),
				'model'           => substr( $row['model'], 0, 64 ),
				'prompt_version'  => $row['prompt_version'],
				'label'           => $row['label'],
				'confidence'      => null === $row['confidence'] ? null : round( $row['confidence'], 4 ),
				'would_status'    => $row['would_status'],
				'answers'         => $row['answers'],
				'input_tokens'    => $row['input_tokens'],
				'output_tokens'   => $row['output_tokens'],
				'cost_nanos'      => $row['cost_nanos'],
				'latency_ms'      => $row['latency_ms'],
				'error_code'      => $row['error_code'],
				'images_sent'     => $row['images_sent'] ?? 0,
				'created_at'      => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%f', '%s', '%s', '%d', '%d', '%d', '%d', '%s', '%d', '%s' )
		);
		return false === $ok ? 0 : (int) $wpdb->insert_id;
	}

	/**
	 * Rows about some decisions, oldest first.
	 *
	 * @param int[] $decision_ids Decision identifiers.
	 * @return list<array<string, mixed>>
	 */
	public function for_decisions( array $decision_ids ): array {
		global $wpdb;
		$ids = self::ids( $decision_ids );
		if ( array() === $ids ) {
			return array();
		}
		$in   = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}sortcapy_shadow WHERE decision_id IN ( {$in} ) ORDER BY id ASC", ...$ids ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Generated placeholders.
		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * Deletes the rows of some decisions (the eraser, an erased decision).
	 *
	 * @param int[] $decision_ids Decision identifiers.
	 * @return int Rows deleted.
	 */
	public function delete_for_decisions( array $decision_ids ): int {
		global $wpdb;
		$ids = self::ids( $decision_ids );
		if ( array() === $ids ) {
			return 0;
		}
		$in      = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}sortcapy_shadow WHERE decision_id IN ( {$in} )", ...$ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Generated placeholders.
		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * Deletes the rows about some objects (the eraser).
	 *
	 * @param string $object_type Object type.
	 * @param int[]  $object_ids  Object identifiers.
	 * @return int Rows deleted.
	 */
	public function delete_for_objects( string $object_type, array $object_ids ): int {
		global $wpdb;
		$ids = self::ids( $object_ids );
		if ( array() === $ids ) {
			return 0;
		}
		$in      = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}sortcapy_shadow WHERE object_type = %s AND object_id IN ( {$in} )", ...array_merge( array( $object_type ), $ids ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Generated placeholders.
		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * Empties the raw answers of rows created before a date.
	 *
	 * @param string $before UTC date (`Y-m-d H:i:s`).
	 * @param int    $limit  Most rows changed.
	 * @return int Rows changed.
	 */
	public function purge_answers( string $before, int $limit ): int {
		global $wpdb;
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}sortcapy_shadow SET answers = NULL WHERE answers IS NOT NULL AND created_at < %s LIMIT %d", $before, $limit ) );
		return is_int( $updated ) ? $updated : 0;
	}

	/**
	 * Deletes rows created before a date.
	 *
	 * @param string $before UTC date (`Y-m-d H:i:s`).
	 * @param int    $limit  Most rows deleted.
	 * @return int Rows deleted.
	 */
	public function purge( string $before, int $limit ): int {
		global $wpdb;
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}sortcapy_shadow WHERE created_at < %s ORDER BY id ASC LIMIT %d", $before, $limit ) );
		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * Rows a purge at this date would delete.
	 *
	 * @param string $before UTC date (`Y-m-d H:i:s`).
	 */
	public function count_before( string $before ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}sortcapy_shadow WHERE created_at < %s", $before ) );
	}

	/**
	 * Rows since a date, with the decision they shadow and the latest human
	 * word on it, by increasing identifier: the comparison reads them page by
	 * page, so memory stays flat whatever the traffic.
	 *
	 * @param string      $since    UTC date (`Y-m-d H:i:s`).
	 * @param string|null $source   Source identifier, null for all.
	 * @param int         $after_id Last row identifier already read.
	 * @param int         $limit    Rows per page.
	 * @return list<array<string, mixed>>
	 * @phpstan-return list<Pair>
	 */
	public function pairs( string $since, ?string $source, int $after_id, int $limit ): array {
		global $wpdb;
		$where = null === $source ? '' : $wpdb->prepare( ' AND s.source = %s', $source );
		$rows  = $wpdb->get_results(
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where is prepared above.
			$wpdb->prepare(
				"SELECT s.id, s.source, s.provider, s.requested_model, s.model, s.label, s.confidence, s.would_status, s.latency_ms, s.cost_nanos, s.error_code, s.created_at, s.images_sent,
					d.provider AS active_provider, d.model AS active_model, d.label AS active_label, d.confidence AS active_confidence, d.status AS active_status, d.latency_ms AS active_latency_ms, d.cost_nanos AS active_cost_nanos, d.images_sent AS active_images_sent,
					f.label AS human
				FROM {$wpdb->prefix}sortcapy_shadow s
				INNER JOIN {$wpdb->prefix}sortcapy_decisions d ON d.id = s.decision_id
				LEFT JOIN {$wpdb->prefix}sortcapy_feedback f ON f.decision_id = s.decision_id
				LEFT JOIN {$wpdb->prefix}sortcapy_feedback g ON g.decision_id = f.decision_id AND g.id > f.id
				WHERE g.id IS NULL AND s.created_at >= %s AND s.id > %d{$where}
				ORDER BY s.id ASC
				LIMIT %d",
				$since,
				$after_id,
				$limit
			),
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		$pairs = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$pairs[] = array(
				'id'                 => (int) $row['id'],
				'source'             => (string) $row['source'],
				'provider'           => (string) $row['provider'],
				'requested_model'    => (string) $row['requested_model'],
				'model'              => (string) $row['model'],
				'label'              => self::text( $row['label'] ),
				'confidence'         => self::number( $row['confidence'] ),
				'would_status'       => self::text( $row['would_status'] ),
				'latency_ms'         => is_numeric( $row['latency_ms'] ) ? (int) $row['latency_ms'] : null,
				'cost_nanos'         => (int) $row['cost_nanos'],
				'error_code'         => self::text( $row['error_code'] ),
				'created_at'         => (string) $row['created_at'],
				'images_sent'        => (int) $row['images_sent'],
				'active_images_sent' => (int) $row['active_images_sent'],
				'active_provider'    => (string) $row['active_provider'],
				'active_model'       => (string) $row['active_model'],
				'active_label'       => self::text( $row['active_label'] ),
				'active_confidence'  => self::number( $row['active_confidence'] ),
				'active_status'      => (string) $row['active_status'],
				'active_latency_ms'  => is_numeric( $row['active_latency_ms'] ) ? (int) $row['active_latency_ms'] : null,
				'active_cost_nanos'  => (int) $row['active_cost_nanos'],
				'human'              => self::text( $row['human'] ),
			);
		}//end foreach
		return $pairs;
	}

	/**
	 * The traffic a shadow model would sample: answered decisions about a
	 * stored object outside bulk jobs since a date, and their mean input
	 * tokens.
	 *
	 * @param string $since UTC date (`Y-m-d H:i:s`).
	 * @return array{decisions: int, input_tokens: float}
	 */
	public function traffic( string $since ): array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS decisions, AVG( input_tokens ) AS input_tokens FROM {$wpdb->prefix}sortcapy_decisions WHERE created_at >= %s AND job_id IS NULL AND object_id > 0 AND label IS NOT NULL AND error_code IS NULL", $since ), ARRAY_A );
		return array(
			'decisions'    => is_array( $row ) && is_numeric( $row['decisions'] ) ? (int) $row['decisions'] : 0,
			'input_tokens' => is_array( $row ) && is_numeric( $row['input_tokens'] ) ? (float) $row['input_tokens'] : 0.0,
		);
	}

	/**
	 * Positive integers only.
	 *
	 * @param array<mixed> $ids Identifiers.
	 * @return list<int>
	 */
	private static function ids( array $ids ): array {
		return array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn ( int $id ): bool => $id > 0 ) ) );
	}

	/**
	 * A non-empty string, or null.
	 *
	 * @param mixed $value Column value.
	 */
	private static function text( mixed $value ): ?string {
		return is_string( $value ) && '' !== $value ? $value : null;
	}

	/**
	 * A number, or null.
	 *
	 * @param mixed $value Column value.
	 */
	private static function number( mixed $value ): ?float {
		return is_numeric( $value ) ? (float) $value : null;
	}
}
