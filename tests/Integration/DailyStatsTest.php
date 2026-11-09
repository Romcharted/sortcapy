<?php
/**
 * Daily statistics: rollup, time zone, purge.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Db\DailyStatsRepository;
use SortCapy\Db\Migrator;
use SortCapy\Db\Schema;
use SortCapy\Privacy\Purge;
use SortCapy\Review\Stats;
use SortCapy\Settings\Settings;
use SortCapy\Stats\DailyRollup;
use SortCapy\Stats\DayBounds;
use SortCapy\Tests\Integration\Support\SourceTestCase;

require_once __DIR__ . '/Support/SourceTestCase.php';

// phpcs:disable WordPress.DB -- Test fixtures in the plugin's own tables.

/**
 * @covers \SortCapy\Stats\DailyRollup
 * @covers \SortCapy\Stats\PeriodGroups
 * @covers \SortCapy\Stats\DayBounds
 * @covers \SortCapy\Db\DailyStatsRepository
 */
final class DailyStatsTest extends SourceTestCase {

	/**
	 * 2026-11-05 12:00:00 UTC (13:00 in Paris).
	 */
	private const NOW = 1793880000;

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		$this->clock->time = (float) self::NOW;
		update_option( 'timezone_string', 'Europe/Paris' );
		update_option( 'gmt_offset', '' );
		delete_option( DailyRollup::OPTION );
		$wpdb->query( 'DELETE FROM ' . Schema::decisions_table() );
		$wpdb->query( 'DELETE FROM ' . Schema::feedback_table() );
		$wpdb->query( 'DELETE FROM ' . Schema::stats_daily_table() );
	}

	public function test_the_migration_creates_the_table(): void {
		$this->assertSame( Migrator::VERSION, $this->container_get( Migrator::class )->installed_version() );
		$this->assertTrue( $this->container_get( Migrator::class )->table_exists( Schema::stats_daily_table() ) );
	}

	public function test_stored_days_give_the_same_report_as_the_raw_decisions(): void {
		$this->decision( '2026-11-04 10:00:00', 'comments', 'auto', 0.95, 200, 12000 );
		$this->decision( '2026-11-04 11:00:00', 'comments', 'pending_review', 0.40, 900, 12000 );
		$this->decision( '2026-11-01 09:00:00', 'reviews', 'auto', 0.91, 1200, 10000 );
		$this->decision( '2026-10-20 09:00:00', 'comments', 'error', null, 3000, 0, 'network' );
		$this->decision( '2026-10-20 09:30:00', 'comments', 'suggested', 0.70, 450, 12000, null, 'm2' );
		// Today: always read from the raw decisions.
		$this->decision( '2026-11-05 08:00:00', 'comments', 'auto', 0.99, 150, 12000 );

		$raw = $this->report();
		$this->assertFalse( $raw['latency']['approximate'] );
		$this->assertSame( 6, $raw['totals']['decisions'] );

		$stored = $this->container_get( DailyRollup::class )->catch_up( 60 );
		$this->assertGreaterThan( 0, $stored );
		$this->assertSame( '2026-11-04', get_option( DailyRollup::OPTION ), 'Stored up to yesterday, in the site time zone.' );
		$this->assertNotSame( array(), $this->container_get( DailyStatsRepository::class )->stored_groups( '2026-10-01', '2026-11-04' ) );

		$from_table = $this->report();
		foreach ( array( 'totals', 'by_status', 'by_day', 'sources', 'errors', 'calibration' ) as $key ) {
			$this->assertSame( $raw[ $key ], $from_table[ $key ], $key );
		}
		$this->assertTrue( $from_table['latency']['approximate'] );
		$this->assertSame( 5, $from_table['latency']['samples'], 'The failed call has no latency sample.' );
		$this->assertEqualsWithDelta( $raw['latency']['p50'], $from_table['latency']['p50'], 300, 'Close to the exact median.' );
	}

	public function test_the_report_is_right_while_the_table_is_filled(): void {
		$this->decision( '2026-10-10 10:00:00', 'comments', 'auto', 0.95, 200, 12000 );
		$this->decision( '2026-10-30 10:00:00', 'comments', 'auto', 0.95, 200, 12000 );
		$this->decision( '2026-11-03 10:00:00', 'comments', 'auto', 0.95, 200, 12000 );
		$before = $this->report()['totals']['decisions'];

		// One partial catch-up: only the first days are stored.
		$this->container_get( DailyRollup::class )->catch_up( 5 );
		$this->assertSame( '2026-10-14', get_option( DailyRollup::OPTION ) );
		$this->assertTrue( $this->container_get( DailyRollup::class )->is_behind() );
		$this->assertSame( $before, $this->report()['totals']['decisions'] );

		// The next one jumps over the days without decisions.
		$this->container_get( DailyRollup::class )->catch_up( 5 );
		$this->assertSame( '2026-11-03', get_option( DailyRollup::OPTION ) );
		$this->assertSame( $before, $this->report()['totals']['decisions'] );
	}

	public function test_days_follow_the_site_time_zone_across_a_clock_change(): void {
		// Paris leaves summer time on 2026-10-25 at 01:00 UTC: that local day lasts 25 hours.
		$days = new DayBounds( 'Europe/Paris' );
		$this->assertSame( '2026-10-24 22:00:00', $days->start( '2026-10-25' ) );
		$this->assertSame( '2026-10-25 23:00:00', $days->end( '2026-10-25' ) );

		$this->decision( '2026-10-24 21:59:59', 'comments', 'auto', 0.9, 100, 1 ); // 23:59:59 on the 24th (CEST).
		$this->decision( '2026-10-24 22:00:00', 'comments', 'auto', 0.9, 100, 1 ); // Midnight on the 25th.
		$this->decision( '2026-10-25 22:59:59', 'comments', 'auto', 0.9, 100, 1 ); // 23:59:59 on the 25th (CET).
		$this->decision( '2026-10-25 23:00:00', 'comments', 'auto', 0.9, 100, 1 ); // Midnight on the 26th.

		$expected = array(
			'2026-10-24' => 1,
			'2026-10-25' => 2,
			'2026-10-26' => 1,
		);
		$this->assertSame( $expected, $this->days_of( $this->report() ), 'From the raw decisions.' );

		$this->container_get( DailyRollup::class )->catch_up( 60 );
		$this->assertSame( $expected, $this->days_of( $this->report() ), 'From the daily table.' );
	}

	public function test_the_purge_stores_a_day_before_deleting_its_decisions(): void {
		$this->container_get( Settings::class )->update_data( array( 'decision_days' => 10 ) );
		$old = $this->decision( '2026-10-20 10:00:00', 'comments', 'auto', 0.95, 200, 12000 );

		$counts = $this->container_get( Purge::class )->purge_once( Purge::BATCH );

		$this->assertSame( 1, $counts['decisions'] );
		$this->assertFalse( $this->exists( $old ) );
		$this->assertNotNull( get_option( DailyRollup::OPTION, null ) );
		$this->assertSame( 1, $this->report()['totals']['decisions'], 'The purged decision is still counted.' );
	}

	public function test_days_the_purge_started_on_are_never_recomputed(): void {
		$this->container_get( Settings::class )->update_data( array( 'decision_days' => 10 ) );
		$this->decision( '2026-10-20 10:00:00', 'comments', 'auto', 0.95, 200, 12000 );
		$this->container_get( DailyRollup::class )->catch_up( 60 );
		$this->container_get( Purge::class )->purge_once( Purge::BATCH );

		$result = $this->container_get( DailyRollup::class )->rebuild( '2026-10-20', '2026-11-04' );

		$this->assertContains( '2026-10-20', $result['skipped'] );
		$this->assertNotContains( '2026-10-20', $result['rebuilt'] );
		$this->assertSame( 1, $this->report()['totals']['decisions'], 'The stored figures of that day are kept.' );
	}

	public function test_volumes_per_category_are_the_same_from_both_places(): void {
		$this->decision( '2026-11-03 10:00:00', 'comments', 'auto', 0.95, 200, 12000, null, 'm1', 'spam' );
		$this->decision( '2026-11-03 11:00:00', 'comments', 'suggested', 0.70, 200, 12000, null, 'm1', 'spam' );
		$this->decision( '2026-11-04 10:00:00', 'comments', 'auto', 0.95, 200, 12000, null, 'm1', 'ham' );
		$this->decision( '2026-11-04 11:00:00', 'comments', 'error', null, 3000, 0, 'timeout' );
		$this->decision( '2026-11-04 12:00:00', 'reviews', 'pending_review', 0.40, 200, 12000, null, 'm1', 'ham' );

		$raw = $this->container_get( Stats::class )->volumes( 30, self::NOW );
		$this->container_get( DailyRollup::class )->catch_up( 60 );
		$stored = $this->container_get( Stats::class )->volumes( 30, self::NOW );
		$this->assertSame( $raw, $stored );

		$comments = array_column( $stored['sources'], null, 'id' )['comments'];
		$this->assertSame( 4, $comments['decisions'] );
		$this->assertSame( 1, $comments['errors'] );
		$categories = array_column( $comments['categories'], null, 'id' );
		$this->assertSame( array( 'ham', 'spam', 'toxic', '' ), array_keys( $categories ), 'The Source\'s order, then no category.' );
		$this->assertSame( 'Spam', $categories['spam']['label'] );
		$this->assertSame( 2, $categories['spam']['decisions'] );
		$this->assertSame( 1, $categories['spam']['auto'] );
		$this->assertSame( 1, $categories['spam']['suggested'] );
		$this->assertSame( 0, $categories['toxic']['decisions'] );
		$this->assertSame( 1, $categories['']['decisions'], 'The failed call.' );

		$only = $this->container_get( Stats::class )->volumes( 30, self::NOW, 'reviews' );
		$this->assertSame( array( 'reviews' ), array_column( $only['sources'], 'id' ) );
		$this->assertSame( 1, $only['sources'][0]['categories'][0]['pending_review'] );
	}

	public function test_a_review_after_the_rollup_is_caught_by_the_refresh(): void {
		$id = $this->decision( '2026-11-03 10:00:00', 'comments', 'pending_review', 0.40, 200, 12000 );
		$this->container_get( DailyRollup::class )->catch_up( 60 );
		$this->assertSame( array( 'pending_review' ), array_column( $this->report()['by_status'], 'status' ) );

		global $wpdb;
		$wpdb->update( Schema::decisions_table(), array( 'status' => 'auto' ), array( 'id' => $id ) );
		$this->container_get( DailyRollup::class )->refresh_recent();

		$this->assertSame( array( 'auto' ), array_column( $this->report()['by_status'], 'status' ) );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function report(): array {
		return $this->container_get( Stats::class )->report( 30, self::NOW );
	}

	/**
	 * Days with decisions: date => total.
	 *
	 * @param array<string, mixed> $report Report.
	 * @return array<string, int>
	 */
	private function days_of( array $report ): array {
		$days = array();
		foreach ( $report['by_day'] as $day ) {
			if ( $day['total'] > 0 ) {
				$days[ $day['date'] ] = $day['total'];
			}
		}
		return $days;
	}

	private function decision( string $created_at, string $source, string $status, ?float $confidence, int $latency, int $cost, ?string $error = null, string $model = 'm1', string $label = 'ham' ): int {
		global $wpdb;
		$wpdb->insert(
			Schema::decisions_table(),
			array(
				'source'         => $source,
				'object_type'    => 'comment',
				'object_id'      => wp_rand( 1, 100000 ),
				'context'        => 'realtime',
				'prompt_version' => 'pv-a',
				'label'          => null === $confidence ? null : $label,
				'confidence'     => $confidence,
				'provider'       => 'openrouter',
				'model'          => $model,
				'cost_nanos'     => $cost,
				'latency_ms'     => $latency,
				'status'         => $status,
				'error_code'     => $error,
				'created_at'     => $created_at,
			)
		);
		return (int) $wpdb->insert_id;
	}

	private function exists( int $id ): bool {
		global $wpdb;
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Schema::decisions_table() . ' WHERE id = %d', $id ) );
	}
}
