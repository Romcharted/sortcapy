<?php
/**
 * Pure helpers of the review and statistics code.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Review;

use PHPUnit\Framework\TestCase;
use SortCapy\Db\StatsRepository;
use SortCapy\Review\Stats;
use SortCapy\Sources\Preview;

/**
 * @covers \SortCapy\Db\StatsRepository::rank
 * @covers \SortCapy\Review\Stats::ratio
 * @covers \SortCapy\Sources\Preview::excerpt
 */
final class StatsHelpersTest extends TestCase {

	/**
	 * @return array<string, array{int, float, int}>
	 */
	public static function ranks(): array {
		return array(
			'one sample'     => array( 1, 0.95, 0 ),
			'median of two'  => array( 2, 0.5, 0 ),
			'median of five' => array( 5, 0.5, 2 ),
			'p95 of five'    => array( 5, 0.95, 4 ),
			'p95 of twenty'  => array( 20, 0.95, 18 ),
			'p95 of a ton'   => array( 1000, 0.95, 949 ),
			'p50 of hundred' => array( 100, 0.5, 49 ),
			'float rounding' => array( 10, 0.7, 6 ),
		);
	}

	/**
	 * @dataProvider ranks
	 */
	public function test_nearest_rank( int $samples, float $p, int $offset ): void {
		$this->assertSame( $offset, StatsRepository::rank( $samples, $p ) );
	}

	public function test_ratio(): void {
		$this->assertNull( Stats::ratio( 0, 0 ) );
		$this->assertSame( 0.6667, Stats::ratio( 2, 3 ) );
		$this->assertSame( 1.0, Stats::ratio( 4, 4 ) );
	}

	public function test_excerpt_cuts_on_a_word(): void {
		$this->assertSame( 'Short text', Preview::excerpt( 'Short text' ) );

		$long    = str_repeat( 'lorem ipsum ', 40 );
		$excerpt = Preview::excerpt( $long );
		$this->assertLessThanOrEqual( Preview::EXCERPT_MAX + 1, mb_strlen( $excerpt ) );
		$this->assertStringEndsWith( 'ipsum…', $excerpt );
	}
}
