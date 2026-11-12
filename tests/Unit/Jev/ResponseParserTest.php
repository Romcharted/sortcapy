<?php
/**
 * Response parsing.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Jev;

use Brain\Monkey\Functions;
use SortCapy\Jev\ChoiceAnswer;
use SortCapy\Jev\ChoiceQuestion;
use SortCapy\Jev\ErrorKind;
use SortCapy\Jev\JevException;
use SortCapy\Jev\NoulAnswer;
use SortCapy\Jev\NoulQuestion;
use SortCapy\Jev\QuestionSet;
use SortCapy\Jev\ResponseParser;
use SortCapy\Jev\ScoreAnswer;
use SortCapy\Jev\ScoreQuestion;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * @covers \SortCapy\Jev\ResponseParser
 * @covers \SortCapy\Jev\ChoiceAnswer
 * @covers \SortCapy\Jev\ScoreAnswer
 * @covers \SortCapy\Jev\NoulAnswer
 * @covers \SortCapy\Jev\Result
 * @covers \SortCapy\Jev\Usage
 */
final class ResponseParserTest extends TestCase {

	private QuestionSet $questions;

	protected function set_up(): void {
		parent::set_up();
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );

		$this->questions = new QuestionSet(
			array(
				'category' => new ChoiceQuestion(
					'Which?',
					array(
						'spam'   => 'Ads',
						'praise' => 'Thanks',
					)
				),
				'toxicity' => new ScoreQuestion( 'How hostile?', array( 'Polite', 'Irritated', 'Abusive' ) ),
				'is_spam'  => new NoulQuestion( 'Spam?' ),
			)
		);
	}

	/**
	 * The response example of the TypeSafe docs (report 07, section 2).
	 */
	private function body( array $override = array() ): string {
		return (string) json_encode(
			array_replace_recursive(
				array(
					'model'   => 'jev-1.14.0',
					'answers' => array(
						'category' => array(
							'type'          => 'choice',
							'choice'        => 'spam',
							'confidence'    => 0.62,
							'probabilities' => array(
								'spam'   => 0.81,
								'praise' => 0.19,
							),
						),
						'toxicity' => array(
							'type'          => 'score',
							'score'         => 1.1,
							'confidence'    => 0.7,
							'legend'        => array(
								'0' => 'Polite',
								'1' => 'Irritated',
								'2' => 'Abusive',
							),
							'probabilities' => array(
								'0' => 0.1,
								'1' => 0.7,
								'2' => 0.2,
							),
						),
						'is_spam'  => array(
							'type' => 'noul',
							'noul' => 0.91,
						),
					),
					'usage'   => array(
						'input_tokens'  => 410,
						'output_tokens' => 40,
					),
				),
				$override
			)
		);
	}

	private function parse( string $body ) {
		return ( new ResponseParser() )->parse( $body, $this->questions, 'jev-1.14.0', 'TypeSafe' );
	}

	public function test_parses_every_primitive(): void {
		$result = $this->parse( $this->body() );

		$this->assertSame( 'jev-1.14.0', $result->model );
		$this->assertSame( 410, $result->usage->input_tokens );
		$this->assertNull( $result->usage->cost );

		$choice = $result->answer( 'category' );
		$this->assertInstanceOf( ChoiceAnswer::class, $choice );
		$this->assertSame( 'spam', $choice->choice );
		$this->assertSame( 0.62, $choice->confidence() );
		$this->assertSame(
			array(
				'spam'   => 0.81,
				'praise' => 0.19,
			),
			$choice->probabilities
		);

		$noul = $result->answer( 'is_spam' );
		$this->assertInstanceOf( NoulAnswer::class, $noul );
		$this->assertSame( 0.91, $noul->probability );
		$this->assertEqualsWithDelta( 0.82, $noul->confidence(), 1e-9 );
	}

	public function test_score_probability_keys_are_recast_to_integers(): void {
		$score = $this->parse( $this->body() )->answer( 'toxicity' );

		$this->assertInstanceOf( ScoreAnswer::class, $score );
		$this->assertSame( 1.1, $score->score );
		$this->assertSame( array( 0, 1, 2 ), array_keys( $score->probabilities ) );
		$this->assertSame(
			array(
				0 => 'Polite',
				1 => 'Irritated',
				2 => 'Abusive',
			),
			$score->legend
		);
		$this->assertSame( 1, $score->top_level() );
	}

	public function test_score_keys_that_are_not_levels_are_rejected(): void {
		// json_decode() turns "0" into 0; anything that is not a level is rejected.
		$data = json_decode( $this->body(), true );
		$data['answers']['toxicity']['probabilities'] = array(
			'x' => 0.1,
			'1' => 0.9,
		);
		$body = (string) json_encode( $data );

		$this->expectException( JevException::class );
		$this->parse( $body );
	}

	public function test_openrouter_cost_is_read(): void {
		$result = $this->parse( $this->body( array( 'usage' => array( 'cost' => 0.0000172 ) ) ) );

		$this->assertSame( 0.0000172, $result->usage->cost );
	}

	public function test_vercel_cost_is_read(): void {
		$result = $this->parse( $this->body( array( 'provider_metadata' => array( 'gateway' => array( 'cost' => '0.00001155' ) ) ) ) );

		$this->assertSame( 0.00001155, $result->usage->cost );
	}

	public function test_cloudflare_answers_are_read_bare_or_in_the_rest_envelope(): void {
		$bare = $this->parse( $this->body( array( 'model' => 'clef' ) ) );
		$this->assertSame( 'clef', $bare->model );
		$this->assertNull( $bare->usage->cost, 'Cloudflare returns no cost.' );

		$wrapped = $this->parse(
			(string) json_encode(
				array(
					'result'   => json_decode( $this->body( array( 'model' => 'clef' ) ), true ),
					'success'  => true,
					'errors'   => array(),
					'messages' => array(),
				)
			)
		);
		$this->assertSame( 'clef', $wrapped->model );
		$this->assertSame( 410, $wrapped->usage->input_tokens );
		$this->assertSame( 'spam', $wrapped->answers['category']->choice );
	}

	public function test_google_answers_without_model_with_total_input_tokens(): void {
		$data = json_decode( $this->body(), true );
		unset( $data['model'] );
		$data['usage']                            = array(
			'total_input_tokens'       => 324,
			'input_tokens_by_modality' => array(
				array(
					'modality' => 'text',
					'tokens'   => 324,
				),
			),
			'total_output_tokens'      => 0,
			'total_tokens'             => 324,
		);
		$data['answers']['is_spam']['confidence'] = 0.94;

		$result = ( new ResponseParser() )->parse( (string) json_encode( $data ), $this->questions, 'gemini-decision-1', 'Google AI Studio' );

		$this->assertSame( 'gemini-decision-1', $result->model, 'Google names no model: the requested one is recorded.' );
		$this->assertSame( 324, $result->usage->input_tokens );
		$this->assertSame( 0, $result->usage->output_tokens );
		$this->assertNull( $result->usage->cost, 'Google returns no cost: SortCapy prices the tokens.' );
	}

	public function test_a_refusal_answer_is_blocked_content(): void {
		$data                       = json_decode( $this->body(), true );
		$data['answers']['is_spam'] = array( 'type' => 'refusal' );

		try {
			$this->parse( (string) json_encode( $data ) );
			$this->fail( 'A refusal was read as an answer.' );
		} catch ( JevException $error ) {
			$this->assertSame( \SortCapy\Jev\ErrorKind::Blocked, $error->kind );
		}
	}

	public function test_served_model_falls_back_to_the_requested_one(): void {
		$data = json_decode( $this->body(), true );
		unset( $data['model'] );

		$this->assertSame( 'jev-1.14.0', $this->parse( (string) json_encode( $data ) )->model );
	}

	/**
	 * @dataProvider invalid_bodies
	 */
	public function test_invalid_bodies_are_rejected( string $body ): void {
		try {
			$this->parse( $body );
			$this->fail( 'Expected an invalid response error.' );
		} catch ( JevException $error ) {
			$this->assertSame( ErrorKind::InvalidResponse, $error->kind );
		}
	}

	public static function invalid_bodies(): array {
		$valid = array(
			'model'   => 'jev-1.14.0',
			'answers' => array(
				'category' => array(
					'type'          => 'choice',
					'choice'        => 'spam',
					'confidence'    => 0.5,
					'probabilities' => array( 'spam' => 0.5 ),
				),
				'toxicity' => array(
					'type'          => 'score',
					'score'         => 1,
					'confidence'    => 0.5,
					'legend'        => array(),
					'probabilities' => array( '0' => 1 ),
				),
				'is_spam'  => array(
					'type' => 'noul',
					'noul' => 0.5,
				),
			),
		);

		$missing = $valid;
		unset( $missing['answers']['is_spam'] );
		$wrong_type                                 = $valid;
		$wrong_type['answers']['is_spam']['type']   = 'choice';
		$out_of_range                               = $valid;
		$out_of_range['answers']['is_spam']['noul'] = 1.5;
		$no_choice                                  = $valid;
		unset( $no_choice['answers']['category']['choice'] );

		return array(
			'not json'          => array( '<html>Bad gateway</html>' ),
			'no answers'        => array( '{"model":"jev-1.14.0"}' ),
			'missing answer'    => array( (string) json_encode( $missing ) ),
			'wrong answer type' => array( (string) json_encode( $wrong_type ) ),
			'probability > 1'   => array( (string) json_encode( $out_of_range ) ),
			'choice missing'    => array( (string) json_encode( $no_choice ) ),
		);
	}
}
