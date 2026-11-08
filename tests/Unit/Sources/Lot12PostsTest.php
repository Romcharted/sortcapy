<?php
/**
 * Lot 12: parent and child terms, text length shared with custom fields.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Sources;

use Brain\Monkey\Functions;
use ReflectionClass;
use SortCapy\Db\MetaMirror;
use SortCapy\Jev\ChoiceAnswer;
use SortCapy\Jev\Result;
use SortCapy\Jev\Usage;
use SortCapy\Pipeline\Decision;
use SortCapy\Pipeline\DecisionPolicy;
use SortCapy\Pipeline\RealtimeGate;
use SortCapy\Pipeline\Scheduler;
use SortCapy\Review\ReviewGuard;
use SortCapy\Sources\Category;
use SortCapy\Sources\Forms\PersonalData;
use SortCapy\Sources\Posts\MetaFields;
use SortCapy\Sources\Posts\PostsSource;
use SortCapy\Sources\SourceSettings;
use SortCapy\Sources\SourceSettingsStore;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * @covers \SortCapy\Sources\Posts\PostsSource::refine
 * @covers \SortCapy\Sources\Posts\PostsSource::share
 * @covers \SortCapy\Sources\Source::choice
 * @covers \SortCapy\Pipeline\DecisionPolicy::decide
 */
final class Lot12PostsTest extends TestCase {

	public function set_up(): void {
		parent::set_up();
		Functions\stubTranslationFunctions();
	}

	/**
	 * A Posts Source whose collaborators are never called by these tests.
	 */
	public static function source(): PostsSource {
		$gate = ( new ReflectionClass( RealtimeGate::class ) )->newInstanceWithoutConstructor();
		return new PostsSource( new SourceSettingsStore(), new MetaMirror(), new ReviewGuard(), new MetaFields( new PersonalData() ), new Scheduler(), $gate );
	}

	private static function settings(): SourceSettings {
		return new SourceSettings(
			true,
			0.85,
			0.6,
			array(
				new Category( 't1', 'Food', 'Food: recipes.', 'assign' ),
				new Category( 't2', 'Food › Desserts', 'Food › Desserts: cakes.', 'assign' ),
				new Category( 'none', 'None of these', 'None.', 'none' ),
			)
		);
	}

	private static function answer( string $choice, float $confidence ): ChoiceAnswer {
		return new ChoiceAnswer( $choice, $confidence, array( $choice => $confidence ) );
	}

	public function test_the_child_wins_with_the_lower_confidence_when_it_stays_in_the_parent_band(): void {
		$chosen = PostsSource::refine( self::answer( 't1', 0.97 ), self::answer( 't2', 0.9 ), 't1', self::settings() );

		$this->assertSame( 't2', $chosen->choice );
		$this->assertSame( 0.9, $chosen->confidence() );
		$this->assertSame( array( 't2' => 0.9 ), $chosen->probabilities );
	}

	public function test_a_child_of_another_parent_is_ignored(): void {
		$chosen = PostsSource::refine( self::answer( 't3', 0.95 ), self::answer( 't2', 0.99 ), 't1', self::settings() );

		$this->assertSame( 't3', $chosen->choice );
		$this->assertSame( 0.95, $chosen->confidence() );
	}

	/**
	 * @return array<string, array{0: float, 1: float, 2: string}>
	 */
	public static function bands(): array {
		return array(
			'auto parent, suggested child'     => array( 0.95, 0.84, 't1' ),
			'auto parent, child at auto'       => array( 0.95, 0.85, 't2' ),
			'suggested parent, child below it' => array( 0.7, 0.59, 't1' ),
			'suggested parent, surer child'    => array( 0.7, 0.99, 't2' ),
			'suggested parent, child at floor' => array( 0.7, 0.6, 't2' ),
			'review parent, any child'         => array( 0.5, 0.1, 't2' ),
		);
	}

	/**
	 * @dataProvider bands
	 */
	public function test_a_child_below_the_parent_band_falls_back_to_the_parent( float $top, float $child, string $expected ): void {
		$chosen = PostsSource::refine( self::answer( 't1', $top ), self::answer( 't2', $child ), 't1', self::settings() );

		$this->assertSame( $expected, $chosen->choice );
		$this->assertSame( DecisionPolicy::status( $top, self::settings() ), DecisionPolicy::status( $chosen->confidence(), self::settings() ), 'A more precise term never changes the status.' );
	}

	public function test_the_parent_alone_when_there_is_no_usable_child(): void {
		$settings = self::settings();
		$parent   = self::answer( 't1', 0.9 );

		$this->assertSame( $parent, PostsSource::refine( $parent, null, null, $settings ), 'No child question.' );
		$this->assertSame( $parent, PostsSource::refine( $parent, self::answer( 'none', 0.99 ), null, $settings ), 'No child fits.' );
		$this->assertSame( $parent, PostsSource::refine( $parent, self::answer( 't99', 0.99 ), null, $settings ), 'Not an offered term.' );

		$none = self::answer( 'none', 0.9 );
		$this->assertSame( $none, PostsSource::refine( $none, self::answer( 't2', 0.99 ), 't1', $settings ), '"None of these" at the top level stays.' );
	}

	public function test_the_decision_policy_reads_the_answer_through_the_source(): void {
		Functions\when( 'get_term' )->justReturn( null );
		$result = new Result( 'typesafe/jev-1.14-20261014', array( 'category' => self::answer( 't1', 0.95 ) ), new Usage( 300, 20, null ) );

		$decision = ( new DecisionPolicy() )->decide( $result, self::settings(), 'v', 'openrouter', 0, Decision::CONTEXT_REALTIME, self::source() );

		$this->assertSame( Decision::AUTO, $decision->status );
		$this->assertSame( 't1', $decision->label );
		$this->assertSame( 'assign', $decision->action );
	}

	public function test_without_fields_the_text_is_cut_at_the_limit_as_before(): void {
		$shared = PostsSource::share( str_repeat( 'a', 300 ), array(), 200 );

		$this->assertSame( str_repeat( 'a', 200 ), $shared['text'] );
		$this->assertSame( array(), $shared['fields'] );
	}

	public function test_fields_and_text_share_the_limit(): void {
		$shared = PostsSource::share(
			str_repeat( 't', 1000 ),
			array(
				'Venue'       => str_repeat( 'v', 500 ),
				'Price'       => '12',
				'Description' => str_repeat( 'd', 500 ),
			),
			400
		);

		$this->assertSame( str_repeat( 'v', 100 ), $shared['fields']['Venue'], 'Each field gets at most limit / (fields + 1).' );
		$this->assertSame( '12', $shared['fields']['Price'] );
		$this->assertSame( str_repeat( 'd', 100 ), $shared['fields']['Description'] );
		$this->assertSame( 198, mb_strlen( $shared['text'] ), 'The text gets what the fields left.' );

		$total = mb_strlen( $shared['text'] ) + array_sum( array_map( 'mb_strlen', $shared['fields'] ) );
		$this->assertSame( 400, $total );
	}

	public function test_multibyte_values_are_counted_in_characters(): void {
		$shared = PostsSource::share( str_repeat( 'é', 50 ), array( 'Lieu' => str_repeat( '東', 50 ) ), 20 );

		$this->assertSame( str_repeat( '東', 10 ), $shared['fields']['Lieu'] );
		$this->assertSame( str_repeat( 'é', 10 ), $shared['text'] );
	}
}
