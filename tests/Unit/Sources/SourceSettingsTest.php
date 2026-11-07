<?php
/**
 * Validation of Source settings.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Sources;

use Brain\Monkey\Functions;
use InvalidArgumentException;
use SortCapy\Sources\Category;
use SortCapy\Sources\SourceSettings;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * @covers \SortCapy\Sources\SourceSettings
 * @covers \SortCapy\Sources\Category
 */
final class SourceSettingsTest extends TestCase {

	private const OUTCOMES = array(
		'approve' => 'Approve',
		'hold'    => 'Hold',
		'spam'    => 'Spam',
	);

	public function set_up(): void {
		parent::set_up();
		Functions\stubTranslationFunctions();
		Functions\when( 'sanitize_text_field' )->alias( static fn ( $text ) => trim( strip_tags( (string) $text ) ) );
		Functions\when( 'sanitize_textarea_field' )->alias( static fn ( $text ) => trim( strip_tags( (string) $text ) ) );
	}

	private function base(): SourceSettings {
		return new SourceSettings(
			false,
			0.85,
			0.6,
			array(
				new Category( 'ham', 'Legitimate', 'Genuine.', 'approve' ),
				new Category( 'spam', 'Spam', 'Ads.', 'spam' ),
			)
		);
	}

	/**
	 * @return array{id: string, label: string, description: string, action: string}
	 */
	private static function category( string $id, string $action = 'hold' ): array {
		return array(
			'id'          => $id,
			'label'       => ucfirst( $id ),
			'description' => "About {$id}.",
			'action'      => $action,
		);
	}

	public function test_missing_keys_keep_the_base_values(): void {
		$settings = SourceSettings::from_array( array( 'enabled' => true ), $this->base(), self::OUTCOMES );

		$this->assertTrue( $settings->enabled );
		$this->assertSame( 0.85, $settings->auto_threshold );
		$this->assertCount( 2, $settings->categories );
	}

	public function test_valid_changes_are_applied_and_cleaned(): void {
		$settings = SourceSettings::from_array(
			array(
				'auto_threshold' => '0.9',
				'review_floor'   => 0.55555,
				'categories'     => array(
					self::category( 'ham', 'approve' ),
					array( 'label' => ' <b>Promo</b> ' ) + self::category( 'promo' ),
				),
			),
			$this->base(),
			self::OUTCOMES
		);

		$this->assertSame( 0.9, $settings->auto_threshold );
		$this->assertSame( 0.5556, $settings->review_floor );
		$this->assertSame( 'Promo', $settings->categories[1]->label );
		$this->assertSame( 'promo', $settings->category_for_action( 'hold' )?->id );
		$this->assertNull( $settings->category( 'spam' ) );
		$this->assertSame( self::category( 'ham', 'approve' ) + array( 'options' => array() ), $settings->to_array()['categories'][0] );
	}

	/**
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function invalid(): array {
		return array(
			'floor above auto'   => array(
				array(
					'auto_threshold' => 0.5,
					'review_floor'   => 0.6,
				),
			),
			'negative'           => array( array( 'review_floor' => -0.1 ) ),
			'not a number'       => array( array( 'auto_threshold' => 'high' ) ),
			'one category'       => array( array( 'categories' => array( self::category( 'ham' ) ) ) ),
			'too many'           => array( array( 'categories' => array_map( static fn ( int $i ) => self::category( "c{$i}" ), range( 1, 21 ) ) ) ),
			'duplicate'          => array( array( 'categories' => array( self::category( 'ham' ), self::category( 'ham' ) ) ) ),
			'uppercase id'       => array( array( 'categories' => array( self::category( 'Ham' ), self::category( 'spam' ) ) ) ),
			'empty label'        => array( array( 'categories' => array( array( 'label' => '  ' ) + self::category( 'ham' ), self::category( 'spam' ) ) ) ),
			'long description'   => array( array( 'categories' => array( array( 'description' => str_repeat( 'a', 501 ) ) + self::category( 'ham' ), self::category( 'spam' ) ) ) ),
			'unknown action'     => array( array( 'categories' => array( self::category( 'ham', 'delete' ), self::category( 'spam' ) ) ) ),
			'not a list of maps' => array( array( 'categories' => array( 'ham', 'spam' ) ) ),
		);
	}

	/**
	 * @dataProvider invalid
	 * @param array<string, mixed> $data Input.
	 */
	public function test_invalid_input_is_refused( array $data ): void {
		$this->expectException( InvalidArgumentException::class );
		SourceSettings::from_array( $data, $this->base(), self::OUTCOMES );
	}
}
