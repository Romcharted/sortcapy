<?php
/**
 * Retry policy.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Jev;

use Brain\Monkey\Functions;
use SortCapy\Jev\ErrorKind;
use SortCapy\Jev\JevException;
use SortCapy\Jev\RetryPolicy;
use SortCapy\Tests\Unit\Fixtures\FakeClock;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

require_once dirname( __DIR__ ) . '/Fixtures/FakeClock.php';

/**
 * @covers \SortCapy\Jev\RetryPolicy
 * @covers \SortCapy\Jev\ErrorKind
 */
final class RetryPolicyTest extends TestCase {

	protected function set_up(): void {
		parent::set_up();
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
	}

	private function error( int $status, ?float $retry_after = null ): JevException {
		return new JevException( ErrorKind::from_status( $status ), 'OpenRouter', $status, '', $retry_after );
	}

	/**
	 * @dataProvider statuses
	 */
	public function test_status_mapping( int $status, ErrorKind $kind, bool $retryable ): void {
		$policy = new RetryPolicy( new FakeClock() );

		$this->assertSame( $kind, ErrorKind::from_status( $status ) );
		$this->assertSame( $retryable, $policy->is_retryable( $this->error( $status, 1.0 ) ) );
	}

	public static function statuses(): array {
		return array(
			'400' => array( 400, ErrorKind::BadRequest, false ),
			'401' => array( 401, ErrorKind::Authentication, false ),
			'402' => array( 402, ErrorKind::PaymentRequired, false ),
			'403' => array( 403, ErrorKind::Forbidden, false ),
			'404' => array( 404, ErrorKind::NotFound, false ),
			'408' => array( 408, ErrorKind::Timeout, true ),
			'413' => array( 413, ErrorKind::BadRequest, false ),
			'422' => array( 422, ErrorKind::Validation, false ),
			'429' => array( 429, ErrorKind::RateLimited, true ),
			'500' => array( 500, ErrorKind::Server, true ),
			'503' => array( 503, ErrorKind::Server, true ),
			'529' => array( 529, ErrorKind::Overloaded, true ),
		);
	}

	public function test_429_without_retry_after_is_not_retried_but_trips_the_breaker(): void {
		$policy = new RetryPolicy( new FakeClock() );
		$error  = $this->error( 429 );

		$this->assertFalse( $policy->is_retryable( $error ) );
		$this->assertTrue( $policy->trips_breaker( $error ) );
		$this->assertSame( 60.0, $policy->cool_down( $error ) );
	}

	public function test_errors_about_one_request_never_trip_the_breaker(): void {
		$policy = new RetryPolicy( new FakeClock() );

		foreach ( array( 400, 404, 413, 422 ) as $status ) {
			$this->assertFalse( $policy->trips_breaker( $this->error( $status ) ), (string) $status );
		}
		$this->assertFalse( $policy->trips_breaker( new JevException( ErrorKind::Blocked, 'Google AI Studio', 400 ) ) );
	}

	public function test_a_refused_key_trips_the_breaker_for_five_minutes(): void {
		$policy = new RetryPolicy( new FakeClock() );

		foreach ( array( 401, 402, 403 ) as $status ) {
			$error = $this->error( $status );
			$this->assertFalse( $policy->is_retryable( $error ), (string) $status );
			$this->assertTrue( $policy->trips_breaker( $error ), (string) $status );
			$this->assertSame( 300.0, $policy->cool_down( $error ), (string) $status );
		}
		// OpenRouter's in-flight budget: a 402 with Retry-After waits that long.
		$this->assertSame( 20.0, $policy->cool_down( $this->error( 402, 20.0 ) ) );
	}

	/**
	 * @dataProvider responses
	 */
	public function test_the_body_tells_blocked_content_from_a_bad_request_or_a_refused_key( int $status, array $body, ErrorKind $kind ): void {
		$this->assertSame( $kind, ErrorKind::from_response( $status, $body ) );
	}

	public static function responses(): array {
		return array(
			'Google safety filter'        => array(
				400,
				array(
					'error' => array(
						'code'    => 'safety',
						'message' => 'Request blocked due to safety violations.',
					),
				),
				ErrorKind::Blocked,
			),
			'Google prohibited content'   => array( 400, array( 'error' => array( 'code' => 'prohibited_content' ) ), ErrorKind::Blocked ),
			'Google invalid request'      => array( 400, array( 'error' => array( 'code' => 'invalid_request' ) ), ErrorKind::BadRequest ),
			'Google refused key'          => array( 401, array( 'error' => array( 'code' => 'authentication' ) ), ErrorKind::Authentication ),
			'OpenRouter moderation flag'  => array(
				403,
				array(
					'error' => array(
						'code'     => 403,
						'message'  => 'Input flagged',
						'metadata' => array(
							'reasons'       => array( 'harassment' ),
							'flagged_input' => '…',
						),
					),
				),
				ErrorKind::Blocked,
			),
			'OpenRouter key budget spent' => array(
				403,
				array(
					'error' => array(
						'code'     => 403,
						'metadata' => array( 'limit_source' => 'openrouter_key_limit' ),
					),
				),
				ErrorKind::Forbidden,
			),
			'Body that is not JSON'       => array( 403, array(), ErrorKind::Forbidden ),
		);
	}

	public function test_backoff_doubles_from_half_a_second_up_to_five(): void {
		$policy = new RetryPolicy( new FakeClock() );

		$this->assertSame( 0.5, $policy->delay( 0, null ) );
		$this->assertSame( 1.0, $policy->delay( 1, null ) );
		$this->assertSame( 4.0, $policy->delay( 3, null ) );
		$this->assertSame( 5.0, $policy->delay( 4, null ) );
		$this->assertSame( 5.0, $policy->delay( 10, null ) );
	}

	public function test_jitter_is_plus_or_minus_25_percent(): void {
		$this->assertSame( 0.625, ( new RetryPolicy( new FakeClock( jitter_value: 1.0 ) ) )->delay( 0, null ) );
		$this->assertSame( 0.375, ( new RetryPolicy( new FakeClock( jitter_value: -1.0 ) ) )->delay( 0, null ) );
	}

	public function test_retry_after_wins_over_backoff(): void {
		$this->assertSame( 3.0, ( new RetryPolicy( new FakeClock() ) )->delay( 0, 3.0 ) );
	}

	public function test_retry_after_header_parsing(): void {
		$now = 1_800_000_000.0;

		$this->assertNull( RetryPolicy::parse_retry_after( '', '', $now ) );
		$this->assertSame( 2.0, RetryPolicy::parse_retry_after( '2', '', $now ) );
		$this->assertSame( 0.25, RetryPolicy::parse_retry_after( '9', '250', $now ) );
		$this->assertSame( 30.0, RetryPolicy::parse_retry_after( gmdate( 'D, d M Y H:i:s', (int) $now + 30 ) . ' GMT', '', $now ) );
		$this->assertSame( 0.0, RetryPolicy::parse_retry_after( '-5', '', $now ) );
		$this->assertSame( 600.0, RetryPolicy::parse_retry_after( '86400', '', $now ) );
		$this->assertNull( RetryPolicy::parse_retry_after( 'soon', '', $now ) );
	}
}
