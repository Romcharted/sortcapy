<?php
/**
 * Owner-defined labels (Source API 1.8).
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Sources;

use Brain\Monkey\Functions;
use InvalidArgumentException;
use SortCapy\Jev\ChoiceAnswer;
use SortCapy\Jev\NoulAnswer;
use SortCapy\Jev\NoulQuestion;
use SortCapy\Jev\Result;
use SortCapy\Jev\Usage;
use SortCapy\Sources\Category;
use SortCapy\Sources\Field;
use SortCapy\Sources\Flag;
use SortCapy\Sources\SourceSettings;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * @covers \SortCapy\Sources\Flag
 * @covers \SortCapy\Sources\SourceSettings
 * @covers \SortCapy\Sources\Source::questions
 * @covers \SortCapy\Sources\Source::flags
 */
final class SourceLabelsTest extends TestCase {

	private const ACTIONS = array(
		'note'    => 'Note',
		'email'   => 'E-mail',
		'webhook' => 'Webhook',
		'hold'    => 'Hold',
	);

	public function set_up(): void {
		parent::set_up();
		Functions\stubTranslationFunctions();
		Functions\when( 'sanitize_text_field' )->alias( static fn ( $text ) => trim( strip_tags( (string) $text ) ) );
		Functions\when( 'sanitize_textarea_field' )->alias( static fn ( $text ) => trim( strip_tags( (string) $text ) ) );
		Functions\when( 'is_email' )->alias( static fn ( $email ) => false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : false );
		Functions\when( 'sanitize_email' )->alias( static fn ( $email ) => trim( (string) $email ) );
	}

	private static function base(): SourceSettings {
		return new SourceSettings(
			false,
			0.85,
			0.6,
			array(
				new Category( 'normal', 'Normal', 'Normal.', 'accept' ),
				new Category( 'suspicious', 'Suspicious', 'Risky.', 'review' ),
			)
		);
	}

	/**
	 * @param array<mixed> $flags Flags input.
	 */
	private static function with_flags( array $flags, array $actions = self::ACTIONS ): SourceSettings {
		return SourceSettings::from_array(
			array( 'flags' => $flags ),
			self::base(),
			array(
				'accept' => 'Accept',
				'review' => 'Review',
			),
			array(),
			array(),
			$actions,
			array( new Field( 'notify_to', Field::EMAIL, 'Send to', '', '' ) )
		);
	}

	private static function gift( array $changes = array() ): array {
		return $changes + array(
			'id'          => 'gift',
			'label'       => 'Gift',
			'description' => 'The customer says the order is a gift.',
			'threshold'   => 0.9,
			'actions'     => array( 'note', 'email' ),
			'options'     => array( 'notify_to' => 'shop@example.com' ),
		);
	}

	public function test_labels_are_validated_and_stored(): void {
		$settings = self::with_flags(
			array(
				self::gift(),
				self::gift(
					array(
						'id'        => 'urgent',
						'label'     => 'Urgent',
						'threshold' => '0.876',
						'actions'   => array( 'hold', 'hold' ),
						'options'   => array( 'unknown' => 'x' ),
					)
				),
			)
		);

		$this->assertCount( 2, $settings->flags );
		$this->assertSame( 'shop@example.com', $settings->flag( 'gift' )?->option( 'notify_to' ) );
		$this->assertSame( 0.88, $settings->flag( 'urgent' )?->threshold );
		$this->assertSame( array( 'hold' ), $settings->flag( 'urgent' )?->actions, 'Each action once.' );
		$this->assertSame( array(), $settings->flag( 'urgent' )?->options, 'Only declared fields are kept.' );
		$this->assertSame( 'flag_gift', $settings->flag( 'gift' )?->question_id() );
		$this->assertSame( $settings->to_array()['flags'][0], self::gift() );
	}

