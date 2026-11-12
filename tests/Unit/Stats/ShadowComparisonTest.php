<?php
/**
 * Folding shadow rows into a comparison (lot 20.2).
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Stats;

use SortCapy\Stats\ShadowComparison;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * @covers \SortCapy\Stats\ShadowComparison
 */
final class ShadowComparisonTest extends TestCase {

	public function test_confidence_bands_and_latency_buckets(): void {
		$this->assertSame( 0, ShadowComparison::band( 0.42 ) );
		$this->assertSame( 1, ShadowComparison::band( 0.6 ) );
		$this->assertSame( 3, ShadowComparison::band( 0.89 ) );
		$this->assertSame( 4, ShadowComparison::band( 1.0 ) );

		$this->assertSame( 0, ShadowComparison::bucket( 40 ) );
		$this->assertSame( 5, ShadowComparison::bucket( 900 ) );
		$this->assertSame( 11, ShadowComparison::bucket( 25000 ) );
	}

	/**
	 * @param array<string, mixed> $changes Overrides.
	 * @return array<string, mixed>
	 */
	private function pair( array $changes = array() ): array {
		return $changes + array(
			'id'                => 1,
			'source'            => 'comments',
			'provider'          => 'google',
			'requested_model'   => 'gemini-decision-1',
			'model'             => 'gemini-decision-1',
			'label'             => 'spam',
			'confidence'        => 0.95,
			'would_status'      => 'auto',
			'latency_ms'        => 900,
			'cost_nanos'        => 200,
			'error_code'        => null,
			'created_at'        => '2026-11-12 10:00:00',
			'active_provider'   => 'openrouter',
			'active_model'      => 'typesafe/jev-1.14-20261014',
			'active_label'      => 'spam',
			'active_confidence' => 0.97,
			'active_status'     => 'auto',
			'active_latency_ms' => 400,
			'active_cost_nanos' => 13020,
			'human'             => null,
		);
	}

	public function test_agreement_accuracy_calibration_and_skips_are_counted_on_the_same_items(): void {
		$fold  = new \ReflectionMethod( ShadowComparison::class, 'empty_group' );
		$group = $fold->invoke( null, $this->pair() );

		$group = ShadowComparison::fold( $group, $this->pair() );
		$group = ShadowComparison::fold(
			$group,
			$this->pair(
				array(
					'label'        => 'ham',
					'confidence'   => 0.65,
					'would_status' => 'suggested',
					'human'        => 'ham',
					'created_at'   => '2026-11-12 11:00:00',
				)
			)
		);
		$group = ShadowComparison::fold(
			$group,
			$this->pair(
				array(
					'label'      => null,
					'confidence' => null,
					'error_code' => 'too_long',
					'cost_nanos' => 0,
				)
			)
		);

		$this->assertSame( 3, $group['rows'] );
		$this->assertSame( 2, $group['pairs'] );
		$this->assertSame( 1, $group['agree'] );
		$this->assertSame( array( "spam\nham" => 1 ), $group['disagreements'] );
		$this->assertSame( 1, $group['checked'] );
		$this->assertSame(
			array(
				'active' => 0,
				'shadow' => 1,
			),
			$group['correct'],
			'The person sided with the shadow model.'
		);
		$this->assertSame( 1, $group['bands'][1]['shadow']['answers'], '0.65 is in the 0.6–0.7 band.' );
		$this->assertSame( 1, $group['bands'][4]['active']['answers'] );
		$this->assertSame( 0, $group['bands'][4]['active']['correct'] );
		$this->assertSame( array( 'too_long' => 1 ), $group['skipped'] );
		$this->assertSame( 2, $group['auto']['active'] );
		$this->assertSame( 1, $group['auto']['shadow'] );
		$this->assertSame( 400, $group['cost']['shadow'] );
		$this->assertSame( 26040, $group['cost']['active'] );
		$this->assertSame( '2026-11-12 11:00:00', $group['last_seen'] );
	}
}
