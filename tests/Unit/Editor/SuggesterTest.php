<?php
/**
 * Block editor suggestions: ranking the terms, limits and cache.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Editor;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use DateTimeZone;
use SortCapy\Editor\SuggestLimits;
use SortCapy\Editor\Suggester;
use SortCapy\Jev\ChoiceAnswer;
use SortCapy\Tests\Unit\Fixtures\FakeClock;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

require_once dirname( __DIR__ ) . '/Fixtures/FakeClock.php';

/**
 * @covers \SortCapy\Editor\Suggester::rank
 * @covers \SortCapy\Editor\SuggestLimits
 */
final class SuggesterTest extends TestCase {

	/**
	 * Transients and options, in memory.
	 *
	 * @var array<string, mixed>
	 */
	private array $store = array();

	protected function set_up(): void {
		parent::set_up();
		$this->store = array();
		Functions\when( 'wp_timezone' )->justReturn( new DateTimeZone( 'Europe/Paris' ) );
		Functions\when( 'get_transient' )->alias( fn ( string $key ) => $this->store[ 't:' . $key ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( string $key, $value ): bool {
				$this->store[ 't:' . $key ] = $value;
				return true;
			}
		);
		Functions\when( 'get_option' )->alias( fn ( string $key ) => $this->store[ 'o:' . $key ] ?? false );
		Functions\when( 'update_option' )->alias(
			function ( string $key, $value ): bool {
				$this->store[ 'o:' . $key ] = $value;
				return true;
			}
		);
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
	}

	public function test_terms_are_ranked_without_none_and_unlikely_terms(): void {
		$ranked = Suggester::rank(
			array(
				new ChoiceAnswer(
					't3',
					0.7,
					array(
						't3'   => 0.7,
						't4'   => 0.2,
						'none' => 0.06,
						't5'   => 0.04,
					)
				),
			)
		);

		$this->assertSame(
			array(
				't3' => 0.7,
				't4' => 0.2,
			),
			$ranked
		);
	}

	public function test_parent_and_child_answers_are_merged(): void {
		$ranked = Suggester::rank(
			array(
				new ChoiceAnswer(
					't1',
					0.8,
					array(
						't1' => 0.8,
						't2' => 0.2,
					)
				),
				new ChoiceAnswer(
					't7',
					0.9,
					array(
						't7' => 0.9,
						't2' => 0.3,
						't8' => 0.1,
					)
				),
			)
		);

		$this->assertSame( array( 't7', 't1', 't2', 't8' ), array_keys( $ranked ) );
		$this->assertSame( 0.3, $ranked['t2'], 'A term asked twice keeps its higher probability.' );
	}

	public function test_an_answer_without_probabilities_gives_its_choice(): void {
		$this->assertSame( array( 't9' => 0.84 ), Suggester::rank( array( new ChoiceAnswer( 't9', 0.84, array() ) ) ) );
		$this->assertSame( array(), Suggester::rank( array( new ChoiceAnswer( 'none', 0.9, array() ) ) ) );
	}

	public function test_a_person_gets_ten_requests_every_ten_minutes(): void {
		$clock  = new FakeClock();
		$limits = new SuggestLimits( $clock );

		for ( $i = 0; $i < SuggestLimits::PER_USER; $i++ ) {
			$this->assertSame( 0, $limits->wait( 7 ) );
			$limits->record( 7, 1000 );
			$clock->time += 10;
		}
		// The first request was made 100 seconds ago.
		$this->assertSame( SuggestLimits::WINDOW - 100, $limits->wait( 7 ) );
		$this->assertSame( 0, $limits->wait( 8 ), 'Another person is not limited.' );

		$clock->time += SuggestLimits::WINDOW - 100;
		$this->assertSame( 0, $limits->wait( 7 ), 'The oldest request left the window.' );
	}

	public function test_the_site_stops_at_its_daily_limit_until_midnight(): void {
		Filters\expectApplied( SuggestLimits::FILTER )->andReturn(
			array(
				'per_user' => 100,
				'window'   => 600,
				'per_day'  => 2,
			)
		);
		// 2027-01-15 22:00 in Paris (21:00 UTC).
		$clock  = new FakeClock( 1_800_046_800.0 );
		$limits = new SuggestLimits( $clock );

		$limits->record( 1, 1500 );
		$limits->record( 2, 2500 );

		$this->assertSame(
			array(
				'calls'      => 2,
				'cost_nanos' => 4000,
			),
			SuggestLimits::usage( (int) $clock->time )
		);
		$this->assertSame( 7200, $limits->wait( 3 ), 'Until midnight, site time.' );

		$clock->time += 7200;
		$this->assertSame( 0, $limits->wait( 3 ) );
		$this->assertSame( 0, SuggestLimits::usage( (int) $clock->time )['calls'], 'A new day starts at zero.' );
	}

	public function test_a_damaged_filter_keeps_the_defaults(): void {
		Filters\expectApplied( SuggestLimits::FILTER )->andReturn( 'nonsense' );
		$this->assertSame(
			array(
				'per_user' => SuggestLimits::PER_USER,
				'window'   => SuggestLimits::WINDOW,
				'per_day'  => SuggestLimits::PER_DAY,
			),
			SuggestLimits::limits()
		);
	}

	public function test_the_cache_key_changes_with_what_is_sent_and_who_asks(): void {
		$key = SuggestLimits::key( 1, array( array( 'title' => 'A' ), 'v1' ) );
		$this->assertSame( $key, SuggestLimits::key( 1, array( array( 'title' => 'A' ), 'v1' ) ) );
		$this->assertNotSame( $key, SuggestLimits::key( 2, array( array( 'title' => 'A' ), 'v1' ) ) );
		$this->assertNotSame( $key, SuggestLimits::key( 1, array( array( 'title' => 'B' ), 'v1' ) ) );
		$this->assertMatchesRegularExpression( '/^c[0-9a-f]{32}$/', $key, 'Only a hash, never the text.' );

		$limits = new SuggestLimits( new FakeClock() );
		$this->assertNull( $limits->cached( $key ) );
		$limits->remember( $key, array( 'suggestions' => array() ) );
		$this->assertSame( array( 'suggestions' => array() ), $limits->cached( $key ) );
	}
}
