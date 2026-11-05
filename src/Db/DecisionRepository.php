<?php
/**
 * Decisions table access.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Db;

use SortCapy\Pipeline\Decision;

// The plugin's own tables: no core API or object cache exists for them.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Writes one row per classification attempt and reads them back.
 */
final class DecisionRepository {

	/**
	 * Inserts a decision about one object.
	 *
	 * @param string      $source         Source identifier.
	 * @param string      $object_type    Meta type: comment, post or user.
	 * @param int         $object_id      Object identifier.
	 * @param string|null $object_hash    SHA-256 of the state sent (no text is stored).
	 * @param Decision    $decision       Decision.
	 * @param string|null $applied_action What the Source did, if anything.
	 * @return int Row identifier, 0 on failure.
	 */
	public function insert( string $source, string $object_type, int $object_id, ?string $object_hash, Decision $decision, ?string $applied_action ): int {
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

		$row = array(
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
			'cost_nanos'     => self::nanos( $result?->usage->cost, $result->usage->input_tokens ?? 0 ),
			'latency_ms'     => $decision->latency_ms,
			'status'         => $decision->status,
			'error_code'     => $decision->error_code,
			'applied_action' => $applied_action,
			'created_at'     => current_time( 'mysql', true ),
		);

		$ok = $wpdb->insert(
			Schema::decisions_table(),
			$row,
			array( '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%f', '%s', '%s', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s' )
		);
		return false === $ok ? 0 : (int) $wpdb->insert_id;
	}

	/**
	 * One row by identifier.
	 *
	 * @param int $id Row identifier.
	 * @return array<string, mixed>|null
	 */
	public function find( int $id ): ?array {
		global $wpdb;
		$table = Schema::decisions_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name built from $wpdb->prefix.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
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
		$table = Schema::decisions_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name built from $wpdb->prefix.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE object_type = %s AND object_id = %d ORDER BY id ASC", $object_type, $object_id ), ARRAY_A );
		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * Cost in nano-dollars: the provider's figure when it returns one
	 * (OpenRouter, Vercel), otherwise Jev's list price of $0.042 per million
	 * input tokens (output is free).
	 *
	 * @param float|null $cost         Cost in USD, if known.
	 * @param int        $input_tokens Billed input tokens.
	 */
	public static function nanos( ?float $cost, int $input_tokens ): int {
		if ( null !== $cost && $cost >= 0 ) {
			return (int) round( $cost * 1e9 );
		}
		return (int) round( $input_tokens * 42 );
	}
}
