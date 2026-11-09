<?php
/**
 * Threshold suggestions, latency histogram, local days.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Stats;

use SortCapy\Pipeline\Decision;
use SortCapy\Pipeline\DecisionPolicy;
use SortCapy\Sources\Category;
use SortCapy\Sources\SourceSettings;
use SortCapy\Stats\Calibration;
use SortCapy\Stats\DayBounds;
use SortCapy\Stats\LatencyHistogram;
use SortCapy\Stats\ThresholdAdvisor;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * @covers \SortCapy\Stats\ThresholdAdvisor
 * @covers \SortCapy\Stats\LatencyHistogram
 * @covers \SortCapy\Stats\DayBounds
 * @covers \SortCapy\Stats\Calibration::proposed
 * @covers \SortCapy\Stats\Calibration::changes
 * @covers \SortCapy\Stats\Calibration::outcome
 * @covers \SortCapy\Stats\Calibration::same
 * @covers \SortCapy\Pipeline\DecisionPolicy::status
 */
final class ThresholdAdvisorTest extends TestCase {

	/**
	 * Bins from (confidence, total, correct) triples.
	 *
	 * @param list<array{0: float, 1: int, 2: int}> $rows Rows.
	 * @return array<int, array{total: int, correct: int, confidence_sum: float}>
	 */
	private static function bins( array $rows ): array {
		$bins = array();
		foreach ( $rows as $row ) {
			$bin          = (int) floor( round( $row[0] * 100, 6 ) );
			$bins[ $bin ] = array(
				'total'          => ( $bins[ $bin ]['total'] ?? 0 ) + $row[1],
				'correct'        => ( $bins[ $bin ]['correct'] ?? 0 ) + $row[2],
				'confidence_sum' => ( $bins[ $bin ]['confidence_sum'] ?? 0.0 ) + $row[0] * $row[1],
			);
		}
		return $bins;
	}

	private function settings( array $thresholds = array() ): SourceSettings {
		return new SourceSettings(
			true,
			0.85,
			0.6,
			array(
				new Category( 'ham', 'Legitimate', 'Genuine.', 'approve' ),
				new Category( 'spam', 'Spam', 'Ads.', 'spam' ),
			),
			array(),
			array(),
			$thresholds
		);
	}

	public function test_the_lowest_threshold_reaching_95_percent_on_30_answers(): void {
		$bins = self::bins(
			array(
				array( 0.95, 30, 30 ),
				array( 0.72, 20, 19 ),
				array( 0.55, 10, 5 ),
			)
		);
		// 0.55: 60 answers, 54 right (90 %). 0.60 to 0.70: 50, 49 right (98 %).
		$suggestion = ThresholdAdvisor::suggest_auto( $bins );
		$this->assertSame( 0.6, $suggestion['threshold'] );
		$this->assertSame( 50, $suggestion['basis'] );
		$this->assertSame( 0.98, $suggestion['precision'] );
		$this->assertNull( $suggestion['reason'] );
	}

	public function test_no_suggestion_without_30_checked_answers(): void {
		$suggestion = ThresholdAdvisor::suggest_auto( self::bins( array( array( 0.9, 12, 12 ) ) ) );
		$this->assertNull( $suggestion['threshold'] );
		$this->assertSame( ThresholdAdvisor::NOT_ENOUGH, $suggestion['reason'] );
		$this->assertSame( 18, $suggestion['missing'] );

		$this->assertSame( 30, ThresholdAdvisor::suggest_auto( array() )['missing'] );
	}

	public function test_no_suggestion_when_never_precise_enough(): void {
		$suggestion = ThresholdAdvisor::suggest_auto( self::bins( array( array( 0.97, 40, 30 ) ) ) );
		$this->assertNull( $suggestion['threshold'] );
		$this->assertSame( ThresholdAdvisor::NOT_PRECISE, $suggestion['reason'] );
		$this->assertSame( 0, $suggestion['missing'] );
	}

