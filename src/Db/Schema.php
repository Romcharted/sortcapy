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
	 * Bulk jobs table name, without the prefix.
	 */
	public const JOBS = 'sortcapy_jobs';

	/**
	 * Daily statistics table name, without the prefix (lot 15).
	 */
	public const STATS_DAILY = 'sortcapy_stats_daily';

	/**
	 * Items sent to a custom Source, without the prefix (lot 18 bis).
	 */
	public const ITEMS = 'sortcapy_items';

	/**
	 * Meta of those items (the decision mirror), without the prefix. Named
	 * after WordPress' convention, so that _get_meta_table( 'sortcapy_item' )
	 * finds it once $wpdb->sortcapy_itemmeta is set (register_meta_table()).
	 */
	public const ITEM_META = 'sortcapy_itemmeta';

	/**
	 * Object type of the items, and meta type of their table.
	 */
	public const ITEM_TYPE = 'sortcapy_item';

	/**
	 * Answers of the shadow model, without the prefix (lot 20.2).
	 */
	public const SHADOW = 'sortcapy_shadow';

	/**
	 * Every table of the plugin, without the prefix (uninstall.php keeps its
	 * own copy of this list).
	 */
	public const TABLES = array( self::DECISIONS, self::FEEDBACK, self::JOBS, self::STATS_DAILY, self::ITEMS, self::ITEM_META, self::SHADOW );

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

	/**
	 * Schema version 3 (lot 7): bulk jobs, and the job a decision belongs to.
	 *
	 * The cursor column is `last_id` (CURSOR is a reserved word in MySQL).
	 * Times SortCapy compares in PHP (`next_allowed_at`, `locked_until`) are
	 * Unix timestamps; the others are UTC datetimes like the decisions table.
	 *
	 * @return list<string>
	 */
	public function version_3(): array {
		global $wpdb;
		$collate   = $wpdb->get_charset_collate();
		$jobs      = self::jobs_table();
		$decisions = str_replace(
			array(
				"  applied_action varchar(40) NULL,\n",
				"  KEY status_reviewed (status,reviewed_at)\n",
			),
			array(
				"  applied_action varchar(40) NULL,\n  job_id bigint(20) unsigned NULL,\n",
				"  KEY status_reviewed (status,reviewed_at),\n  KEY job_object (job_id,object_id)\n",
			),
			$this->version_2()[0]
		);

		return array(
			$decisions,
			"CREATE TABLE {$jobs} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  source varchar(32) NOT NULL,
  status varchar(16) NOT NULL,
  selection longtext NULL,
  total int(10) unsigned NOT NULL DEFAULT 0,
  processed int(10) unsigned NOT NULL DEFAULT 0,
  skipped int(10) unsigned NOT NULL DEFAULT 0,
  failed int(10) unsigned NOT NULL DEFAULT 0,
  last_id bigint(20) unsigned NOT NULL DEFAULT 0,
  batch_size smallint(5) unsigned NOT NULL DEFAULT 50,
  next_allowed_at bigint(20) unsigned NOT NULL DEFAULT 0,
  consecutive_failures tinyint(3) unsigned NOT NULL DEFAULT 0,
  estimate_low_nanos bigint(20) unsigned NULL,
  estimate_high_nanos bigint(20) unsigned NULL,
  spent_tokens bigint(20) unsigned NOT NULL DEFAULT 0,
  spent_nanos bigint(20) unsigned NOT NULL DEFAULT 0,
  last_error varchar(40) NULL,
  lock_token char(32) NULL,
  locked_until bigint(20) unsigned NOT NULL DEFAULT 0,
  user_id bigint(20) unsigned NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  finished_at datetime NULL,
  PRIMARY KEY  (id),
  KEY status_updated (status,updated_at),
  KEY source_status (source,status)
) {$collate};",
		);
	}

	/**
	 * Version 4 (lot 7): sortcapy_jobs.per_request, the objects sent in one
	 * request.
	 *
	 * @return list<string>
	 */
	public function version_4(): array {
		return array(
			str_replace(
				"  finished_at datetime NULL,\n",
				"  finished_at datetime NULL,\n  per_request tinyint(3) unsigned NOT NULL DEFAULT 1,\n",
				$this->version_3()[1]
			),
		);
	}

	/**
	 * The latest statement of each table: what a fresh site gets in one pass
	 * (Migrator), rather than creating version 1 then altering it four times.
	 * Every version_N() must be listed here; MigrationsTest checks that a
	 * fresh install and a step-by-step one end with the same tables.
	 *
	 * @return list<string>
	 */
	public function current(): array {
		$latest = array();
		foreach ( array( $this->version_1(), $this->version_2(), $this->version_3(), $this->version_4(), $this->version_5(), $this->version_6(), $this->version_7(), $this->version_8(), $this->version_9() ) as $statements ) {
			foreach ( $statements as $statement ) {
				if ( 1 === preg_match( '/^CREATE TABLE (\S+)/', $statement, $match ) ) {
					$latest[ $match[1] ] = $statement;
				}
			}
		}
		return array_values( $latest );
	}

	/**
	 * Version 5 (lot 15): sortcapy_stats_daily, one row per local day ×
	 * Source × provider × model × prompt version × category chosen × status ×
	 * error code, so the
	 * Dashboard stays fast and keeps its history after decisions are purged.
	 * `latency_hist` holds the counts of LatencyHistogram's buckets as text.
	 *
	 * @return list<string>
	 */
	public function version_5(): array {
		global $wpdb;
		$collate = $wpdb->get_charset_collate();
		$table   = self::stats_daily_table();

		return array(
			"CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  day date NOT NULL,
  source varchar(32) NOT NULL,
  provider varchar(20) NOT NULL,
  model varchar(64) NOT NULL,
  prompt_version varchar(40) NOT NULL,
  label varchar(64) NOT NULL DEFAULT '',
  status varchar(16) NOT NULL,
  error_code varchar(40) NOT NULL DEFAULT '',
  decisions int(10) unsigned NOT NULL DEFAULT 0,
  cost_nanos bigint(20) unsigned NOT NULL DEFAULT 0,
  confidence_sum decimal(16,4) NOT NULL DEFAULT 0,
  confidence_count int(10) unsigned NOT NULL DEFAULT 0,
  latency_hist varchar(255) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  KEY day_source (day,source),
  KEY source_model_day (source,model,day)
) {$collate};",
		);
	}

	/**
	 * Version 6 (lot 18 bis): the items sent to custom Sources and their
	 * meta. An item keeps its text and context already masked (never the raw
	 * values) and the reference its sender gave: its decisions live in the
	 * decisions table like any other object's.
	 *
	 * @return list<string>
	 */
	public function version_6(): array {
		global $wpdb;
		$collate = $wpdb->get_charset_collate();
		$items   = self::items_table();
		$meta    = self::item_meta_table();

		return array(
			"CREATE TABLE {$items} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  source varchar(32) NOT NULL,
  reference varchar(191) NOT NULL DEFAULT '',
  text longtext NULL,
  context longtext NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY source_created (source,created_at),
  KEY source_reference (source,reference),
  KEY created_at (created_at)
) {$collate};",
			"CREATE TABLE {$meta} (
  meta_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  sortcapy_item_id bigint(20) unsigned NOT NULL DEFAULT 0,
  meta_key varchar(255) NULL,
  meta_value longtext NULL,
  PRIMARY KEY  (meta_id),
  KEY sortcapy_item_id (sortcapy_item_id),
  KEY meta_key (meta_key(191))
) {$collate};",
		);
	}

	/**
	 * Version 7 (lot 20): who sent each item (`submitted_by`, a user ID; 0
	 * for an item sent by PHP without a signed-in user, or before this
	 * version), so a user who may only send items reads its own results.
	 *
	 * @return list<string>
	 */
	public function version_7(): array {
		return array(
			str_replace(
				"  reference varchar(191) NOT NULL DEFAULT '',\n",
				"  reference varchar(191) NOT NULL DEFAULT '',\n  submitted_by bigint(20) unsigned NOT NULL DEFAULT 0,\n",
				$this->version_6()[0]
			),
		);
	}

	/**
	 * Version 8 (lot 20.2): sortcapy_shadow, one row per item the shadow
	 * model classified again in the background, tied to the decision it is
	 * compared with. `requested_model` is the model of the setting, `model`
	 * the version that answered (an OpenRouter snapshot, for instance).
	 * No text and no person: the category, the confidence,
	 * the status the shadow model would have had (`would_status`), the
	 * answers (emptied with the raw answers), tokens, cost, latency, and the
	 * error or the reason the item was skipped (`error_code`).
	 *
	 * @return list<string>
	 */
	public function version_8(): array {
		global $wpdb;
		$collate = $wpdb->get_charset_collate();
		$table   = self::shadow_table();

		return array(
			"CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  decision_id bigint(20) unsigned NOT NULL,
  source varchar(32) NOT NULL,
  object_type varchar(20) NOT NULL,
  object_id bigint(20) unsigned NOT NULL,
  provider varchar(20) NOT NULL,
  requested_model varchar(64) NOT NULL,
  model varchar(64) NOT NULL,
  prompt_version varchar(40) NOT NULL,
  label varchar(64) NULL,
  confidence decimal(5,4) NULL,
  would_status varchar(16) NULL,
  answers longtext NULL,
  input_tokens int(10) unsigned NOT NULL DEFAULT 0,
  output_tokens int(10) unsigned NOT NULL DEFAULT 0,
  cost_nanos bigint(20) unsigned NOT NULL DEFAULT 0,
  latency_ms int(10) unsigned NULL,
  error_code varchar(40) NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY decision_id (decision_id),
  KEY object (object_type,object_id),
  KEY created_at (created_at),
  KEY model_created (model,created_at)
) {$collate};",
		);
	}

	/**
	 * Version 9 (lot 20.3): how many images each decision and each shadow
	 * answer read (`images_sent`), and why an image of the item was not sent
	 * (`image_note`). No image, URL or file name is stored.
	 *
	 * @return list<string>
	 */
	public function version_9(): array {
		return array(
			str_replace(
				"  applied_action varchar(40) NULL,\n",
				"  applied_action varchar(40) NULL,\n  images_sent tinyint(3) unsigned NOT NULL DEFAULT 0,\n  image_note varchar(32) NULL,\n",
				$this->version_3()[0]
			),
			str_replace(
				"  error_code varchar(40) NULL,\n",
				"  error_code varchar(40) NULL,\n  images_sent tinyint(3) unsigned NOT NULL DEFAULT 0,\n",
				$this->version_8()[0]
			),
		);
	}

	/**
	 * Name of the shadow table.
	 */
	public static function shadow_table(): string {
		global $wpdb;
		return $wpdb->prefix . self::SHADOW;
	}

	/**
	 * Name of the items table.
	 */
	public static function items_table(): string {
		global $wpdb;
		return $wpdb->prefix . self::ITEMS;
	}

	/**
	 * Name of the item meta table.
	 */
	public static function item_meta_table(): string {
		global $wpdb;
		return $wpdb->prefix . self::ITEM_META;
	}

	/**
	 * Points $wpdb->sortcapy_itemmeta to the current site's table, so that
	 * the metadata API (and the meta mirror, Source API 1.9) handles items.
	 * Called on load and on every switch_blog.
	 */
	public static function register_meta_table(): void {
		global $wpdb;
		$wpdb->sortcapy_itemmeta = self::item_meta_table();
	}

	/**
	 * Name of the daily statistics table.
	 */
	public static function stats_daily_table(): string {
		global $wpdb;
		return $wpdb->prefix . self::STATS_DAILY;
	}

	/**
	 * Name of the jobs table.
	 */
	public static function jobs_table(): string {
		global $wpdb;
		return $wpdb->prefix . self::JOBS;
	}
}
