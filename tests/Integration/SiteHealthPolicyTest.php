<?php
/**
 * Site Health checks and the suggested privacy policy text.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Admin\SiteHealth;
use SortCapy\Jev\CircuitBreaker;
use SortCapy\Jev\ProviderId;
use SortCapy\Plugin;
use SortCapy\Privacy\PolicyText;
use SortCapy\Settings\ApiKeyStore;
use SortCapy\Settings\Settings;
use Yoast\WPTestUtils\WPIntegration\TestCase;

/**
 * @covers \SortCapy\Admin\SiteHealth
 * @covers \SortCapy\Privacy\PolicyText
 */
final class SiteHealthPolicyTest extends TestCase {

	private const KEY = 'sk-or-v1-site-health-test-key-3333333333';

	public function set_up(): void {
		parent::set_up();
		Plugin::instance()->container()->reset_all_resolved();
		delete_option( Settings::OPTION );
		delete_option( ApiKeyStore::OPTION );
		delete_option( CircuitBreaker::OPTION );
	}

	public function tear_down(): void {
		Plugin::instance()->container()->reset_all_resolved();
		parent::tear_down();
	}

	public function test_the_three_tests_are_registered(): void {
		$tests = apply_filters( 'site_status_tests', array( 'direct' => array() ) );
		foreach ( array( 'sortcapy_key', 'sortcapy_queue', 'sortcapy_provider' ) as $test ) {
			$this->assertArrayHasKey( $test, $tests['direct'] );
		}
	}

	public function test_the_key_test_follows_the_key_and_the_demo(): void {
		$this->assertSame( 'recommended', $this->health()->key_test()['status'] );

		$this->settings()->update_data( null, true );
		$demo = $this->health()->key_test();
		$this->assertSame( 'recommended', $demo['status'] );
		$this->assertStringContainsString( 'demo', $demo['label'] );

		Plugin::instance()->container()->get( ApiKeyStore::class )->save( ProviderId::OpenRouter, self::KEY );
		$this->assertSame( 'good', $this->health()->key_test()['status'] );
	}

	public function test_the_provider_test_reports_an_open_breaker(): void {
		$this->assertSame( 'good', $this->health()->provider_test()['status'] );
		update_option( CircuitBreaker::OPTION, time() + 60, false );
		$this->assertSame( 'recommended', $this->health()->provider_test()['status'] );
	}

	public function test_the_provider_test_says_when_the_key_was_refused(): void {
		Plugin::instance()->container()->get( CircuitBreaker::class )->trip( 300.0, \SortCapy\Jev\ErrorKind::PaymentRequired, 'OpenRouter' );

		$result = $this->health()->provider_test();

		$this->assertSame( 'critical', $result['status'] );
		$this->assertStringContainsString( 'OpenRouter refused the SortCapy API key', $result['label'] );
		$this->assertStringContainsString( 'sortcapy-settings', $result['actions'] );
	}

	public function test_the_info_section_never_shows_the_key(): void {
		Plugin::instance()->container()->get( ApiKeyStore::class )->save( ProviderId::OpenRouter, self::KEY );
		$info = apply_filters( 'debug_information', array() );
		$this->assertArrayHasKey( 'sortcapy', $info );
		$this->assertSame( 'database', $info['sortcapy']['fields']['key_source']['value'] );
		$this->assertTrue( $info['sortcapy']['fields']['key_source']['private'] );
		$this->assertStringNotContainsString( self::KEY, (string) wp_json_encode( $info ) );
		$this->assertStringNotContainsString( 'sc1:', (string) wp_json_encode( $info ) );
	}

	public function test_the_policy_text_names_the_provider_and_the_periods(): void {
		$this->settings()->update_data( array( 'decision_days' => 30 ) );
		$text = Plugin::instance()->container()->get( PolicyText::class )->content();
		$this->assertStringContainsString( 'OpenRouter', $text );
		$this->assertStringContainsString( '30 days', $text );
		$this->assertStringContainsString( 'without a time limit', $text );
		$this->assertStringContainsString( 'https://openrouter.ai/', $text );
	}

	private function health(): SiteHealth {
		return Plugin::instance()->container()->get( SiteHealth::class );
	}

	private function settings(): Settings {
		return Plugin::instance()->container()->get( Settings::class );
	}
}
