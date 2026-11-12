<?php
/**
 * Schema migrations.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Db\Migrator;
use SortCapy\Db\Schema;
use SortCapy\Plugin;
use Yoast\WPTestUtils\WPIntegration\TestCase;

/**
 * The WordPress test case turns CREATE/DROP TABLE into temporary tables; these
 * tests switch that off to work on the real tables, and leave them in place.
 * Real DDL commits the test transaction implicitly, so each test commits its
 * final state explicitly instead of relying on the rollback.
 *
 * @covers \SortCapy\Db\Migrator
 * @covers \SortCapy\Db\Schema
 */
final class MigrationsTest extends TestCase {

	private Migrator $migrator;

	public function set_up(): void {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->migrator = Plugin::instance()->container()->get( Migrator::class );
		delete_option( Migrator::LOCK_OPTION );
		self::commit_transaction();
	}

	public function tear_down(): void {
		delete_option( Migrator::LOCK_OPTION );
		$this->migrator->maybe_migrate();
		self::commit_transaction();
		parent::tear_down();
	}

	private function drop_tables(): void {
		global $wpdb;
		foreach ( array( Schema::decisions_table(), Schema::feedback_table(), Schema::jobs_table() ) as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB
		}
	}

	public function test_version_3_adds_the_jobs_table_and_the_job_column(): void {
		global $wpdb;
		// A site updated from lot 6: schema version 2 with one decision.
		$this->drop_tables();
		delete_option( Migrator::OPTION );
		$steps = $this->migrator->steps();
		$this->assertTrue(
			$this->migrator->run(
				array(
					1 => $steps[1],
					2 => $steps[2],
				)
			)
		);
		$this->assertNotContains( 'job_id', $this->columns( Schema::decisions_table() ) );
		$this->assertFalse( $this->migrator->table_exists( Schema::jobs_table() ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Test fixture in the plugin's own table.
		$wpdb->insert(
			Schema::decisions_table(),
			array(
				'source'         => 'comments',
				'object_type'    => 'comment',
				'object_id'      => 8,
				'prompt_version' => 'p',
				'provider'       => 'openrouter',
				'model'          => 'm',
				'status'         => 'auto',
				'created_at'     => '2026-11-06 10:00:00',
			)
		);

		$this->assertTrue( $this->migrator->maybe_migrate() );

		$this->assertSame( Migrator::VERSION, $this->migrator->installed_version() );
		$this->assertContains( 'job_id', $this->columns( Schema::decisions_table() ) );
		$this->assertContains( 'next_allowed_at', $this->columns( Schema::jobs_table() ) );
		$this->assertContains( 'last_id', $this->columns( Schema::jobs_table() ) );
		$this->assertSame( '1', (string) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::decisions_table() . ' WHERE object_id = 8' ) ); // phpcs:ignore WordPress.DB
		$this->assertNotEmpty( $wpdb->get_results( 'SHOW INDEX FROM ' . Schema::decisions_table() . " WHERE Key_name = 'job_object'" ) ); // phpcs:ignore WordPress.DB
		$wpdb->query( 'DELETE FROM ' . Schema::decisions_table() . ' WHERE object_id = 8' ); // phpcs:ignore WordPress.DB
	}

	public function test_version_4_adds_per_request_and_keeps_the_jobs(): void {
		global $wpdb;
		// A site at schema version 3 with one job.
		$this->drop_tables();
		delete_option( Migrator::OPTION );
		$steps = $this->migrator->steps();
		$this->assertTrue(
			$this->migrator->run(
				array(
					1 => $steps[1],
					2 => $steps[2],
					3 => $steps[3],
				)
			)
		);
		$this->assertNotContains( 'per_request', $this->columns( Schema::jobs_table() ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Test fixture in the plugin's own table.
		$wpdb->insert(
			Schema::jobs_table(),
			array(
				'source'     => 'comments',
				'status'     => 'done',
				'total'      => 3,
				'created_at' => '2026-11-06 10:00:00',
				'updated_at' => '2026-11-06 10:00:00',
			)
		);

		$this->assertTrue( $this->migrator->maybe_migrate() );

		$this->assertSame( Migrator::VERSION, $this->migrator->installed_version() );
		$this->assertContains( 'per_request', $this->columns( Schema::jobs_table() ) );
		$this->assertSame( '1', (string) $wpdb->get_var( 'SELECT per_request FROM ' . Schema::jobs_table() . " WHERE source = 'comments'" ), 'Jobs from before send one object per request.' ); // phpcs:ignore WordPress.DB
		$wpdb->query( 'DELETE FROM ' . Schema::jobs_table() ); // phpcs:ignore WordPress.DB
	}

	public function test_version_7_adds_submitted_by_and_keeps_the_items(): void {
		global $wpdb;
		// A site at schema version 6 (lot 18 bis) with one item.
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Schema::items_table() ); // phpcs:ignore WordPress.DB
		update_option( Migrator::OPTION, 5 );
		$this->assertTrue( $this->migrator->run( array( 6 => $this->migrator->steps()[6] ) ) );
		$this->assertSame( 6, $this->migrator->installed_version() );
		$this->assertNotContains( 'submitted_by', $this->columns( Schema::items_table() ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Test fixture in the plugin's own table.
		$wpdb->insert(
			Schema::items_table(),
			array(
				'source'     => 'custom_tickets',
				'reference'  => 'ticket-1',
				'text'       => 'Hello',
				'created_at' => '2026-11-09 10:00:00',
			)
		);

		$this->assertTrue( $this->migrator->maybe_migrate() );

		$this->assertSame( Migrator::VERSION, $this->migrator->installed_version() );
		$this->assertContains( 'submitted_by', $this->columns( Schema::items_table() ) );
		$this->assertSame( '0', (string) $wpdb->get_var( 'SELECT submitted_by FROM ' . Schema::items_table() . " WHERE reference = 'ticket-1'" ), 'Items from before have no known sender.' ); // phpcs:ignore WordPress.DB
		$wpdb->query( 'DELETE FROM ' . Schema::items_table() ); // phpcs:ignore WordPress.DB
	}

	public function test_version_8_creates_the_shadow_table_next_to_the_decisions(): void {
		global $wpdb;
		// A site at schema version 7 (lot 20): no shadow table yet.
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Schema::shadow_table() ); // phpcs:ignore WordPress.DB
		update_option( Migrator::OPTION, 7 );
		$this->assertFalse( $this->migrator->table_exists( Schema::shadow_table() ) );

		$this->assertTrue( $this->migrator->maybe_migrate() );

		$this->assertSame( Migrator::VERSION, $this->migrator->installed_version() );
		$columns = $this->columns( Schema::shadow_table() );
		foreach ( array( 'decision_id', 'requested_model', 'would_status', 'answers', 'cost_nanos', 'error_code' ) as $column ) {
			$this->assertContains( $column, $columns );
		}
		$this->assertNotContains( 'text', $columns, 'The shadow table keeps no text.' );
	}

	/**
	 * @return list<string>
	 */
	private function columns( string $table ): array {
		global $wpdb;
		return $wpdb->get_col( "SHOW COLUMNS FROM {$table}" ); // phpcs:ignore WordPress.DB
	}

	public function test_fresh_install_creates_both_tables(): void {
		$this->drop_tables();
		delete_option( Migrator::OPTION );

		$this->assertTrue( $this->migrator->maybe_migrate() );

		$this->assertSame( Migrator::VERSION, $this->migrator->installed_version() );
		$this->assertTrue( $this->migrator->table_exists( Schema::decisions_table() ) );
		$this->assertTrue( $this->migrator->table_exists( Schema::feedback_table() ) );
		$this->assertContains( 'cost_nanos', $this->columns( Schema::decisions_table() ) );
		$this->assertContains( 'is_correct', $this->columns( Schema::feedback_table() ) );
	}

	public function test_a_fresh_install_ends_with_the_same_tables_as_every_step(): void {
		global $wpdb;
		$drop = static function () use ( $wpdb ): void {
			foreach ( Schema::TABLES as $table ) {
				$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}{$table}" ); // phpcs:ignore WordPress.DB
			}
			delete_option( Migrator::OPTION );
		};

		$drop();
		$this->assertTrue( $this->migrator->run( $this->migrator->steps() ) );
		$stepped = $this->definitions();
		$drop();
		$this->assertTrue( $this->migrator->maybe_migrate(), 'A fresh site gets the current tables in one pass.' );

		$this->assertSame( Migrator::VERSION, $this->migrator->installed_version() );
		$this->assertSame( $stepped, $this->definitions() );
	}

	/**
	 * Columns and indexes of every table, sorted: ALTER TABLE appends the
	 * columns a step adds, so only their order may differ.
	 *
	 * @return array<string, array{columns: list<string>, indexes: list<string>}>
	 */
	private function definitions(): array {
		global $wpdb;
		$definitions = array();
		foreach ( Schema::TABLES as $table ) {
			$name    = $wpdb->prefix . $table;
			$columns = array();
			foreach ( $wpdb->get_results( "SHOW COLUMNS FROM {$name}", ARRAY_A ) as $column ) { // phpcs:ignore WordPress.DB
				$columns[] = implode( ' ', array( $column['Field'], $column['Type'], $column['Null'], (string) $column['Default'], $column['Extra'] ) );
			}
			$indexes = array();
			foreach ( $wpdb->get_results( "SHOW INDEX FROM {$name}", ARRAY_A ) as $index ) { // phpcs:ignore WordPress.DB
				$indexes[] = implode( ' ', array( $index['Key_name'], $index['Seq_in_index'], $index['Column_name'], $index['Non_unique'] ) );
			}
			sort( $columns );
			sort( $indexes );
			$definitions[ $table ] = array(
				'columns' => $columns,
				'indexes' => $indexes,
			);
		}
		return $definitions;
	}

	public function test_update_from_a_version_without_tables(): void {
		// A site updated from lot 3: no tables, no schema version.
		$this->drop_tables();
		delete_option( Migrator::OPTION );

		// BuddyPress loads its components with require on plugins_loaded:
		// running it twice would redeclare their functions.
		remove_action( 'plugins_loaded', 'bp_loaded', 10 );
		do_action( 'plugins_loaded' );

		$this->assertSame( Migrator::VERSION, $this->migrator->installed_version() );
		$this->assertTrue( $this->migrator->table_exists( Schema::decisions_table() ) );
	}

	public function test_version_2_adds_the_review_columns_and_keeps_the_rows(): void {
		global $wpdb;
		// A site updated from lot 4: schema version 1 with one decision.
		$this->drop_tables();
		delete_option( Migrator::OPTION );
		$this->assertTrue( $this->migrator->run( array( 1 => $this->migrator->steps()[1] ) ) );
		$this->assertSame( 1, $this->migrator->installed_version() );
		$this->assertNotContains( 'reviewed_at', $this->columns( Schema::decisions_table() ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Test fixture in the plugin's own table.
		$wpdb->insert(
			Schema::decisions_table(),
			array(
				'source'         => 'comments',
				'object_type'    => 'comment',
				'object_id'      => 7,
				'prompt_version' => 'p',
				'provider'       => 'openrouter',
				'model'          => 'm',
				'status'         => 'auto',
				'created_at'     => '2026-11-05 10:00:00',
			)
		);

		$this->assertTrue( $this->migrator->run( array( 2 => $this->migrator->steps()[2] ) ) );

		$this->assertSame( 2, $this->migrator->installed_version() );
		$columns = $this->columns( Schema::decisions_table() );
		$this->assertContains( 'reviewed_at', $columns );
		$this->assertContains( 'reviewed_by', $columns );
		$this->assertSame( '1', (string) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::decisions_table() . ' WHERE object_id = 7' ) ); // phpcs:ignore WordPress.DB
		$this->assertNotEmpty( $wpdb->get_results( 'SHOW INDEX FROM ' . Schema::decisions_table() . " WHERE Key_name = 'status_reviewed'" ) ); // phpcs:ignore WordPress.DB
		$wpdb->query( 'DELETE FROM ' . Schema::decisions_table() . ' WHERE object_id = 7' ); // phpcs:ignore WordPress.DB
	}

	public function test_running_again_is_a_no_op_and_keeps_rows(): void {
		global $wpdb;
		$this->migrator->maybe_migrate();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Test fixture in the plugin's own table.
		$wpdb->insert(
			Schema::feedback_table(),
			array(
				'decision_id'    => 1,
				'source'         => 'comments',
				'model'          => 'm',
				'prompt_version' => 'p',
				'label'          => 'ham',
				'is_correct'     => 1,
				'feedback_type'  => 'test',
				'created_at'     => '2026-11-05 10:00:00',
			)
		); // phpcs:ignore WordPress.DB

		update_option( Migrator::OPTION, 0 );
		$this->assertTrue( $this->migrator->maybe_migrate() );

		$this->assertSame( '1', (string) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::feedback_table() . " WHERE feedback_type = 'test'" ) ); // phpcs:ignore WordPress.DB
		$wpdb->query( 'DELETE FROM ' . Schema::feedback_table() . " WHERE feedback_type = 'test'" ); // phpcs:ignore WordPress.DB
	}

	public function test_steps_run_in_order_and_a_failed_step_is_retried(): void {
		update_option( Migrator::OPTION, 1 );
		$ran = array();

		$ok = $this->migrator->run(
			array(
				3 => function () use ( &$ran ): bool {
					$ran[] = 3;
					return true;
				},
				2 => function () use ( &$ran ): bool {
					$ran[] = 2;
					return false;
				},
				1 => function () use ( &$ran ): bool {
					$ran[] = 1;
					return true;
				},
			)
		);

		$this->assertFalse( $ok );
		$this->assertSame( array( 2 ), $ran, 'Step 1 is installed, step 3 waits for step 2.' );
		$this->assertSame( 1, $this->migrator->installed_version() );
		$this->assertFalse( get_option( Migrator::LOCK_OPTION ), 'The lock is released.' );
	}

	public function test_a_concurrent_migration_waits_for_the_lock(): void {
		update_option( Migrator::OPTION, 0 );
		add_option( Migrator::LOCK_OPTION, time() );

		$this->assertFalse( $this->migrator->maybe_migrate() );
		$this->assertSame( 0, $this->migrator->installed_version() );

		update_option( Migrator::LOCK_OPTION, time() - 3600 );
		$this->assertTrue( $this->migrator->maybe_migrate(), 'An abandoned lock is taken over.' );
	}
}
