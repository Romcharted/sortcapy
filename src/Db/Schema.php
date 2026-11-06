<?php
/**
 * Database schema.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Db;

/**
 * The plugin's two tables, written for dbDelta(): one field per line, two
 * spaces after PRIMARY KEY, KEY rather than INDEX, varchar keys of 191
 * characters at most under utf8mb4.
 *
 * - decisions: one row per classification attempt (successful or not). The
 *   source of truth; comment meta only mirrors the latest row.
 * - feedback: one row per human signal about a decision. It holds no text,
 *   so it can be kept forever and exported as a labelled dataset.
 */
final class Schema {

	public const DECISIONS = 'sortcapy_decisions';
	public const FEEDBACK  = 'sortcapy_feedback';

	/**
	 * Full name of the decisions table.
	 */
	public static function decisions_table(): string {
		global $wpdb;
		return $wpdb->prefix . self::DECISIONS;
	}

	/**
	 * Full name of the feedback table.
	 */
	public static function feedback_table(): string {
		global $wpdb;
		return $wpdb->prefix . self::FEEDBACK;
	}

	/**
	 * CREATE TABLE statements of schema version 1.
	 *
	 * Costs are stored in nano-dollars: one Jev call costs about 12 micro-dollars,
	 * so micro-dollars would lose a few percent to rounding.
	 *
	 * @return list<string>
	 */
	public function version_1(): array {
		global $wpdb;
		$collate   = $wpdb->get_charset_collate();
		$decisions = self::decisions_table();
		$feedback  = self::feedback_table();

		return array(
			"CREATE TABLE {$decisions} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  source varchar(32) NOT NULL,
  object_type varchar(20) NOT NULL,
  object_id bigint(20) unsigned NOT NULL,
  object_hash char(64) NULL,
  context varchar(16) NOT NULL DEFAULT 'realtime',
  prompt_version varchar(40) NOT NULL,
  answers longtext NULL,
  label varchar(64) NULL,
  confidence decimal(5,4) NULL,
  provider varchar(20) NOT NULL,
  model varchar(64) NOT NULL,
  input_tokens int(10) unsigned NOT NULL DEFAULT 0,
  output_tokens int(10) unsigned NOT NULL DEFAULT 0,
  cost_nanos bigint(20) unsigned NOT NULL DEFAULT 0,
  latency_ms int(10) unsigned NULL,
  status varchar(16) NOT NULL,
  error_code varchar(40) NULL,
  applied_action varchar(40) NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY source_status_created (source,status,created_at),
  KEY object (object_type,object_id),
  KEY created_at (created_at),
  KEY model_created (model,created_at)
) {$collate};",
			"CREATE TABLE {$feedback} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  decision_id bigint(20) unsigned NOT NULL,
  source varchar(32) NOT NULL,
  model varchar(64) NOT NULL,
  prompt_version varchar(40) NOT NULL,
  predicted varchar(64) NULL,
  label varchar(64) NOT NULL,
  confidence decimal(5,4) NULL,
  is_correct tinyint(1) NOT NULL,
  feedback_type varchar(24) NOT NULL,
  user_id bigint(20) unsigned NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY decision_id (decision_id),
  KEY source_model_created (source,model,created_at)
) {$collate};",
		);
	}

	/**
	 * Schema version 2 (lot 5): who reviewed a decision, and when. dbDelta()
	 * compares this statement with the existing table and only adds the two
	 * columns and the index, keeping every row.
	 *
	 * @return list<string>
	 */
	public function version_2(): array {
		$decisions = str_replace(
			array(
				"  created_at datetime NOT NULL,\n  PRIMARY KEY  (id),",
				"  KEY model_created (model,created_at)\n",
			),
			array(
				"  created_at datetime NOT NULL,\n  reviewed_at datetime NULL,\n  reviewed_by bigint(20) unsigned NULL,\n  PRIMARY KEY  (id),",
				"  KEY model_created (model,created_at),\n  KEY status_reviewed (status,reviewed_at)\n",
			),
			$this->version_1()[0]
		);
		return array( $decisions );
	}
}
