<?php
/**
 * Estimate range, selection sanitising and job helpers (no WordPress).
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Jobs;

use SortCapy\Jobs\Estimator;
use SortCapy\Jobs\Job;
use SortCapy\Sources\BulkSelection;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * @covers \SortCapy\Jobs\Estimator
 * @covers \SortCapy\Jobs\Estimate
 * @covers \SortCapy\Sources\BulkSelection
 * @covers \SortCapy\Jobs\Job
 */
final class BulkMathTest extends TestCase {

	private const STATUSES = array(
		'pending'  => 'Waiting',
		'approved' => 'Approved',
	);

	public function test_a_steady_sample_gives_plus_or_minus_25_percent(): void {
		$estimate = Estimator::from_sample( 1000, array_fill( 0, 25, 500 ), 0.042 );

		// 1 000 × 500 tokens × 42 nanodollars = $0.021.
		$this->assertSame( 25, $estimate->sample_size );
		$this->assertSame( 0.25, $estimate->margin );
		$this->assertSame( 15750000, $estimate->low_nanos );
		$this->assertSame( 26250000, $estimate->high_nanos );
	}

	public function test_a_scattered_sample_widens_the_range(): void {
		$tokens   = array( 100, 100, 100, 3000 );
		$estimate = Estimator::from_sample( 100, $tokens, 0.042 );

		$this->assertGreaterThan( 0.25, $estimate->margin );
		$this->assertLessThanOrEqual( Estimator::MAX_MARGIN, $estimate->margin );
		$this->assertSame( 0, $estimate->low_nanos, 'At most -100 %.' );
	}

	public function test_an_empty_sample_gives_no_range(): void {
		$estimate = Estimator::from_sample( 12, array(), 0.042, 0, 'rate_limited' );

		$this->assertSame( 12, $estimate->count );
		$this->assertSame( 0, $estimate->sample_size );
		$this->assertSame( 'rate_limited', $estimate->to_array()['error'] );
	}

	public function test_the_selection_is_sanitised(): void {
		$selection = BulkSelection::from_array(
			array(
				'status'       => 'spam',
				'after'        => '2026-02-30',
				'before'       => '2026-03-01',
				'unclassified' => 'false',
			),
			self::STATUSES
		);

		$this->assertSame( 'pending', $selection->status, 'An unknown status becomes the first one.' );
		$this->assertSame( '', $selection->after, 'An impossible day is dropped.' );
		$this->assertSame( '2026-03-01', $selection->before );
		$this->assertFalse( $selection->unclassified );
		$this->assertTrue( BulkSelection::from_array( array(), self::STATUSES )->unclassified, 'Skips classified objects by default.' );

		$swapped = BulkSelection::from_array(
			array(
				'status' => 'approved',
				'after'  => '2026-05-01',
				'before' => '2026-01-01',
			),
			self::STATUSES
		);
		$this->assertSame( array( '2026-01-01', '2026-05-01' ), array( $swapped->after, $swapped->before ) );
	}

	public function test_a_job_from_a_row(): void {
		$job = Job::from_row(
			array(
				'id'                  => '4',
				'source'              => 'posts',
				'status'              => 'paused',
				'selection'           => '{"status":"publish","after":"","before":"","unclassified":true}',
				'total'               => '10',
				'processed'           => '3',
				'skipped'             => '1',
				'failed'              => '1',
				'batch_size'          => '0',
				'estimate_low_nanos'  => null,
				'estimate_high_nanos' => '900',
				'last_error'          => '',
			)
		);

		$this->assertSame( 5, $job->handled() );
		$this->assertSame( 1, $job->batch_size, 'Never zero.' );
		$this->assertNull( $job->estimate_low_nanos );
		$this->assertSame( 900, $job->estimate_high_nanos );
		$this->assertNull( $job->last_error );
		$this->assertSame( 'publish', $job->selection['status'] );
		$this->assertTrue( $job->is_active() );
		$this->assertTrue( $job->is_resumable() );
	}
}
