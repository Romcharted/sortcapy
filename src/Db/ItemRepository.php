<?php
/**
 * Items sent to custom Sources.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Db;

use SortCapy\Pipeline\Decision;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own tables; an item is read once or twice, caching would only cost memory.

/**
 * Repository of the sortcapy_items table (lot 18 bis).
 *
 * An item holds what its sender gave, already masked: the text, the context
 * (label => value) and an optional reference. Its decisions and their mirror
 * live where every Source's do (the decisions table, the item meta table).
 *
 * Retention follows the decisions': the text and context are emptied with
 * the raw answers (15 days by default), the item is deleted with the
 * decisions (90 days by default), except while a human still has to look at
 * it (waiting for a decision, or for a review).
 */
final class ItemRepository {

	/**
	 * Stores an item.
	 *
	 * @param string                $source       Source identifier.
	 * @param string                $reference    Sender's reference ('' for none).
	 * @param string                $text         Masked text.
	 * @param array<string, string> $context      Masked context.
	 * @param int                   $submitted_by User who sent it (0 for none).
	 * @return int Item identifier, 0 on failure.
	 */
	public function insert( string $source, string $reference, string $text, array $context, int $submitted_by = 0 ): int {
		global $wpdb;
		$ok = $wpdb->insert(
			Schema::items_table(),
			array(
				'source'       => $source,
				'reference'    => $reference,
				'submitted_by' => max( 0, $submitted_by ),
				'text'         => $text,
				'context'      => array() === $context ? null : (string) wp_json_encode( $context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
				'created_at'   => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%d', '%s', '%s', '%s' )
		);
		return false === $ok ? 0 : (int) $wpdb->insert_id;
	}

	/**
	 * An item, or null.
	 *
	 * @param int $id Item identifier.
	 * @return array{id: int, source: string, reference: string, submitted_by: int, text: string|null, context: array<string, string>, created_at: string}|null
	 */
	public function get( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}sortcapy_items WHERE id = %d", $id ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return null;
		}
		$context = is_string( $row['context'] ?? null ) ? json_decode( $row['context'], true ) : null;
		$values  = array();
		foreach ( is_array( $context ) ? $context : array() as $key => $value ) {
			if ( is_string( $key ) && is_scalar( $value ) ) {
				$values[ $key ] = (string) $value;
			}
		}
		return array(
			'id'           => (int) $row['id'],
			'source'       => (string) $row['source'],
			'reference'    => (string) $row['reference'],
			'submitted_by' => (int) ( $row['submitted_by'] ?? 0 ),
			'text'         => is_string( $row['text'] ?? null ) ? $row['text'] : null,
			'context'      => $values,
			'created_at'   => (string) $row['created_at'],
		);
	}

	/**
	 * How many items a Source received since a date (the hourly cap).
	 *
	 * @param string $source Source identifier.
	 * @param string $since  UTC date (`Y-m-d H:i:s`).
	 */
	public function count_since( string $source, string $since ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}sortcapy_items WHERE source = %s AND created_at >= %s", $source, $since ) );
	}

	/**
	 * Deletes the items of a Source and their meta, by batches (a deleted
	 * custom Source).
	 *
	 * @param string $source Source identifier.
	 * @param int    $limit  Most items deleted.
	 * @return int Items deleted.
	 */
	public function delete_source( string $source, int $limit ): int {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}sortcapy_items WHERE source = %s ORDER BY id ASC LIMIT %d", $source, $limit ) );
		return $this->delete_ids( $ids );
	}

	/**
	 * Empties the text and context of items older than a date, except those
	 * a human still has to look at.
	 *
	 * @param string $before UTC date (`Y-m-d H:i:s`).
	 * @param int    $limit  Most items emptied.
	 * @return int Items emptied.
	 */
	public function purge_texts( string $before, int $limit ): int {
		global $wpdb;
		$ids = $this->expired( $before, $limit, true );
		if ( array() === $ids ) {
			return 0;
		}
		$in      = implode( ', ', array_map( 'intval', $ids ) );
		$updated = $wpdb->query( "UPDATE {$wpdb->prefix}sortcapy_items SET text = NULL, context = NULL WHERE id IN ( {$in} )" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integers only.
		return is_int( $updated ) ? $updated : 0;
	}

	/**
	 * Deletes items older than a date and their meta, except those a human
	 * still has to look at.
	 *
	 * @param string $before UTC date (`Y-m-d H:i:s`).
	 * @param int    $limit  Most items deleted.
	 * @return int Items deleted.
	 */
	public function purge_items( string $before, int $limit ): int {
		return $this->delete_ids( $this->expired( $before, $limit, false ) );
	}

	/**
	 * How many items purge_texts() would empty now.
	 *
	 * @param string $before UTC date (`Y-m-d H:i:s`).
	 */
	public function count_texts( string $before ): int {
		return count( $this->expired( $before, 1000000, true ) );
	}

	/**
	 * Identifiers of the items older than a date that no human waits on: no
	 * decision still pending (the meta mirror's `_sortcapy_pending`) and no
	 * unreviewed suggestion or review request (the decisions purge keeps
	 * those too).
	 *
	 * @param string $before     UTC date (`Y-m-d H:i:s`).
	 * @param int    $limit      Most identifiers.
	 * @param bool   $with_texts Only items whose text is still there.
	 * @return list<string>
	 */
	private function expired( string $before, int $limit, bool $with_texts ): array {
		global $wpdb;
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT i.id FROM {$wpdb->prefix}sortcapy_items i
				WHERE i.created_at < %s AND ( %d = 0 OR i.text IS NOT NULL )
				AND NOT EXISTS ( SELECT 1 FROM {$wpdb->prefix}sortcapy_itemmeta m WHERE m.sortcapy_item_id = i.id AND m.meta_key = %s )
				AND NOT EXISTS ( SELECT 1 FROM {$wpdb->prefix}sortcapy_decisions d WHERE d.object_type = %s AND d.object_id = i.id AND d.status IN ( %s, %s ) AND d.reviewed_at IS NULL )
				ORDER BY i.id ASC LIMIT %d",
				$before,
				$with_texts ? 1 : 0,
				MetaMirror::PENDING,
				Schema::ITEM_TYPE,
				Decision::PENDING_REVIEW,
				Decision::SUGGESTED,
				$limit
			)
		);
		return array_values( array_map( 'strval', $ids ) );
	}

	/**
	 * Deletes items and their meta.
	 *
	 * @param array<int|string> $ids Item identifiers.
	 * @return int Items deleted.
	 */
	private function delete_ids( array $ids ): int {
		global $wpdb;
		if ( array() === $ids ) {
			return 0;
		}
		$in = implode( ', ', array_map( 'intval', $ids ) );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}sortcapy_itemmeta WHERE sortcapy_item_id IN ( {$in} )" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integers only.
		$deleted = $wpdb->query( "DELETE FROM {$wpdb->prefix}sortcapy_items WHERE id IN ( {$in} )" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integers only.
		wp_cache_delete_multiple( array_map( 'intval', $ids ), Schema::ITEM_TYPE . '_meta' );
		return is_int( $deleted ) ? $deleted : 0;
	}
}
