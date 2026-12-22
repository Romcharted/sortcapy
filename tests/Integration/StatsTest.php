<?php
/**
 * Dashboard figures on a fixed data set.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Capabilities;
use SortCapy\Db\Schema;
use SortCapy\Db\StatsRepository;
use SortCapy\Review\Stats;
use SortCapy\Stats\DailyRollup;
use SortCapy\Tests\Integration\Support\SourceTestCase;
use WP_REST_Request;

require_once __DIR__ . '/Support/SourceTestCase.php';

/**
 * Seven decisions and seven feedback rows written directly in the tables,
 * with every figure computed by hand in the comments below.
 *
 * @covers \SortCapy\Review\Stats
 * @covers \SortCapy\Db\StatsRepository
 * @covers \SortCapy\Rest\StatsController
 */
final class StatsTest extends SourceTestCase {

	/**
	 * 2026-11-05 12:00:00 UTC.
	 */
	private const NOW = 1793880000;

	/**
	 * Decision identifiers by name.
	 *
	 * @var array<string, int>
	 */
	private array $d = array();

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		update_option( 'gmt_offset', '0' );
		update_option( 'timezone_string', '' );
		// The daily statistics are not filled: every day is read from the decisions.
		delete_option( DailyRollup::OPTION );
		// phpcs:disable WordPress.DB -- Test fixture in the plugin's own tables.
		$wpdb->query( 'DELETE FROM ' . Schema::decisions_table() );
		$wpdb->query( 'DELETE FROM ' . Schema::feedback_table() );
		$wpdb->query( 'DELETE FROM ' . Schema::stats_daily_table() );
		// phpcs:enable

		// name => source, object, status, label, confidence, latency, cost, error, created (seconds before NOW).
		$rows = array(
			'd1' => array( 'comments', 101, 'auto', 'ham', 0.95, 200, 12000, null, DAY_IN_SECONDS ),
			'd2' => array( 'comments', 102, 'auto', 'spam', 0.97, 300, 12000, null, DAY_IN_SECONDS ),
			'd3' => array( 'comments', 103, 'suggested', 'ham', 0.70, 400, 12000, null, 3 * HOUR_IN_SECONDS ),
			'd4' => array( 'comments', 104, 'pending_review', 'spam', 0.40, 500, 12000, null, 2 * HOUR_IN_SECONDS ),
			'd5' => array( 'comments', 105, 'error', null, null, 3000, 0, 'network', HOUR_IN_SECONDS ),
			'd6' => array( 'reviews', 106, 'auto', 'ham', 0.92, 100, 10000, null, 1800 ),
			'd7' => array( 'comments', 107, 'auto', 'spam', 0.99, 50, 12000, null, 40 * DAY_IN_SECONDS ),
		);
		foreach ( $rows as $name => $row ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->insert(
				Schema::decisions_table(),
				array(
					'source'         => $row[0],
					'object_type'    => 'comment',
					'object_id'      => $row[1],
					'context'        => 'realtime',
					'prompt_version' => 'pv-a',
					'label'          => $row[3],
					'confidence'     => $row[4],
					'provider'       => 'openrouter',
					'model'          => 'm1',
					'cost_nanos'     => $row[6],
					'latency_ms'     => $row[5],
					'status'         => $row[2],
					'error_code'     => $row[7],
					'created_at'     => gmdate( 'Y-m-d H:i:s', self::NOW - $row[8] ),
				)
			);
			$this->d[ $name ] = (int) $wpdb->insert_id;
		}