	public function test_suggestions_stay_on_the_grid_and_in_bounds(): void {
		$suggestion = ThresholdAdvisor::suggest_auto( self::bins( array( array( 0.99, 100, 100 ), array( 0.1, 100, 0 ) ) ) );
		$this->assertSame( ThresholdAdvisor::AUTO_MIN, $suggestion['threshold'], 'Never below 0.50.' );

		$floor = ThresholdAdvisor::suggest_floor( self::bins( array( array( 0.99, 100, 100 ), array( 0.45, 40, 34 ), array( 0.25, 40, 10 ) ) ), 0.85 );
		$this->assertSame( 0.3, $floor['threshold'], 'Zone [0.30, 0.85): 34 of 40 right (85 %).' );
		$this->assertSame( 40, $floor['basis'] );
		$this->assertEqualsWithDelta( 0.0, fmod( $floor['threshold'] * 100, 5 ), 1e-9 );
	}

	public function test_a_review_threshold_stays_below_the_automatic_one(): void {
		$floor = ThresholdAdvisor::suggest_floor( self::bins( array( array( 0.86, 50, 50 ) ) ), 0.85 );
		$this->assertNull( $floor['threshold'], 'Nothing between the two thresholds.' );
	}

	public function test_bands_and_counts(): void {
		// A confidence of 1.0 is stored in bin 99.
		$bins  = array(
			99 => array(
				'total'          => 2,
				'correct'        => 2,
				'confidence_sum' => 2.0,
			),
			91 => array(
				'total'          => 2,
				'correct'        => 1,
				'confidence_sum' => 1.82,
			),
			5  => array(
				'total'   => 1,
				'correct' => 0,
			),
		);
		$bands = ThresholdAdvisor::bands( $bins );
		$this->assertCount( 10, $bands );
		$this->assertSame( 1, $bands[0]['feedback'] );
		$this->assertSame( 4, $bands[9]['feedback'] );
		$this->assertSame( 0.75, $bands[9]['accuracy'] );
		$this->assertSame( 0.955, $bands[9]['mean_confidence'] );
		$this->assertNull( $bands[5]['accuracy'] );
		$this->assertSame(
			array(
				'total'   => 3,
				'correct' => 1,
			),
			ThresholdAdvisor::count( $bins, 0.0, 0.92 )
		);
		$this->assertTrue( ThresholdAdvisor::is_big_drop( 0.85, 0.70 ) );
		$this->assertFalse( ThresholdAdvisor::is_big_drop( 0.85, 0.75 ) );
		$this->assertFalse( ThresholdAdvisor::is_big_drop( 0.70, 0.95 ) );
	}

	public function test_a_category_threshold_applies_to_that_category_only(): void {
		$settings = $this->settings( array( 'spam' => 0.7 ) );
		$this->assertSame( Decision::AUTO, DecisionPolicy::status( 0.72, $settings, 'spam' ) );
		$this->assertSame( Decision::SUGGESTED, DecisionPolicy::status( 0.72, $settings, 'ham' ) );
		$this->assertSame( Decision::SUGGESTED, DecisionPolicy::status( 0.72, $settings ) );
		$this->assertSame( 0.85, $settings->auto_threshold_for( 'ham' ) );
	}

	public function test_the_proposal_is_always_valid(): void {
		$none = array(
			'threshold' => null,
			'basis'     => 0,
			'correct'   => 0,
			'precision' => null,
			'reason'    => ThresholdAdvisor::NOT_ENOUGH,
			'missing'   => 30,
		);
		$at   = static fn ( float $threshold ): array => array( 'threshold' => $threshold ) + $none;

		// The Source goes to 0.70, ham's suggestion is the same, spam has no
		// suggestion and keeps its own 0.65 (above the review threshold).
		$proposed = Calibration::proposed(
			$this->settings( array( 'spam' => 0.65 ) ),
			$at( 0.7 ),
			$none,
			array(
				'ham'  => $at( 0.7 ),
				'spam' => $none,
			)
		);
		$this->assertSame(
			array(
				'auto_threshold'      => 0.7,
				'review_floor'        => 0.6,
				'category_thresholds' => array( 'spam' => 0.65 ),
			),
			$proposed,
			'ham equals the Source: no threshold of its own; spam keeps its own.'
		);

		// A review threshold above the automatic one is brought down to it.
		$this->assertSame( 0.5, Calibration::proposed( $this->settings(), $at( 0.5 ), $none, array() )['review_floor'] );
		// A category threshold below the review threshold is raised to it.
		$this->assertSame( 0.6, Calibration::proposed( $this->settings(), $none, $none, array( 'spam' => $at( 0.5 ) ) )['category_thresholds']['spam'] );
	}

