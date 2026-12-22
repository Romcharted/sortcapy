<?php
/**
 * Versioned schema migrations.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Db;

use SortCapy\Settings\ModelPin;

/**
 * Brings the tables to the current schema version. The activation hook does
 * not run on plugin updates (since WordPress 3.1), so the check also runs on
 * every plugins_loaded: one autoloaded option read when nothing is to do.
 *
 * A step may also adjust stored settings (ModelPin): a fresh site never runs
 * the steps, only a site that was already in use does.
 *
 * Steps are numbered and run in order; the stored version only moves forward
 * after a step succeeds, so a failed step is retried on the next request.
 * A short-lived lock keeps two concurrent requests from running dbDelta()
 * at the same time.
 */
final class Migrator {

	public const OPTION = 'sortcapy_db_version';

	public const LOCK_OPTION = 'sortcapy_db_migrating';

	/**
	 * Schema version this code expects.
	 */
	public const VERSION = 10;

	/**
	 * A lock older than this is considered abandoned (fatal error mid-step).
	 */
	private const LOCK_TTL = 600;

	/**
	 * Builds the migrator.
	 *
	 * @param Schema   $schema Table definitions.
	 * @param ModelPin $pin    Keeps the model of a site already in use.
	 */
	public function __construct( private Schema $schema, private ModelPin $pin ) {
	}

	/**
	 * Installed schema version, 0 before the first migration.
	 */
	public function installed_version(): int {
		$version = get_option( self::OPTION, 0 );
		return is_numeric( $version ) ? (int) $version : 0;
	}

	/**
	 * Runs the missing steps if the installed version is behind.
	 *
	 * @return bool Whether the schema is up to date afterwards.
	 */
	public function maybe_migrate(): bool {
		$installed = $this->installed_version();
		if ( $installed >= self::VERSION ) {
			return true;
		}
		if ( 0 === $installed && ! $this->table_exists( Schema::decisions_table() ) ) {
			// A fresh site (each site of a network, for instance): the
			// current tables at once, without ALTER TABLE.
			return $this->run( array( self::VERSION => fn (): bool => $this->create_tables( $this->schema->current() ) && $this->table_exists( Schema::jobs_table() ) && $this->table_exists( Schema::stats_daily_table() ) && $this->has_column( Schema::items_table(), 'submitted_by' ) && $this->table_exists( Schema::item_meta_table() ) && $this->table_exists( Schema::shadow_table() ) && $this->has_column( Schema::decisions_table(), 'images_sent' ) ) );
		}
		return $this->run( $this->steps() );
	}

	/**
	 * Runs the steps above the installed version, in order.
	 *
	 * @param array<int, callable(): bool> $steps Version => step.
	 * @return bool Whether every step succeeded.
	 */
	public function run( array $steps ): bool {
		if ( ! $this->lock() ) {
			return false;
		}

		ksort( $steps );
		$ok = true;
		try {
			foreach ( $steps as $version => $step ) {
				if ( $version <= $this->installed_version() ) {
					continue;
				}
				if ( true !== $step() ) {
					$ok = false;
					break;
				}
				update_option( self::OPTION, $version, true );
			}
		} finally {
			delete_option( self::LOCK_OPTION );
		}
		return $ok;
	}

	/**
	 * The plugin's migration steps.
	 *
	 * @return array<int, callable(): bool>
	 */
	public function steps(): array {
		return array(
			1  => fn (): bool => $this->create_tables( $this->schema->version_1() ),
			2  => fn (): bool => $this->create_tables( $this->schema->version_2() ) && $this->has_column( Schema::decisions_table(), 'reviewed_by' ),
			3  => fn (): bool => $this->create_tables( $this->schema->version_3() ) && $this->table_exists( Schema::jobs_table() ) && $this->has_column( Schema::decisions_table(), 'job_id' ),
			4  => fn (): bool => $this->create_tables( $this->schema->version_4() ) && $this->has_column( Schema::jobs_table(), 'per_request' ),
			// Creating the table is instant; filling it from the existing
			// decisions happens later, in the background (DailyRollup).
			5  => fn (): bool => $this->create_tables( $this->schema->version_5() ) && $this->has_column( Schema::stats_daily_table(), 'label' ),
			6  => fn (): bool => $this->create_tables( $this->schema->version_6() ) && $this->table_exists( Schema::items_table() ) && $this->table_exists( Schema::item_meta_table() ),
			7  => fn (): bool => $this->create_tables( $this->schema->version_7() ) && $this->has_column( Schema::items_table(), 'submitted_by' ),
			8  => fn (): bool => $this->create_tables( $this->schema->version_8() ) && $this->table_exists( Schema::shadow_table() ),
			9  => fn (): bool => $this->create_tables( $this->schema->version_9() ) && $this->has_column( Schema::decisions_table(), 'images_sent' ) && $this->has_column( Schema::shadow_table(), 'images_sent' ),
			// No table: Jev 1.16 became the default model.
			10 => function (): bool {
				$this->pin->keep_jev_1_14();
				return true;
			},
		);
	}

	/**
	 * Whether a table has a column.
	 *
	 * @param string $table  Table name.
	 * @param string $column Column name.
	 */
	public function has_column( string $table, string $column ): bool {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema check on the plugin's own table name.
		$columns = $wpdb->get_col( 'SHOW COLUMNS FROM `' . esc_sql( $table ) . '`' );
		$wpdb->suppress_errors( $suppress );
		return in_array( $column, $columns, true );
	}

	/**
	 * Runs CREATE TABLE statements through dbDelta() and checks the result.
	 *
	 * @param string[] $statements Statements.
	 */
	private function create_tables( array $statements ): bool {
		global $wpdb;
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once wp_normalize_path( ABSPATH . 'wp-admin/includes/upgrade.php' );
		}

		dbDelta( $statements );

		foreach ( array( Schema::decisions_table(), Schema::feedback_table() ) as $table ) {
			if ( ! $this->table_exists( $table ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether a table exists (SHOW COLUMNS also sees temporary tables, which
	 * the WordPress test suite uses).
	 *
	 * @param string $table Table name.
	 */
	public function table_exists( string $table ): bool {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema check on the plugin's own table name.
		$columns = $wpdb->get_col( 'SHOW COLUMNS FROM `' . esc_sql( $table ) . '`' );
		$wpdb->suppress_errors( $suppress );
		return array() !== $columns;
	}

	/**
	 * Takes the migration lock (add_option is atomic: it fails if the row exists).
	 */
	private function lock(): bool {
		if ( add_option( self::LOCK_OPTION, time(), '', false ) ) {
			return true;
		}
		$since = get_option( self::LOCK_OPTION, 0 );
		if ( is_numeric( $since ) && time() - (int) $since > self::LOCK_TTL ) {
			delete_option( self::LOCK_OPTION );
			return add_option( self::LOCK_OPTION, time(), '', false );
		}
		return false;
	}
}
