<?php
/**
 * Thresholds: from Jev's answer to a decision.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Pipeline;

use SortCapy\Db\DecisionRepository;
use SortCapy\Jev\ChoiceAnswer;
use SortCapy\Jev\NoulAnswer;
use SortCapy\Jev\Result;
use SortCapy\Jev\Usage;
use SortCapy\Pipeline\Decision;
use SortCapy\Pipeline\DecisionPolicy;
use SortCapy\Pipeline\Reclassifier;
use SortCapy\Sources\Category;
use SortCapy\Sources\SourceSettings;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * @covers \SortCapy\Pipeline\DecisionPolicy
 * @covers \SortCapy\Pipeline\Decision
 * @covers \SortCapy\Pipeline\Reclassifier::backoff
 * @covers \SortCapy\Db\DecisionRepository::nanos
 */
final class DecisionPolicyTest extends TestCase {

	private function settings(): SourceSettings {
		return new SourceSettings(
			true,
			0.85,
			0.6,
			array(
				new Category( 'ham', 'Legitimate', 'Genuine.', 'approve' ),
				new Category( 'spam', 'Spam', 'Ads.', 'spam' ),
				new Category( 'toxic', 'Aggressive', 'Insults.', 'hold' ),
			)
		);
	}

	private function decide( string $choice, float $confidence ): Decision {
		$result = new Result( 'typesafe/jev-1.14-20261014', array( 'category' => new ChoiceAnswer( $choice, $confidence, array( $choice => $confidence ) ) ), new Usage( 300, 20, null ) );
		return ( new DecisionPolicy() )->decide( $result, $this->settings(), 'abc123', 'openrouter', 140, Decision::CONTEXT_REALTIME );
	}

	/**
	 * @return array<string, array{0: float, 1: string}>
	 */
	public static function bands(): array {
		return array(
			'certain'          => array( 1.0, Decision::AUTO ),
			'at auto'          => array( 0.85, Decision::AUTO ),
			'just below auto'  => array( 0.8499, Decision::SUGGESTED ),
			'at floor'         => array( 0.6, Decision::SUGGESTED ),
			'just below floor' => array( 0.5999, Decision::PENDING_REVIEW ),
			'unsure'           => array( 0.2, Decision::PENDING_REVIEW ),
		);
	}

	/**
	 * @dataProvider bands
	 */
	public function test_confidence_bands( float $confidence, string $status ): void {
		$decision = $this->decide( 'spam', $confidence );

		$this->assertSame( $status, $decision->status );
		$this->assertSame( 'spam', $decision->label );
		$this->assertSame( 'spam', $decision->action );
		$this->assertSame( $confidence, $decision->confidence );
		$this->assertFalse( $decision->is_deferred() );
	}

	public function test_the_decision_keeps_its_provenance(): void {
		$decision = $this->decide( 'toxic', 0.9 );

		$this->assertSame( 'hold', $decision->action );
		$this->assertSame( 'typesafe/jev-1.14-20261014', $decision->model );
		$this->assertSame( 'openrouter', $decision->provider );
		$this->assertSame( 'abc123', $decision->prompt_version );
		$this->assertSame( 140, $decision->latency_ms );
		$this->assertNotNull( $decision->result );
	}

	public function test_a_label_that_is_not_a_category_goes_to_a_human(): void {
		$decision = $this->decide( 'promo', 0.99 );

		$this->assertSame( Decision::PENDING_REVIEW, $decision->status );
		$this->assertSame( 'promo', $decision->label );
		$this->assertNull( $decision->action );
	}

	public function test_a_missing_choice_answer_goes_to_a_human(): void {
		$result   = new Result( 'm', array( 'category' => new NoulAnswer( 0.9 ) ), new Usage( 1, 1 ) );
		$decision = ( new DecisionPolicy() )->decide( $result, $this->settings(), 'v', 'openrouter', 0, Decision::CONTEXT_RECHECK );

		$this->assertSame( Decision::PENDING_REVIEW, $decision->status );
		$this->assertNull( $decision->label );
		$this->assertSame( Decision::CONTEXT_RECHECK, $decision->context );
	}

	public function test_deferred_decisions_carry_the_error(): void {
		$decision = Decision::deferred( 'timeout', 'v', 'openrouter', 'typesafe/jev-1.14', 2500 );

		$this->assertTrue( $decision->is_deferred() );
		$this->assertSame( Decision::ERROR, $decision->status );
		$this->assertSame( 'timeout', $decision->error_code );
		$this->assertNull( $decision->action );
	}

	public function test_backoff_doubles_up_to_one_hour(): void {
		$this->assertSame( array( 60, 120, 240, 480, 960, 1920, 3600, 3600 ), array_map( array( Reclassifier::class, 'backoff' ), array( 1, 2, 3, 4, 5, 6, 7, 50 ) ) );
		$this->assertSame( 60, Reclassifier::backoff( 0 ) );
	}

	public function test_cost_in_nano_dollars(): void {
		$this->assertSame( 13020, DecisionRepository::nanos( 0.00001302, 310 ) );
		$this->assertSame( 12180, DecisionRepository::nanos( null, 290 ), 'List price when the provider returns no cost: $0.042 per million input tokens.' );
	}
}