	public function test_labels_are_kept_when_not_given_and_none_without_actions(): void {
		$settings = self::with_flags( array( self::gift() ) );
		$kept     = SourceSettings::from_array( array( 'enabled' => true ), $settings, array( 'accept' => 'Accept' ), array(), array(), self::ACTIONS );
		$this->assertCount( 1, $kept->flags );

		$none = SourceSettings::from_array( array(), $settings, array( 'accept' => 'Accept' ) );
		$this->assertSame( array(), $none->flags, 'A Source without label actions has no labels.' );
	}

	/**
	 * @return array<string, array{array<mixed>, array<string, string>}>
	 */
	public static function invalid(): array {
		$eleven = array();
		for ( $i = 0; $i < 11; $i++ ) {
			$eleven[] = self::gift( array( 'id' => 'label_' . $i ) );
		}
		return array(
			'too many'           => array( $eleven, self::ACTIONS ),
			'bad identifier'     => array( array( self::gift( array( 'id' => 'Gift!' ) ) ), self::ACTIONS ),
			'twice'              => array( array( self::gift(), self::gift() ), self::ACTIONS ),
			'no name'            => array( array( self::gift( array( 'label' => ' ' ) ) ), self::ACTIONS ),
			'no sentence'        => array( array( self::gift( array( 'description' => '' ) ) ), self::ACTIONS ),
			'sentence too long'  => array( array( self::gift( array( 'description' => str_repeat( 'a', Flag::DESCRIPTION_MAX + 1 ) ) ) ), self::ACTIONS ),
			'threshold too low'  => array( array( self::gift( array( 'threshold' => 0.3 ) ) ), self::ACTIONS ),
			'threshold too high' => array( array( self::gift( array( 'threshold' => 1 ) ) ), self::ACTIONS ),
			'unknown action'     => array( array( self::gift( array( 'actions' => array( 'cancel' ) ) ) ), self::ACTIONS ),
			'bad address'        => array( array( self::gift( array( 'options' => array( 'notify_to' => 'nobody' ) ) ) ), self::ACTIONS ),
			'no labels here'     => array( array( self::gift() ), array() ),
		);
	}

	/**
	 * @dataProvider invalid
	 *
	 * @param array<mixed>          $flags   Flags.
	 * @param array<string, string> $actions Label actions of the Source.
	 */
	public function test_invalid_labels_are_refused( array $flags, array $actions ): void {
		$this->expectException( InvalidArgumentException::class );
		self::with_flags( $flags, $actions );
	}

	public function test_each_label_is_one_yes_no_question_in_the_same_request(): void {
		$source   = WooCommerceSourcesTest::orders_source();
		$settings = self::with_flags( array( self::gift(), self::gift( array( 'id' => 'urgent' ) ) ) );

		$questions = $source->questions( $settings )->all();

		$this->assertSame( array( 'category', 'flag_gift', 'flag_urgent' ), array_keys( $questions ) );
		$this->assertInstanceOf( NoulQuestion::class, $questions['flag_gift'] );
		$this->assertSame( 'The customer says the order is a gift.', $questions['flag_gift']->instructions );
		$this->assertSame( array( 'category' ), array_keys( PostsTermChoiceTest::source()->questions( self::base() )->all() ), 'Sources without labels ask nothing more.' );
	}

	public function test_a_label_is_set_from_its_own_threshold(): void {
		$source   = WooCommerceSourcesTest::orders_source();
		$settings = self::with_flags(
			array(
				self::gift(),
				self::gift(
					array(
						'id'        => 'urgent',
						'threshold' => 0.6,
					)
				),
				self::gift( array( 'id' => 'business' ) ),
			)
		);
		$result   = new Result(
			'typesafe/jev-1.14',
			array(
				'category'      => new ChoiceAnswer( 'normal', 0.9, array() ),
				'flag_gift'     => new NoulAnswer( 0.89 ),
				'flag_urgent'   => new NoulAnswer( 0.6 ),
				'flag_business' => new ChoiceAnswer( 'x', 0.99, array() ),
			),
			new Usage( 300, 20 )
		);

		$this->assertSame( array( 'urgent' => 0.6 ), $source->flags( $result, $settings ), 'Below 0.9 for gift; a wrong answer type sets nothing.' );
	}
}
