<?php
/**
 * Circuit breaker.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Jev;

use Brain\Monkey\Functions;
use SortCapy\Jev\CircuitBreaker;
use SortCapy\Jev\ErrorKind;
use SortCapy\Tests\Unit\Fixtures\FakeClock;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

require_once dirname( __DIR__ ) . '/Fixtures/FakeClock.php';

/**
 * @covers \SortCapy\Jev\CircuitBreaker
 */
final class CircuitBreakerTest extends TestCase {

	/**
	 * Options, in memory.
	 *
	 * @var array<string, mixed>
	 */
	private array $options = array();

	private FakeClock $clock;

	protected function set_up(): void {
		parent::set_up();
		$this->options = array();
		$this->clock   = new FakeClock();
		Functions\when( 'get_option' )->alias( fn ( string $name, $fallback = false ) => $this->options[ $name ] ?? $fallback );
		Functions\when( 'wp_date' )->alias( static fn ( string $format, int $time ): string => gmdate( $format, $time ) );
		Functions\when( 'update_option' )->alias(
			function ( string $name, $value ): bool {
				$this->options[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function ( string $name ): bool {
				unset( $this->options[ $name ] );
				return true;
			}
		);
	}

	public function test_a_refused_key_is_remembered_with_its_provider(): void {
		$breaker = new CircuitBreaker( $this->clock );

		$breaker->trip( CircuitBreaker::KEY_REFUSED_COOL_DOWN, ErrorKind::Authentication, 'OpenRouter' );

		$this->assertTrue( $breaker->is_open() );
		$this->assertTrue( $breaker->is_key_refused() );
		$this->assertSame( 300.0, $breaker->remaining() );
		$this->assertSame( ErrorKind::Authentication, $breaker->reason() );
		$this->assertSame(
			array(
				'open'        => true,
				'until'       => 1_800_000_300,
				'until_label' => '08:05',
				'reason'      => 'authentication',
				'provider'    => 'OpenRouter',
				'key_refused' => true,
			),
			$breaker->describe()
		);

		$this->clock->time += 301;
		$this->assertFalse( $breaker->is_open() );
		$this->assertFalse( $breaker->is_key_refused(), 'A closed breaker has no reason.' );
		$this->assertNull( $breaker->describe()['until'] );
	}

	public function test_saving_the_settings_closes_only_a_breaker_opened_by_a_refused_key(): void {
		$breaker = new CircuitBreaker( $this->clock );

		$breaker->trip( 60.0, ErrorKind::RateLimited, 'Vercel AI Gateway' );
		$breaker->reset_key_refusal();
		$this->assertTrue( $breaker->is_open(), 'An overloaded provider stays paused.' );

		$breaker->trip( 300.0, ErrorKind::PaymentRequired, 'OpenRouter' );
		$breaker->reset_key_refusal();
		$this->assertFalse( $breaker->is_open() );
	}

	public function test_the_format_before_lot_20_1_is_still_read(): void {
		$this->options[ CircuitBreaker::OPTION ] = 1_800_000_045;
		$breaker                                 = new CircuitBreaker( $this->clock );

		$this->assertTrue( $breaker->is_open() );
		$this->assertSame( 45.0, $breaker->remaining() );
		$this->assertNull( $breaker->reason() );
		$this->assertFalse( $breaker->is_key_refused() );
	}

	public function test_a_breaker_on_another_option_is_independent(): void {
		$active = new CircuitBreaker( $this->clock );
		$shadow = new CircuitBreaker( $this->clock, 'sortcapy_shadow_down_until' );

		$shadow->trip( CircuitBreaker::KEY_REFUSED_COOL_DOWN, ErrorKind::Authentication, 'Google AI Studio' );
		$this->assertTrue( $shadow->is_open() );
		$this->assertFalse( $active->is_open(), 'The shadow model never pauses the active one.' );
		$this->assertArrayNotHasKey( CircuitBreaker::OPTION, $this->options );

		$active->trip( 60.0, ErrorKind::RateLimited, 'OpenRouter' );
		$shadow->reset();
		$this->assertTrue( $active->is_open(), 'Closing the shadow breaker leaves the active one alone.' );
		$this->assertFalse( $shadow->is_open() );
	}

	public function test_a_garbled_option_means_closed(): void {
		$this->options[ CircuitBreaker::OPTION ] = array( 'reason' => 'authentication' );

		$this->assertFalse( ( new CircuitBreaker( $this->clock ) )->is_open() );
	}
}
