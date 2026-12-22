<?php
/**
 * Decisions table access.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Db;

use SortCapy\Pipeline\Decision;
use SortCapy\Settings\Settings;

// The plugin's own tables: no core API or object cache exists for them.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Writes one row per classification attempt and reads them back.
 */
final class DecisionRepository {

	/**
	 * Cached size of the review queue: the admin menu shows it on every page.
	 */
	public const QUEUE_SIZE = 'sortcapy_queue_size';

	/**
	 * Inserts a decision about one object.
	 *
	 * @param string      $source         Source identifier.
	 * @param string      $object_type    Meta type: comment, post or user.
	 * @param int         $object_id      Object identifier.
	 * @param string|null $object_hash    SHA-256 of the state sent (no text is stored).
	 * @param Decision    $decision       Decision.
	 * @param string|null $applied_action What the Source did, if anything.
	 * @param int|null    $job_id         Bulk job that made the request.
	 * @return int Row identifier, 0 on failure.
	 */
	public function insert( string $source, string $object_type, int $object_id, ?string $object_hash, Decision $decision, ?string $applied_action, ?int $job_id = null ): int {
		global $wpdb;

		$result  = $decision->result;
		$answers = null;
		if ( null !== $result ) {
			$plain = array();
			foreach ( $result->answers as $id => $answer ) {
				$plain[ $id ] = $answer->to_array();
			}
			$encoded = wp_json_encode( $plain, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			$answers = false === $encoded ? null : $encoded;
		}

		$row     = array(
			'source'         => $source,
			'object_type'    => $object_type,
			'object_id'      => $object_id,
			'object_hash'    => $object_hash,
			'context'        => $decision->context,
			'prompt_version' => $decision->prompt_version,
			'answers'        => $answers,
			'label'          => $decision->label,
			'confidence'     => null === $decision->confidence ? null : round( $decision->confidence, 4 ),
			'provider'       => $decision->provider,
			'model'          => substr( $result->model ?? $decision->model, 0, 64 ),
			'input_tokens'   => $result->usage->input_tokens ?? 0,
			'output_tokens'  => $result->usage->output_tokens ?? 0,
			'cost_nanos'     => self::nanos( $result?->usage->cost, $result->usage->input_tokens ?? 0, Settings::nanos_per_token() ),
			'latency_ms'     => $decision->latency_ms,
			'status'         => $decision->status,
			'error_code'     => $decision->error_code,
			'applied_action' => $applied_action,
			'images_sent'    => $decision->images_sent,
			'image_note'     => $decision->image_note,
			'created_at'     => current_time( 'mysql', true ),
		);
		$formats = array( '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%f', '%s', '%s', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%d', '%s', '%s' );
		if ( null !== $job_id ) {
			$row['job_id'] = $job_id;
			$formats[]     = '%d';
		}

		$ok = $wpdb->insert(
			Schema::decisions_table(),
			$row,
			$formats
		);
		$id = false === $ok ? 0 : (int) $wpdb->insert_id;
		delete_transient( self::QUEUE_SIZE );
		return $id;
	}

	/**
	 * One row by identifier.
	 *
	 * @param int $id Row identifier.
	 * @return array<string, mixed>|null
	 */
	public function find( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}sortcapy_decisions WHERE id = %d", $id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Every row about one object, oldest first.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object identifier.
	 * @return list<array<string, mixed>>
	 */
	public function for_object( string $object_type, int $object_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}sortcapy_decisions WHERE object_type = %s AND object_id = %d ORDER BY id ASC", $object_type, $object_id ), ARRAY_A );
		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * Input tokens one image added, measured on a Source's decisions of the
	 * last 30 days with a model: the mean of the decisions with images minus
	 * the mean of those without, per image. Null below 5 decisions with
	 * images or without a text-only mean to compare with.
	 *
	 * @param string $source Source identifier.
	 * @param string $model  Model identifier (as requested; versions start with it).
	 */
	public function image_tokens( string $source, string $model ): ?float {
		global $wpdb;
		$since = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
					SUM( images_sent > 0 ) AS with_images,
					AVG( CASE WHEN images_sent > 0 THEN input_tokens END ) AS tokens_with,
					AVG( CASE WHEN images_sent > 0 THEN images_sent END ) AS images,
					AVG( CASE WHEN images_sent = 0 THEN input_tokens END ) AS tokens_without
				FROM {$wpdb->prefix}sortcapy_decisions
				WHERE source = %s AND model LIKE %s AND created_at >= %s AND input_tokens > 0",
				$source,
				$wpdb->esc_like( $model ) . '%',
				$since
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) || (int) $row['with_images'] < 5 || ! is_numeric( $row['tokens_without'] ) || ! is_numeric( $row['images'] ) || (float) $row['images'] <= 0 ) {
			return null;
		}
		$per_image = ( (float) $row['tokens_with'] - (float) $row['tokens_without'] ) / (float) $row['images'];
		return $per_image > 0 ? $per_image : null;
	}

