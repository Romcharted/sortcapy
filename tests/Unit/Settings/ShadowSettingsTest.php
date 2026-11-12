<?php
/**
 * The shadow model setting and its arithmetic (lot 20.2).
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Settings;

use Brain\Monkey\Functions;
use SortCapy\Jev\ProviderId;
use SortCapy\Pipeline\Shadow;
use SortCapy\Settings\ShadowSettings;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * @covers \SortCapy\Settings\ShadowSettings
 * @covers \SortCapy\Pipeline\Shadow::cost
 * @covers \SortCapy\Pipeline\Shadow::text_length
 */
final class ShadowSettingsTest extends TestCase {

	protected function set_up(): void {
		parent::set_up();
		Functions\stubTranslationFunctions();
		Functions\when( 'number_format_i18n' )->alias( static fn ( $number, $decimals = 0 ): string => number_format( (float) $number, (int) $decimals ) );
	}

	public function test_off_by_default_with_ten_percent_and_one_dollar(): void {
		$shadow = ShadowSettings::from_array( array() );

		$this->assertFalse( $shadow->enabled );
		$this->assertNull( $shadow->provider );
		$this->assertSame( 10, $shadow->sample_rate );
		$this->assertSame( 1.0, $shadow->monthly_cap );
		$this->assertSame( 1_000_000_000, $shadow->cap_nanos() );
	}

	public function test_a_stored_value_is_never_trusted(): void {
		$shadow = ShadowSettings::from_array(
			array(
				'enabled'     => true,
				'provider'    => 'wp_ai_client',
				'model'       => 'x',
				'sample_rate' => 400,
				'monthly_cap' => -3,
			)
		);

		$this->assertFalse( $shadow->enabled, 'The connector is never a shadow model.' );
		$this->assertNull( $shadow->provider );
		$this->assertSame( 10, $shadow->sample_rate );
		$this->assertSame( 1.0, $shadow->monthly_cap );
	}

	public function test_an_update_checks_every_field(): void {
		$shadow = ( new ShadowSettings() )->with_input(
			array(
				'enabled'     => true,
				'provider'    => 'google',
				'model'       => 'gemini-decision-1',
				'sample_rate' => '25',
				'monthly_cap' => 2.499,
			)
		);
		$this->assertTrue( $shadow->enabled );
		$this->assertSame( ProviderId::Google, $shadow->provider );
		$this->assertSame( 25, $shadow->sample_rate );
		$this->assertSame( 2.5, $shadow->monthly_cap );

		foreach ( array(
			array( 'sample_rate' => 0 ),
			array( 'sample_rate' => 101 ),
			array( 'sample_rate' => 12.5 ),
			array( 'monthly_cap' => 0 ),
			array( 'monthly_cap' => 101 ),
			array( 'monthly_cap' => 'a lot' ),
			array( 'provider' => 'wp_ai_client' ),
			array( 'provider' => 'elsewhere' ),
		) as $input ) {
			try {
				$shadow->with_input( $input );
				$this->fail( 'Accepted ' . (string) json_encode( $input ) );
			} catch ( \InvalidArgumentException $error ) {
				$this->assertNotSame( '', $error->getMessage() );
			}
		}
	}

	public function test_turning_it_on_needs_a_provider_and_a_model(): void {
		$this->expectException( \InvalidArgumentException::class );
		( new ShadowSettings() )->with_input( array( 'enabled' => true ) );
	}

	public function test_the_switch_keeps_the_share_and_the_cap(): void {
		$shadow = new ShadowSettings( true, ProviderId::Google, 'gemini-decision-1', 30, 4.0 );

		$next = $shadow->with_model( ProviderId::OpenRouter, 'typesafe/jev-1.14', true );

		$this->assertSame(
			array(
				'enabled'     => true,
				'provider'    => 'openrouter',
				'model'       => 'typesafe/jev-1.14',
				'sample_rate' => 30,
				'monthly_cap' => 4.0,
			),
			$next->to_array()
		);
	}

	public function test_a_call_costs_the_provider_figure_or_its_tokens_at_the_model_prices(): void {
		$this->assertSame( 13_020, Shadow::cost( 0.00001302, 310, 24, 0.1, 0.0 ) );
		// Google returns no cost: 2,000 input tokens at $0.10 per million.
		$this->assertSame( 200_000, Shadow::cost( null, 2000, 0, 0.1, 0.0 ) );
		$this->assertSame( 260_000, Shadow::cost( null, 2000, 100, 0.1, 0.6 ), 'Output tokens at the output price.' );
	}

	public function test_the_text_of_a_state_is_every_string_in_it(): void {
		$this->assertSame(
			10,
			Shadow::text_length(
				array(
					'text'       => 'héllo',
					'is_reply'   => true,
					'categories' => array( 'a', 'bcde' ),
					'link_count' => 3,
					'title'      => '',
				)
			)
		);
	}
}
