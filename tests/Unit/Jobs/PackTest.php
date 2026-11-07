<?php
/**
 * Several objects in one Jev request (no WordPress).
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Jobs;

use Brain\Monkey\Functions;
use SortCapy\Jev\ChoiceAnswer;
use SortCapy\Jev\ChoiceQuestion;
use SortCapy\Jev\NoulAnswer;
use SortCapy\Jev\NoulQuestion;
use SortCapy\Jev\QuestionSet;
use SortCapy\Jev\Result;
use SortCapy\Jev\ScoreQuestion;
use SortCapy\Jev\Usage;
use SortCapy\Jobs\Estimator;
use SortCapy\Jobs\Pack;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * @covers \SortCapy\Jobs\Pack
 * @covers \SortCapy\Jobs\Estimator::groups
 * @covers \SortCapy\Jev\ChoiceQuestion::with_instructions
 * @covers \SortCapy\Jev\NoulQuestion::with_instructions
 * @covers \SortCapy\Jev\ScoreQuestion::with_instructions
 */
final class PackTest extends TestCase {

	public function set_up(): void {
		parent::set_up();
		Functions\when( 'wp_json_encode' )->alias( static fn ( $data, int $flags = 0 ) => json_encode( $data, $flags ) );
	}

	private static function questions(): QuestionSet {
		return new QuestionSet(
			array(
				'category'    => new ChoiceQuestion(
					'Classify this comment.',
					array(
						'ham'  => 'A genuine comment.',
						'spam' => 'Advertising.',
					)
				),
				'is_question' => new NoulQuestion( 'Does it ask a question?', 'It asks one.' ),
			)
		);
	}

	public function test_shared_fields_are_sent_once_and_each_item_gets_an_id(): void {
		$state = Pack::state(
			array(
				array(
					'type'          => 'comment',
					'site_language' => 'en-US',
					'link_count'    => 0,
					'text'          => 'First',
				),
				array(
					'type'          => 'comment',
					'site_language' => 'en-US',
					'link_count'    => 2,
					'text'          => 'Second',
				),
			)
		);

		$this->assertSame(
			array(
				'type'          => 'comment',
				'site_language' => 'en-US',
				'items'         => array(
					array(
						'id'         => 'i1',
						'link_count' => 0,
						'text'       => 'First',
					),
					array(
						'id'         => 'i2',
						'link_count' => 2,
						'text'       => 'Second',
					),
				),
			),
			$state
		);
	}

	public function test_a_list_field_is_never_shared(): void {
		$state = Pack::state(
			array(
				array( 'categories' => array( 'News' ) ),
				array( 'categories' => array( 'News' ) ),
			)
		);
		$this->assertSame( array( 'categories' => array( 'News' ) ), array_diff_key( $state['items'][0], array( 'id' => true ) ) );
	}

	public function test_every_question_is_asked_about_every_item(): void {
		$packed = Pack::questions( self::questions(), 3 );

		$this->assertSame( array( 'i1_0', 'i1_1', 'i2_0', 'i2_1', 'i3_0', 'i3_1' ), array_keys( $packed->all() ) );
		$question = $packed->get( 'i2_0' );
		$this->assertInstanceOf( ChoiceQuestion::class, $question );
		$this->assertSame( 'The state lists several items under "items". Answer only about the item whose id is "i2" and ignore the others. Classify this comment.', $question->instructions );
		$this->assertEquals( self::questions()->get( 'category' )?->to_wire()['criteria'], $question->to_wire()['criteria'] );
		$noul = $packed->get( 'i3_1' );
		$this->assertInstanceOf( NoulQuestion::class, $noul );
		$this->assertSame( 'It asks one.', $noul->if_true );
	}

	public function test_a_score_question_keeps_its_levels(): void {
		$score = ( new ScoreQuestion( 'How rude?', array( 'Polite', 'Rude' ) ) )->with_instructions( 'Item i1: how rude?' );
		$this->assertInstanceOf( ScoreQuestion::class, $score );
		$this->assertSame( array( 'Polite', 'Rude' ), $score->levels );
		$this->assertSame( 'Item i1: how rude?', $score->instructions );
	}

	public function test_answers_are_split_back_with_a_share_of_the_tokens(): void {
		$answers = array();
		foreach ( array( 1, 2, 3 ) as $n ) {
			$answers[ "i{$n}_0" ] = new ChoiceAnswer( 1 === $n ? 'spam' : 'ham', 0.9, array( 'ham' => 0.1 ) );
			$answers[ "i{$n}_1" ] = new NoulAnswer( 0.2 );
		}
		$split = Pack::split( new Result( 'jev', $answers, new Usage( 1000, 7, 0.000042 ) ), self::questions(), 3 );

		$this->assertCount( 3, $split );
		$this->assertNotNull( $split[0] );
		$this->assertNotNull( $split[2] );
		$this->assertSame( array( 'category', 'is_question' ), array_keys( $split[0]->answers ) );
		$first = $split[0]->answers['category'];
		$third = $split[2]->answers['category'];
		$this->assertInstanceOf( ChoiceAnswer::class, $first );
		$this->assertInstanceOf( ChoiceAnswer::class, $third );
		$this->assertSame( array( 'spam', 'ham' ), array( $first->choice, $third->choice ) );
		$this->assertSame( array( 334, 333, 333 ), array_map( static fn ( ?Result $result ): int => $result?->usage->input_tokens ?? 0, $split ), 'The first item takes the remainder.' );
		$this->assertEqualsWithDelta( 0.000014, $split[1]?->usage->cost, 1e-12 );
	}

	public function test_an_item_with_a_missing_answer_gets_no_result(): void {
		$answers = array(
			'i1_0' => new ChoiceAnswer( 'ham', 0.9, array() ),
			'i1_1' => new NoulAnswer( 0.2 ),
			'i2_0' => new ChoiceAnswer( 'ham', 0.9, array() ),
		);
		$split   = Pack::split( new Result( 'jev', $answers, new Usage( 100, 0, null ) ), self::questions(), 2 );

		$this->assertNotNull( $split[0] );
		$this->assertNull( $split[1] );
		$this->assertNull( $split[0]->usage->cost );
	}

	public function test_groups_follow_the_count_and_the_byte_budget(): void {
		$small  = array( 'text' => 'Short.' );
		$large  = array( 'text' => str_repeat( 'x', Pack::MAX_BYTES ) );
		$groups = Estimator::groups( array( $small, $small, $small, $large, $small ), 2 );

		$this->assertSame( array( 2, 1, 1, 1 ), array_map( 'count', $groups ), 'Two at most; the large state goes alone.' );
		$this->assertSame( array( array( $small ) ), Estimator::groups( array( $small ), 5 ) );
		$this->assertSame( array(), Estimator::groups( array(), 5 ) );
	}
}