		// decision, source, model, version, predicted, label, confidence, type.
		$feedback = array(
			array( 'd1', 'comments', 'm1', 'pv-a', 'ham', 'ham', 0.95, 'confirmed' ),
			array( 'd2', 'comments', 'm1', 'pv-a', 'spam', 'ham', 0.97, 'corrected' ),
			array( 'd3', 'comments', 'm1', 'pv-b', 'ham', 'ham', 0.70, 'confirmed' ),
			// The reviewer changed their mind: only this row counts for d3.
			array( 'd3', 'comments', 'm1', 'pv-b', 'ham', 'toxic', 0.70, 'corrected' ),
			array( 'd4', 'comments', 'm2', 'pv-b', 'spam', 'spam', 0.40, 'confirmed' ),
			// A failed attempt labelled by a human: no prediction to measure.
			array( 'd5', 'comments', 'm1', 'pv-a', null, 'spam', null, 'corrected' ),
			array( 'd6', 'reviews', 'm1', 'pv-a', 'ham', 'ham', 0.92, 'implicit_status_change' ),
		);
		foreach ( $feedback as $row ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->insert(
				Schema::feedback_table(),
				array(
					'decision_id'    => $this->d[ $row[0] ],
					'source'         => $row[1],
					'model'          => $row[2],
					'prompt_version' => $row[3],
					'predicted'      => $row[4],
					'label'          => $row[5],
					'confidence'     => $row[6],
					'is_correct'     => $row[4] === $row[5] ? 1 : 0,
					'feedback_type'  => $row[7],
					'created_at'     => gmdate( 'Y-m-d H:i:s', self::NOW - 600 ),
				)
			);
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	private function report(): array {
		return $this->container_get( Stats::class )->report( 30, self::NOW );
	}

	public function test_volume_statuses_cost_and_errors(): void {
		$report = $this->report();

		// d7 is 40 days old: outside the 30-day period.
		$this->assertSame( 6, $report['totals']['decisions'] );
		$this->assertSame( 1, $report['totals']['errors'] );
		$this->assertSame( 0.1667, $report['totals']['error_rate'] );
		$this->assertSame( 4 * 12000 + 10000, $report['totals']['cost_nanos'] );
		$this->assertSame(
			array(
				array(
					'status' => 'auto',
					'count'  => 3,
				),
				array(
					'status' => 'error',
					'count'  => 1,
				),
				array(
					'status' => 'pending_review',
					'count'  => 1,
				),
				array(
					'status' => 'suggested',
					'count'  => 1,
				),
			),
			$report['by_status']
		);
		$this->assertSame(
			array(
				array(
					'code'  => 'network',
					'count' => 1,
				),
			),
			$report['errors']
		);
		$this->assertSame( '2026-10-07T00:00:00+00:00', $report['period']['since'] );
	}

	public function test_previous_period_has_the_same_figures_one_period_later(): void {
		$current = $this->report();

		// Thirty days later, the whole period is the one before.
		$previous = $this->container_get( Stats::class )->previous( 30, self::NOW + 30 * DAY_IN_SECONDS );

		$this->assertSame(
			array(
				'decisions'    => $current['totals']['decisions'],
				'errors'       => $current['totals']['errors'],
				'spam_stopped' => $current['spam']['stopped'],
				'cost_nanos'   => $current['totals']['cost_nanos'],
				'feedback'     => $current['totals']['feedback'],
				'accuracy'     => $current['totals']['accuracy'],
			),
			$previous
		);
	}

	public function test_previous_period_ends_where_the_period_starts(): void {
		// Seen from 6 November: 26 September (the first decision, 40 days
		// before 5 November) to 16 October. Nothing of November counts.
		$this->assertSame(
			array(
				'decisions'    => 1,
				'errors'       => 0,
				'spam_stopped' => 1,
				'cost_nanos'   => 12000,
				'feedback'     => 0,
				'accuracy'     => null,
			),
			$this->container_get( Stats::class )->previous( 21, self::NOW + DAY_IN_SECONDS )
		);
	}

	public function test_no_previous_period_before_the_first_decision(): void {
		// The first decision is 40 days old, the period before starts 59 days ago.
		$this->assertNull( $this->container_get( Stats::class )->previous( 30, self::NOW ) );
	}

	public function test_spam_stopped_and_messages_by_category(): void {
		$report = $this->report();

		// d2 stopped automatically, d4 waits for a human; d7 is too old.
		$this->assertSame(
			array(
				'stopped' => 1,
				'held'    => 1,
			),
			$report['spam']
		);
		$this->assertSame(
			array(
				array(
					'source'       => 'comments',
					'source_label' => 'Comments',
					'category'     => 'ham',
					'label'        => 'Legitimate',
					'decisions'    => 2,
					'auto'         => 1,
				),
				array(
					'source'       => 'comments',
					'source_label' => 'Comments',
					'category'     => 'spam',
					'label'        => 'Spam',
					'decisions'    => 2,
					'auto'         => 1,
				),
				// A Source that is no longer registered comes last, by its id.
				array(
					'source'       => 'reviews',
					'source_label' => 'reviews',
					'category'     => 'ham',
					'label'        => 'ham',
					'decisions'    => 1,
					'auto'         => 1,
				),
			),
			$report['by_category']
		);
	}

	public function test_volume_per_day_includes_empty_days(): void {
		$days = $this->report()['by_day'];

		$this->assertCount( 30, $days );
		$this->assertSame( '2026-10-07', $days[0]['date'] );
		$this->assertSame( 0, $days[0]['total'] );
		$this->assertSame(
			array(
				'date'    => '2026-11-04',
				'total'   => 2,
				'sources' => array( 'comments' => 2 ),
				'failed'  => array(),
			),
			$days[28]
		);
		$this->assertSame(
			array(
				'date'    => '2026-11-05',
				'total'   => 4,
				'sources' => array(
					'comments' => 3,
					'reviews'  => 1,
				),
				'failed'  => array( 'comments' => 1 ),
			),
			$days[29]
		);
	}

	public function test_latency_percentiles_use_answered_calls_only(): void {
		// Answered calls: 100, 200, 300, 400, 500 ms (the 3,000 ms error is left out).
		$this->assertSame(
			array(
				'p50'         => 300,
				'p95'         => 500,
				'samples'     => 5,
				'approximate' => false,
			),
			$this->report()['latency']
		);
	}

	public function test_accuracy_uses_the_latest_feedback_of_each_decision(): void {
		$report = $this->report();

		// d1 right, d2 wrong, d3 wrong (latest row), d4 right, d6 right; d5 has no prediction.
		$this->assertSame( 5, $report['totals']['feedback'] );
		$this->assertSame( 3, $report['totals']['correct'] );
		$this->assertSame( 0.6, $report['totals']['accuracy'] );

		$sources = array_column( $report['sources'], null, 'id' );
		$this->assertSame( 4, $sources['comments']['feedback'] );
		$this->assertSame( 0.5, $sources['comments']['accuracy'] );
		$this->assertSame( 5, $sources['comments']['decisions'] );
		$this->assertSame( 1, $sources['comments']['errors'] );
		$this->assertSame( 1.0, $sources['reviews']['accuracy'] );

		$versions = array_map(
			static fn ( array $version ): array => array( $version['model'], $version['prompt_version'], $version['feedback'], $version['correct'], $version['accuracy'], $version['current'] ),
			$sources['comments']['versions']
		);
		$this->assertSame(
			array(
				array( 'm1', 'pv-a', 2, 1, 0.5, false ),
				array( 'm1', 'pv-b', 1, 0, 0.0, false ),
				array( 'm2', 'pv-b', 1, 1, 1.0, false ),
			),
			$versions
		);
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{12}$/', (string) $sources['comments']['current_prompt_version'] );
	}

	public function test_calibration_by_bands_of_a_tenth(): void {
		$bands = $this->report()['calibration'];

		$this->assertCount( 10, $bands );
		// 0.95 (right), 0.97 (wrong) and 0.92 (right) fall in the 0.9 band.
		$this->assertSame(
			array(
				'from'            => 0.9,
				'to'              => 1.0,
				'feedback'        => 3,
				'correct'         => 2,
				'accuracy'        => 0.6667,
				'mean_confidence' => 0.9467,
			),
			$bands[9]
		);
		$this->assertSame( 1, $bands[7]['feedback'] );
		$this->assertSame( 0.0, $bands[7]['accuracy'] );
		$this->assertSame( 1.0, $bands[4]['accuracy'] );
		$this->assertSame( 0, $bands[0]['feedback'] );
		$this->assertNull( $bands[0]['accuracy'] );
	}

	public function test_the_queue_and_its_oldest_item(): void {
		// d4 (pending_review) and d5 (error) wait for a human; d4 is older.
		$queue = $this->report()['queue'];

		$this->assertSame( 2, $queue['size'] );
		$this->assertSame( '2026-11-05T10:00:00+00:00', $queue['oldest'] );
	}

	public function test_nearest_rank(): void {
		$this->assertSame( 0, StatsRepository::rank( 1, 0.5 ) );
		$this->assertSame( 0, StatsRepository::rank( 2, 0.5 ) );
		$this->assertSame( 49, StatsRepository::rank( 100, 0.5 ) );
		$this->assertSame( 94, StatsRepository::rank( 100, 0.95 ) );
		$this->assertSame( 18, StatsRepository::rank( 20, 0.95 ) );
	}

	public function test_the_route(): void {
		get_role( 'administrator' )->add_cap( Capabilities::REVIEW );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$request = new WP_REST_Request( 'GET', '/sortcapy/v1/stats' );
		$request->set_param( 'days', 7 );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertTrue( $data['has_key'] );
		$this->assertSame( 7, $data['period']['days'] );
		$this->assertCount( 7, $data['by_day'] );

		$request->set_param( 'days', 0 );
		$this->assertSame( 400, rest_do_request( $request )->get_status() );
	}
}
