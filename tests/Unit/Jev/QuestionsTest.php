<?php
/**
 * Question building and serialisation.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Jev;

use InvalidArgumentException;
use SortCapy\Jev\ChoiceQuestion;
use SortCapy\Jev\NoulQuestion;
use SortCapy\Jev\QuestionSet;
use SortCapy\Jev\ScoreQuestion;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * @covers \SortCapy\Jev\Question
 * @covers \SortCapy\Jev\ChoiceQuestion
 * @covers \SortCapy\Jev\ScoreQuestion
 * @covers \SortCapy\Jev\NoulQuestion
 * @covers \SortCapy\Jev\QuestionSet
 */
final class QuestionsTest extends TestCase {

	private function encode( QuestionSet $set ): string {
		return (string) json_encode( $set->to_wire() );
	}

	public function test_questions_are_always_a_json_object(): void {
		$set = new QuestionSet( array( 'is_spam' => new NoulQuestion( 'Is this spam?' ) ) );

		$this->assertSame( '{"is_spam":{"type":"noul","instructions":"Is this spam?"}}', $this->encode( $set ) );
	}

	public function test_numeric_question_ids_stay_an_object(): void {
		$set = new QuestionSet();
		$set->add( '0', new NoulQuestion( 'First?' ) )->add( '1', new NoulQuestion( 'Second?' ) );

		$json = $this->encode( $set );

		$this->assertStringStartsWith( '{"0":', $json );
		$this->assertIsObject( json_decode( $json ) );
	}

	public function test_choice_criteria_stay_an_object_with_numeric_labels(): void {
		$question = new ChoiceQuestion(
			'Rating?',
			array(
				'1' => 'One star',
				'2' => 'Two stars',
			)
		);

		$this->assertSame(
			'{"type":"choice","instructions":"Rating?","criteria":{"1":"One star","2":"Two stars"}}',
			json_encode( $question->to_wire() )
		);
	}

	public function test_score_levels_are_a_list(): void {
		$question = new ScoreQuestion(
			'How hostile?',
			array(
				2 => 'Polite',
				5 => 'Rude',
			)
		);

		$this->assertSame(
			'{"type":"score","instructions":"How hostile?","criteria":["Polite","Rude"]}',
			json_encode( $question->to_wire() )
		);
	}

	public function test_noul_criteria_are_optional(): void {
		$with = new NoulQuestion( 'Spam?', 'Promotional', 'Genuine' );

		$this->assertSame(
			'{"type":"noul","instructions":"Spam?","criteria":{"true":"Promotional","false":"Genuine"}}',
			json_encode( $with->to_wire() )
		);
		$this->assertArrayNotHasKey( 'criteria', ( new NoulQuestion( 'Spam?' ) )->to_wire() );
	}

	public function test_choice_needs_between_1_and_255_options(): void {
		$this->expectException( InvalidArgumentException::class );
		new ChoiceQuestion( 'Which?', array() );
	}

	public function test_choice_rejects_256_options(): void {
		$this->expectException( InvalidArgumentException::class );
		new ChoiceQuestion( 'Which?', array_fill_keys( array_map( 'strval', range( 1, 256 ) ), 'x' ) );
	}

	public function test_score_needs_between_1_and_10_levels(): void {
		$this->expectException( InvalidArgumentException::class );
		new ScoreQuestion( 'How much?', array_fill( 0, 11, 'level' ) );
	}

	public function test_instructions_are_required(): void {
		$this->expectException( InvalidArgumentException::class );
		new NoulQuestion( '  ' );
	}

	public function test_question_ids_are_restricted(): void {
		$this->expectException( InvalidArgumentException::class );
		( new QuestionSet() )->add( 'not valid!', new NoulQuestion( 'x?' ) );
	}

	public function test_duplicate_ids_are_refused(): void {
		$set = new QuestionSet( array( 'a' => new NoulQuestion( 'x?' ) ) );

		$this->expectException( InvalidArgumentException::class );
		$set->add( 'a', new NoulQuestion( 'y?' ) );
	}

	public function test_an_empty_set_cannot_be_sent(): void {
		$this->expectException( InvalidArgumentException::class );
		( new QuestionSet() )->to_wire();
	}
}