	public function test_changes_and_outcome_of_new_thresholds(): void {
		$current   = $this->settings();
		$candidate = $this->settings( array( 'spam' => 0.7 ) );

		$changes = Calibration::changes( $current, $candidate );
		$this->assertCount( 1, $changes );
		$this->assertSame( 'spam', $changes[0]['category'] );
		$this->assertTrue( $changes[0]['big_drop'] );

		$decisions = array(
			'spam'  => array(
				72 => 4,
				90 => 6,
			),
			'other' => array( 99 => 1 ),
		);
		$feedback  = array(
			'spam' => array(
				72 => array(
					'total'   => 2,
					'correct' => 1,
				),
			),
		);
		$this->assertSame(
			array(
				'auto'              => 10,
				'suggested'         => 0,
				'pending_review'    => 1,
				'checked_auto'      => 2,
				'wrong_auto'        => 1,
				'checked_suggested' => 0,
				'wrong_suggested'   => 0,
			),
			Calibration::outcome( $candidate, $decisions, $feedback ),
			'A label that is not a category waits for a human.'
		);
		$this->assertTrue( Calibration::same( Calibration::thresholds( $current ), Calibration::thresholds( $this->settings() ) ) );
		$this->assertFalse( Calibration::same( Calibration::thresholds( $current ), Calibration::thresholds( $candidate ) ) );
	}

	public function test_latency_percentiles_from_buckets(): void {
		$counts = array_fill( 0, LatencyHistogram::size(), 0 );
		// 10 calls between 200 and 300 ms, 10 between 1 and 1.5 s.
		$counts[2] = 10;
		$counts[6] = 10;
		$this->assertSame( 295, LatencyHistogram::percentile( $counts, 0.5 ) );
		$this->assertSame( 1425, LatencyHistogram::percentile( $counts, 0.95 ) );
		$this->assertNull( LatencyHistogram::percentile( array_fill( 0, LatencyHistogram::size(), 0 ), 0.5 ) );
		$this->assertSame( $counts, LatencyHistogram::decode( LatencyHistogram::encode( $counts ) ) );
		$this->assertSame( array_fill( 0, LatencyHistogram::size(), 0 ), LatencyHistogram::decode( '1,2' ) );
		$this->assertSame( 20, array_sum( LatencyHistogram::merge( $counts, array() ) ) );
	}

	public function test_local_days_and_daylight_saving_time(): void {
		$paris = new DayBounds( 'Europe/Paris' );
		// Summer time ends on 2026-10-25, starts on 2026-03-29.
		$this->assertSame( '2026-10-24 22:00:00', $paris->start( '2026-10-25' ) );
		$this->assertSame( '2026-10-25 23:00:00', $paris->end( '2026-10-25' ), 'A 25-hour day.' );
		$this->assertSame( '2026-03-28 23:00:00', $paris->start( '2026-03-29' ) );
		$this->assertSame( '2026-03-29 22:00:00', $paris->end( '2026-03-29' ), 'A 23-hour day.' );
		$this->assertSame( '2026-10-24', $paris->date_of_utc( '2026-10-24 21:59:59' ) );
		$this->assertSame( '2026-10-25', $paris->date_of_utc( '2026-10-24 22:00:00' ) );

		$this->assertSame( array( '2026-02-27', '2026-02-28', '2026-03-01' ), DayBounds::range( '2026-02-27', '2026-03-01' ) );
		$this->assertSame( '2025-12-31', DayBounds::shift( '2026-01-01', -1 ) );
		$this->assertTrue( DayBounds::is_date( '2026-02-28' ) );
		$this->assertFalse( DayBounds::is_date( '2026-02-30' ) );
		$this->assertFalse( DayBounds::is_date( '28/02/2026' ) );
	}
}
