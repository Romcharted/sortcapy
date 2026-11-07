<?php
/**
 * Retention periods.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Privacy;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use SortCapy\Privacy\Retention;

/**
 * @covers \SortCapy\Privacy\Retention
 */
final class RetentionTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\stubTranslationFunctions();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_defaults_follow_the_architecture(): void {
		$this->assertSame(
			array(
				'raw_days'      => 15,
				'decision_days' => 90,
				'feedback_days' => 0,
			),
			( new Retention() )->to_array()
		);
	}

	public function test_stored_values_out_of_range_fall_back_to_the_defaults(): void {
		$retention = Retention::from_array(
			array(
				'raw_days'      => 0,
				'decision_days' => '30',
				'feedback_days' => 99999,
			)
		);
		$this->assertSame( 15, $retention->raw_days );
		$this->assertSame( 30, $retention->decision_days );
		$this->assertSame( 0, $retention->feedback_days );
	}

	public function test_input_is_a_partial_update(): void {
		$retention = Retention::from_input( array( 'feedback_days' => '365' ), new Retention() );
		$this->assertSame( 365, $retention->feedback_days );
		$this->assertSame( 90, $retention->decision_days );
	}

	/**
	 * @dataProvider invalid_input
	 * @param array<string, mixed> $input Input.
	 */
	public function test_invalid_input_is_refused( array $input ): void {
		$this->expectException( \InvalidArgumentException::class );
		Retention::from_input( $input, new Retention() );
	}

	/**
	 * @return array<string, array{array<string, mixed>}>
	 */
	public static function invalid_input(): array {
		return array(
			'zero decision days' => array( array( 'decision_days' => 0 ) ),
			'zero raw days'      => array( array( 'raw_days' => 0 ) ),
			'negative feedback'  => array( array( 'feedback_days' => -1 ) ),
			'too long'           => array( array( 'decision_days' => Retention::MAX_DAYS + 1 ) ),
			'fraction'           => array( array( 'raw_days' => 1.5 ) ),
			'text'               => array( array( 'raw_days' => 'ten' ) ),
		);
	}

	public function test_cutoff_is_a_utc_date(): void {
		$this->assertSame( '2026-10-08 12:00:00', Retention::cutoff( 30, (int) gmmktime( 12, 0, 0, 11, 7, 2026 ) ) );
	}
}
