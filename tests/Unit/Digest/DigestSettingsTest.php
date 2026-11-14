<?php
/**
 * The weekly summary setting.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Digest;

use SortCapy\Digest\DigestSettings;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * @covers \SortCapy\Digest\DigestSettings
 */
final class DigestSettingsTest extends TestCase {

	protected function set_up(): void {
		parent::set_up();
		$this->stubTranslationFunctions();
	}

	public function test_off_by_default_and_never_trusts_the_stored_value(): void {
		$default = DigestSettings::from_array( array() );
		$this->assertFalse( $default->enabled );
		$this->assertSame( 1, $default->day );
		$this->assertSame( array(), $default->recipients );

		$odd = DigestSettings::from_array(
			array(
				'enabled'    => 'yes',
				'day'        => 9,
				'recipients' => array( 3, '4', 0, -2, 'x', 3 ),
			)
		);
		$this->assertFalse( $odd->enabled );
		$this->assertSame( 1, $odd->day );
		$this->assertSame( array( 3, 4 ), $odd->recipients );
	}

	public function test_a_valid_update(): void {
		$settings = ( new DigestSettings() )->with_input(
			array(
				'enabled'    => true,
				'day'        => '5',
				'recipients' => array( 1, 2 ),
			)
		);
		$this->assertSame(
			array(
				'enabled'    => true,
				'day'        => 5,
				'recipients' => array( 1, 2 ),
			),
			$settings->to_array()
		);
	}

	/**
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function invalid(): array {
		return array(
			'day zero'          => array( array( 'day' => 0 ) ),
			'day eight'         => array( array( 'day' => 8 ) ),
			'day as text'       => array( array( 'day' => 'monday' ) ),
			'recipients string' => array( array( 'recipients' => '1,2' ) ),
			'too many'          => array( array( 'recipients' => range( 1, 11 ) ) ),
			'on, nobody'        => array(
				array(
					'enabled'    => true,
					'recipients' => array(),
				),
			),
		);
	}

	/**
	 * @dataProvider invalid
	 *
	 * @param array<string, mixed> $input Update.
	 */
	public function test_invalid_updates_are_refused( array $input ): void {
		$this->expectException( \InvalidArgumentException::class );
		( new DigestSettings() )->with_input( $input );
	}

	public function test_the_last_one_to_leave_turns_it_off(): void {
		$settings = new DigestSettings( true, 3, array( 4, 7 ) );

		$this->assertSame( array( 7 ), $settings->without( 4 )->recipients );
		$this->assertTrue( $settings->without( 4 )->enabled );
		$this->assertFalse( $settings->without( 4 )->without( 7 )->enabled );
		$this->assertSame( 3, $settings->without( 4 )->without( 7 )->day );
	}
}