	/**
	 * Records who reviewed a decision, and when.
	 *
	 * @param int $id      Row identifier.
	 * @param int $user_id Reviewer.
	 */
	public function mark_reviewed( int $id, int $user_id ): bool {
		global $wpdb;
		$ok = $wpdb->update(
			Schema::decisions_table(),
			array(
				'reviewed_at' => current_time( 'mysql', true ),
				'reviewed_by' => $user_id > 0 ? $user_id : null,
			),
			array( 'id' => $id ),
			array( '%s', '%d' ),
			array( '%d' )
		);
		delete_transient( self::QUEUE_SIZE );
		return false !== $ok;
	}

	/**
	 * Number of items waiting for a person. Cached for five minutes: writing
	 * or reviewing a decision clears it, and the delay covers the rest (a
	 * purge, a direct change in the table).
	 */
	public function queue_size(): int {
		$cached = get_transient( self::QUEUE_SIZE );
		if ( is_numeric( $cached ) ) {
			return (int) $cached;
		}
		$size = $this->search( DecisionQuery::queue( '', '', 1, 1 ) )['total'];
		set_transient( self::QUEUE_SIZE, $size, 5 * MINUTE_IN_SECONDS );
		return $size;
	}

	/**
	 * Rows matching a filter, with the total count for pagination.
	 *
	 * The SQL is fixed: every filter is a placeholder, and an empty value
	 * ('' or 0) turns it off. With `latest`, only the newest row of each
	 * object is kept (an anti-join on the object index): an item held
	 * during an outage and classified later leaves the queue. Rows about
	 * object 0 are logs of entries nothing stored (Source API 1.4): each is
	 * its own latest row, and none waits for review (there is nothing to
	 * act on).
	 *
	 * @param DecisionQuery $query Filter.
	 * @return array{rows: list<array<string, mixed>>, total: int}
	 */
	public function search( DecisionQuery $query ): array {
		global $wpdb;

		$latest     = $query->latest ? 1 : 0;
		$unreviewed = $query->unreviewed ? 1 : 0;
		$offset     = ( $query->page - 1 ) * $query->per_page;

		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}sortcapy_decisions d
				LEFT JOIN {$wpdb->prefix}sortcapy_decisions n ON ( %d = 1 AND d.object_id > 0 AND n.object_type = d.object_type AND n.object_id = d.object_id AND n.id > d.id )
				WHERE n.id IS NULL
				AND ( %s = '' OR d.source = %s )
				AND ( %s = '' OR d.status = %s OR ( %s = 'queue' AND ( d.status IN ( 'pending_review', 'error' ) OR d.applied_action = 'review' ) ) OR ( %s = 'blocked' AND d.status = 'auto' AND d.applied_action = 'spam' ) )
				AND ( %s = '' OR d.label = %s )
				AND ( %s = '' OR d.object_type = %s )
				AND ( %d = 0 OR d.object_id = %d )
				AND ( %d = 0 OR ( d.reviewed_at IS NULL AND d.object_id > 0 ) )",
				$latest,
				$query->source,
				$query->source,
				$query->status,
				$query->status,
				$query->status,
				$query->status,
				$query->label,
				$query->label,
				$query->object_type,
				$query->object_type,
				$query->object_id,
				$query->object_id,
				$unreviewed
			)
		);

		if ( DecisionQuery::OLDEST_FIRST === $query->order ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT d.* FROM {$wpdb->prefix}sortcapy_decisions d
					LEFT JOIN {$wpdb->prefix}sortcapy_decisions n ON ( %d = 1 AND d.object_id > 0 AND n.object_type = d.object_type AND n.object_id = d.object_id AND n.id > d.id )
					WHERE n.id IS NULL
					AND ( %s = '' OR d.source = %s )
					AND ( %s = '' OR d.status = %s OR ( %s = 'queue' AND ( d.status IN ( 'pending_review', 'error' ) OR d.applied_action = 'review' ) ) OR ( %s = 'blocked' AND d.status = 'auto' AND d.applied_action = 'spam' ) )
					AND ( %s = '' OR d.label = %s )
					AND ( %s = '' OR d.object_type = %s )
					AND ( %d = 0 OR d.object_id = %d )
					AND ( %d = 0 OR ( d.reviewed_at IS NULL AND d.object_id > 0 ) )
					ORDER BY d.id ASC LIMIT %d OFFSET %d",
					$latest,
					$query->source,
					$query->source,
					$query->status,
					$query->status,
					$query->status,
					$query->status,
					$query->label,
					$query->label,
					$query->object_type,
					$query->object_type,
					$query->object_id,
					$query->object_id,
					$unreviewed,
					$query->per_page,
					$offset
				),
				ARRAY_A
			);
		} else {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT d.* FROM {$wpdb->prefix}sortcapy_decisions d
					LEFT JOIN {$wpdb->prefix}sortcapy_decisions n ON ( %d = 1 AND d.object_id > 0 AND n.object_type = d.object_type AND n.object_id = d.object_id AND n.id > d.id )
					WHERE n.id IS NULL
					AND ( %s = '' OR d.source = %s )
					AND ( %s = '' OR d.status = %s OR ( %s = 'queue' AND ( d.status IN ( 'pending_review', 'error' ) OR d.applied_action = 'review' ) ) OR ( %s = 'blocked' AND d.status = 'auto' AND d.applied_action = 'spam' ) )
					AND ( %s = '' OR d.label = %s )
					AND ( %s = '' OR d.object_type = %s )
					AND ( %d = 0 OR d.object_id = %d )
					AND ( %d = 0 OR ( d.reviewed_at IS NULL AND d.object_id > 0 ) )
					ORDER BY d.id DESC LIMIT %d OFFSET %d",
					$latest,
					$query->source,
					$query->source,
					$query->status,
					$query->status,
					$query->status,
					$query->status,
					$query->label,
					$query->label,
					$query->object_type,
					$query->object_type,
					$query->object_id,
					$query->object_id,
					$unreviewed,
					$query->per_page,
					$offset
				),
				ARRAY_A
			);
		}//end if

		return array(
			'rows'  => is_array( $rows ) ? array_values( $rows ) : array(),
			'total' => $total,
		);
	}

	/**
	 * Whether a bulk job already stored a decision about an object.
	 *
	 * @param int    $job_id      Job identifier.
	 * @param string $object_type Meta type.
	 * @param int    $object_id   Object identifier.
	 */
	public function exists_for_job( int $job_id, string $object_type, int $object_id ): bool {
		global $wpdb;
		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}sortcapy_decisions WHERE job_id = %d AND object_id = %d AND object_type = %s LIMIT 1", $job_id, $object_id, $object_type ) );
	}

	/**
	 * Decisions a bulk job stored, per object (tests and the CLI).
	 *
	 * @param int $job_id Job identifier.
	 * @return array<int, int> Object identifier => number of decisions.
	 */
	public function count_by_object_for_job( int $job_id ): array {
		global $wpdb;
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT object_id, COUNT(*) AS n FROM {$wpdb->prefix}sortcapy_decisions WHERE job_id = %d GROUP BY object_id", $job_id ), ARRAY_A );
		$counts = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$counts[ (int) $row['object_id'] ] = (int) $row['n'];
		}
		return $counts;
	}

	/**
	 * Cost in nano-dollars: the provider's figure when it returns one
	 * (OpenRouter, Vercel), otherwise the price of the selected model (its
	 * list price unless the owner changed it, Settings::nanos_per_token();
	 * output is free).
	 *
	 * @param float|null $cost            Cost in USD, if known.
	 * @param int        $input_tokens    Billed input tokens.
	 * @param float      $nanos_per_token Unit price in nanodollars per input token.
	 */
	public static function nanos( ?float $cost, int $input_tokens, float $nanos_per_token = Settings::DEFAULT_PRICE * 1000 ): int {
		if ( null !== $cost && $cost >= 0 ) {
			return (int) round( $cost * 1e9 );
		}
		return (int) round( $input_tokens * $nanos_per_token );
	}
}
