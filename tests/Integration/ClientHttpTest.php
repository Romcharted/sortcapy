<?php
/**
 * Jev client against scripted HTTP responses.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Jev\ChoiceQuestion;
use SortCapy\Jev\CircuitBreaker;
use SortCapy\Jev\Client;
use SortCapy\Jev\Clock;
use SortCapy\Jev\Connection;
use SortCapy\Jev\ConnectionTester;
use SortCapy\Jev\ErrorKind;
use SortCapy\Jev\JevException;
use SortCapy\Jev\NoulQuestion;
use SortCapy\Jev\Privacy;
use SortCapy\Jev\ProviderId;
use SortCapy\Jev\ProviderProfiles;
use SortCapy\Jev\QuestionSet;
use SortCapy\Jev\RequestOptions;
use SortCapy\Jev\ScoreQuestion;
use SortCapy\Plugin;
use SortCapy\Settings\ApiKeyStore;
use SortCapy\Tests\Integration\Support\FakeHttp;
use SortCapy\Tests\Integration\Support\IntegrationClock;
use Yoast\WPTestUtils\WPIntegration\TestCase;

require_once __DIR__ . '/Support/FakeHttp.php';
require_once __DIR__ . '/Support/IntegrationClock.php';

/**
 * @covers \SortCapy\Jev\Client
 * @covers \SortCapy\Jev\CircuitBreaker
 * @covers \SortCapy\Jev\RetryPolicy
 */
final class ClientHttpTest extends TestCase {

	private const KEY = 'sk-or-v1-integration-test-key-0000000000';

	private FakeHttp $http;

	private IntegrationClock $clock;

	public function set_up(): void {
		parent::set_up();
		$this->http  = ( new FakeHttp() )->install();
		$this->clock = new IntegrationClock();

		$container = Plugin::instance()->container();
		$container->reset_all_resolved();
		$container->replace( Clock::class, $this->clock );
		delete_option( CircuitBreaker::OPTION );
	}

	public function tear_down(): void {
		$this->http->uninstall();
		$container = Plugin::instance()->container();
		$container->reset_replacements();
		$container->reset_all_resolved();
		parent::tear_down();
	}

	private function client(): Client {
		return Plugin::instance()->container()->get( Client::class );
	}

	private function breaker(): CircuitBreaker {
		return Plugin::instance()->container()->get( CircuitBreaker::class );
	}

	private function connection( ProviderId $id = ProviderId::OpenRouter, ?Privacy $privacy = null ): Connection {
		$profile = ( new ProviderProfiles() )->get( $id );
		return new Connection( $profile, $profile->default_model(), $privacy ?? new Privacy(), self::KEY );
	}

	private function questions(): QuestionSet {
		return new QuestionSet( array( 'is_test' => new NoulQuestion( 'Is this a test?' ) ) );
	}

	private function call( ?RequestOptions $options = null, ProviderId $id = ProviderId::OpenRouter ) {
		return $this->client()->system_one( $this->connection( $id ), 'Hello', $this->questions(), $options );
	}

	private function expect_failure( ErrorKind $kind, ?RequestOptions $options = null ): JevException {
		try {
			$this->call( $options );
		} catch ( JevException $error ) {
			$this->assertSame( $kind, $error->kind, $error->getMessage() );
			return $error;
		}
		$this->fail( 'Expected a JevException.' );
	}

	public function test_200_returns_typed_answers(): void {
		$this->http->respond( 200, FakeHttp::noul_body() );

		$result = $this->call();

		$this->assertSame( 'typesafe/jev-1.14-20261014', $result->model );
		$this->assertSame( 0.97, $result->answer( 'is_test' )->probability );
		$this->assertSame( 0.00001218, $result->usage->cost );
		$this->assertCount( 1, $this->http->requests );
	}

	public function test_request_shape_and_transport(): void {
		$this->http->respond( 200, FakeHttp::noul_body() );

		$this->call();
		$request = $this->http->requests[0];
		$args    = $request['args'];

		$this->assertSame( 'https://openrouter.ai/api/v1/systemone', $request['url'] );
		$this->assertSame( 'POST', $args['method'] );
		$this->assertSame( 'Bearer ' . self::KEY, $args['headers']['Authorization'] );
		$this->assertSame( 'application/json', $args['headers']['Content-Type'] );
		$this->assertSame( 0, $args['redirection'] );
		$this->assertTrue( $args['sslverify'] );
		$this->assertTrue( $args['reject_unsafe_urls'] );
		$this->assertSame( 'SortCapy/' . SORTCAPY_VERSION, $args['user-agent'] );
		$this->assertStringNotContainsString( home_url(), $args['user-agent'] );
		$this->assertStringNotContainsString( self::KEY, $request['url'] );
		$this->assertStringNotContainsString( self::KEY, (string) $args['body'] );

		$this->assertSame(
			array(
				'model'     => 'typesafe/jev-1.16',
				'state'     => 'Hello',
				'questions' => array(
					'is_test' => array(
						'type'         => 'noul',
						'instructions' => 'Is this a test?',
					),
				),
				'provider'  => array(
					'zdr'             => true,
					'data_collection' => 'deny',
				),
			),
			$this->http->sent_body()
		);
	}

	public function test_questions_and_criteria_are_objects_in_the_body(): void {
		$this->http->respond(
			200,
			(string) wp_json_encode(
				array(
					'model'   => 'jev-1.14.0',
					'answers' => array(
						'0' => array(
							'type'          => 'choice',
							'choice'        => '1',
							'confidence'    => 0.5,
							'probabilities' => array(
								'1' => 0.75,
								'2' => 0.25,
							),
						),
						'1' => array(
							'type'          => 'score',
							'score'         => 0.5,
							'confidence'    => 0.5,
							'legend'        => array(
								'0' => 'Low',
								'1' => 'High',
							),
							'probabilities' => array(
								'0' => 0.5,
								'1' => 0.5,
							),
						),
					),
					'usage'   => array(
						'input_tokens'  => 10,
						'output_tokens' => 2,
					),
				)
			)
		);
		$questions = new QuestionSet();
		$questions->add(
			'0',
			new ChoiceQuestion(
				'Stars?',
				array(
					'1' => 'One',
					'2' => 'Two',
				)
			)
		);
		$questions->add( '1', new ScoreQuestion( 'Level?', array( 'Low', 'High' ) ) );

		$this->client()->system_one( $this->connection( ProviderId::TypeSafe ), array( 'text' => 'Ça marche ?' ), $questions );
		$raw = (string) $this->http->requests[0]['args']['body'];

		$this->assertStringContainsString( '"questions":{"0":{', $raw );
		$this->assertStringContainsString( '"criteria":{"1":"One","2":"Two"}', $raw );
		$this->assertStringContainsString( '"criteria":["Low","High"]', $raw );
		$this->assertStringContainsString( 'Ça marche ?', $raw, 'UTF-8 is sent unescaped.' );
		$this->assertArrayNotHasKey( 'provider', json_decode( $raw, true ), 'TypeSafe has no privacy field.' );
	}

	public function test_vercel_privacy_fields(): void {
		$this->http->respond( 200, FakeHttp::noul_body() );

		$this->call( null, ProviderId::Vercel );

		$this->assertSame( 'https://ai-gateway.vercel.sh/typesafe/v1/systemone', $this->http->requests[0]['url'] );
		$this->assertSame( 'typesafe-ai/jev-1.16.0', $this->http->sent_body()['model'] );
		$this->assertSame( array( 'gateway' => array( 'disallowPromptTraining' => true ) ), $this->http->sent_body()['providerOptions'] );
	}

	public function test_cloudflare_wraps_jev_and_sends_clef_natively(): void {
		$account    = '0123456789abcdef0123456789abcdef';
		$cloudflare = ( new ProviderProfiles() )->get( ProviderId::Cloudflare );
		$wire       = array(
			'is_test' => array(
				'type'         => 'noul',
				'instructions' => 'Is this a test?',
			),
		);

		// Jev: universal endpoint, body in `input`, answer in the REST envelope.
		$this->http->respond(
			200,
			(string) wp_json_encode(
				array(
					'result'  => json_decode( FakeHttp::noul_body( 'is_test', 0.9, 'jev-1.14.0' ), true ),
					'success' => true,
					'errors'  => array(),
				)
			)
		);
		$jev = $this->client()->system_one( new Connection( $cloudflare, 'typesafe/jev-1.14.0', new Privacy(), self::KEY, $account ), 'Hello', $this->questions() );

		$this->assertSame( 'https://api.cloudflare.com/client/v4/accounts/' . $account . '/ai/run', $this->http->requests[0]['url'] );
		$this->assertSame(
			array(
				'model' => 'typesafe/jev-1.14.0',
				'input' => array(
					'state'     => 'Hello',
					'questions' => $wire,
				),
			),
			$this->http->sent_body( 0 )
		);
		$this->assertSame( 'false', $this->http->requests[0]['args']['headers']['cf-aig-collect-log-payload'] );
		$this->assertSame( 'Bearer ' . self::KEY, $this->http->requests[0]['args']['headers']['Authorization'] );
		$this->assertSame( 'jev-1.14.0', $jev->model );
		$this->assertSame( 0.9, $jev->answer( 'is_test' )->probability );

		// Clef: one path per model, native body, bare answer.
		$this->http->respond( 200, FakeHttp::noul_body( 'is_test', 0.2, 'clef-flash' ) );
		$clef = $this->client()->system_one( new Connection( $cloudflare, '@cf/cloudflare/clef-flash', new Privacy(), self::KEY, $account ), 'Hello', $this->questions() );

		$this->assertSame( 'https://api.cloudflare.com/client/v4/accounts/' . $account . '/ai/run/@cf/cloudflare/clef-flash', $this->http->requests[1]['url'] );
		$this->assertSame(
			array(
				'model'     => 'clef-flash',
				'state'     => 'Hello',
				'questions' => $wire,
			),
			$this->http->sent_body( 1 )
		);
		$this->assertSame( 'clef-flash', $clef->model );
		$this->assertSame( 0.2, $clef->answer( 'is_test' )->probability );
	}

	public function test_cloudflare_errors_are_read(): void {
		$this->http->respond( 403, '{"result":null,"success":false,"errors":[{"code":10000,"message":"Authentication error"}],"messages":[]}' );

		$cloudflare = ( new ProviderProfiles() )->get( ProviderId::Cloudflare );
		try {
			$this->client()->system_one( new Connection( $cloudflare, '@cf/cloudflare/clef', new Privacy(), self::KEY, '0123456789abcdef0123456789abcdef' ), 'Hello', $this->questions() );
			$this->fail( 'A 403 is an error.' );
		} catch ( JevException $error ) {
			$this->assertSame( ErrorKind::Forbidden, $error->kind );
			$this->assertSame( 'Cloudflare', $error->provider );
			$this->assertSame( '10000: Authentication error', $error->detail );
		}
	}

	public function test_401_is_an_authentication_error_without_retry_that_pauses_the_calls(): void {
		$this->http->respond( 401, '{"error":{"code":401,"message":"User not found."}}' );

		$error = $this->expect_failure( ErrorKind::Authentication );

		$this->assertSame( 401, $error->http_status );
		$this->assertCount( 1, $this->http->requests );
		$this->assertStringContainsString( 'OpenRouter rejected this API key', $error->user_message() );

		// Every visitor would pay the same failing round trip: 5 minutes off.
		$this->assertTrue( $this->breaker()->is_key_refused() );
		$this->assertEqualsWithDelta( 300.0, $this->breaker()->remaining(), 2.0 );
		$this->assertSame( 'OpenRouter', $this->breaker()->provider() );

		$paused = $this->expect_failure( ErrorKind::CircuitOpen );
		$this->assertCount( 1, $this->http->requests, 'No request while the key is known to be refused.' );
		$this->assertStringContainsString( 'refused the API key', $paused->user_message() );

		// Saving the settings or a key resumes the calls at once.
		update_option( ApiKeyStore::OPTION, array( 'changed' => true ) );
		$this->assertFalse( $this->breaker()->is_open() );
	}

	/**
	 * @dataProvider refused_accounts
	 */
	public function test_402_and_403_pause_the_calls_too( int $status, ErrorKind $kind ): void {
		$this->http->respond( $status, '{"error":{"code":' . $status . ',"message":"Refused."}}' );

		$this->expect_failure( $kind );

		$this->assertTrue( $this->breaker()->is_key_refused() );
	}

	/**
	 * @return array<string, array{int, ErrorKind}>
	 */
	public static function refused_accounts(): array {
		return array(
			'402 no credit'         => array( 402, ErrorKind::PaymentRequired ),
			'403 permission denied' => array( 403, ErrorKind::Forbidden ),
		);
	}

	public function test_content_flagged_by_moderation_never_pauses_the_site(): void {
		$this->http->respond( 403, '{"error":{"code":403,"message":"Input flagged","metadata":{"reasons":["harassment"],"flagged_input":"…","provider_name":"Google"}}}' );

		$error = $this->expect_failure( ErrorKind::Blocked );

		$this->assertCount( 1, $this->http->requests );
		$this->assertFalse( $this->breaker()->is_open(), 'One comment must not stop the checks of every other one.' );
		$this->assertStringContainsString( 'To review', $error->user_message() );
	}

	public function test_the_key_test_never_pauses_the_calls(): void {
		$this->http->respond( 401, '{"error":{"code":401,"message":"User not found."}}' );
		$connection = new Connection( ( new ProviderProfiles() )->get( ProviderId::OpenRouter ), 'typesafe/jev-1.14', new Privacy(), self::KEY );

		$result = Plugin::instance()->container()->get( ConnectionTester::class )->test( $connection );

		$this->assertFalse( $result['ok'] );
		$this->assertFalse( $this->breaker()->is_open() );
	}

	public function test_google_decisions_request_and_answer(): void {
		$this->http->respond( 200, '{"answers":{"is_test":{"type":"noul","noul":0.97,"confidence":0.97}},"usage":{"total_input_tokens":120,"input_tokens_by_modality":[{"modality":"text","tokens":120}],"total_output_tokens":0,"total_tokens":120}}' );

		$result  = $this->client()->system_one( $this->connection( ProviderId::Google ), array( 'comment' => 'Hello' ), $this->questions() );
		$request = $this->http->requests[0];
		$body    = json_decode( $request['args']['body'], true );

		$this->assertSame( 'https://generativelanguage.googleapis.com/v1beta/decisions', $request['url'] );
		$this->assertSame( self::KEY, $request['args']['headers']['x-goog-api-key'] );
		$this->assertArrayNotHasKey( 'Authorization', $request['args']['headers'] );
		$this->assertSame( 'gemini-decision-1', $body['model'] );
		$this->assertSame( '{"comment":"Hello"}', $body['input'] );
		$this->assertArrayNotHasKey( 'state', $body );
		$this->assertSame( 'gemini-decision-1', $result->model );
		$this->assertSame( 120, $result->usage->input_tokens );
		$this->assertSame( 0.97, $result->answer( 'is_test' )->probability );
	}

	public function test_google_safety_filter_blocks_one_item_without_retry_or_pause(): void {
		$this->http->respond( 400, '{"error":{"code":"safety","message":"Request blocked due to safety violations (harmful content). Please modify your input and retry."}}' );

		try {
			$this->client()->system_one( $this->connection( ProviderId::Google ), 'Hello', $this->questions() );
			$this->fail( 'A blocked request is an error.' );
		} catch ( JevException $error ) {
			$this->assertSame( ErrorKind::Blocked, $error->kind );
			$this->assertSame( 'Google AI Studio', $error->provider );
		}
		$this->assertCount( 1, $this->http->requests );
		$this->assertFalse( $this->breaker()->is_open() );
	}

	public function test_an_echoed_key_is_redacted_from_errors(): void {
		$this->http->respond( 401, '{"detail":"Invalid API key ' . self::KEY . '"}' );

		$error = $this->expect_failure( ErrorKind::Authentication );

		$this->assertStringNotContainsString( self::KEY, $error->getMessage() );
		$this->assertStringContainsString( '[redacted]', $error->detail );
	}

	public function test_422_reports_the_validation_detail(): void {
		$this->http->respond( 422, '{"detail":[{"loc":["body","questions","is_test","type"],"msg":"Input should be noul","type":"literal_error"}]}' );

		$error = $this->expect_failure( ErrorKind::Validation );

		$this->assertSame( 'body.questions.is_test.type: Input should be noul', $error->detail );
		$this->assertCount( 1, $this->http->requests );
	}

	public function test_429_with_retry_after_is_retried_after_the_delay(): void {
		$this->http
			->respond( 429, '{"detail":"Too many requests"}', array( 'retry-after' => '2' ) )
			->respond( 200, FakeHttp::noul_body() );

		$this->call();

		$this->assertCount( 2, $this->http->requests );
		$this->assertSame( array( 2.0 ), $this->clock->sleeps );
		$this->assertFalse( $this->breaker()->is_open() );
	}

	public function test_429_without_retry_after_trips_the_breaker_immediately(): void {
		$this->http->respond( 429, '{"error":{"code":429,"message":"Rate limit exceeded"}}' );

		$this->expect_failure( ErrorKind::RateLimited );

		$this->assertCount( 1, $this->http->requests, 'Load shedding is not retried.' );
		$this->assertTrue( $this->breaker()->is_open() );
		$this->assertEqualsWithDelta( 60.0, $this->breaker()->remaining(), 1.0 );
	}

	public function test_an_open_breaker_skips_the_call(): void {
		$this->breaker()->trip( 30 );

		$error = $this->expect_failure( ErrorKind::CircuitOpen );

		$this->assertCount( 0, $this->http->requests );
		$this->assertGreaterThan( 0, $error->retry_after );
	}

	public function test_a_key_test_ignores_the_breaker_and_closes_it_on_success(): void {
		$this->breaker()->trip( 30 );
		$this->http->respond( 200, FakeHttp::noul_body() );

		$this->call( new RequestOptions( respect_breaker: false ) );

		$this->assertFalse( $this->breaker()->is_open() );
	}

	public function test_529_is_retried_twice_with_backoff_then_trips_the_breaker(): void {
		$this->http
			->respond( 529, '{"detail":"Overloaded"}' )
			->respond( 529, '{"detail":"Overloaded"}' )
			->respond( 529, '{"detail":"Overloaded"}' );

		$this->expect_failure( ErrorKind::Overloaded );

		$this->assertCount( 3, $this->http->requests );
		$this->assertSame( array( 0.5, 1.0 ), $this->clock->sleeps );
		$this->assertTrue( $this->breaker()->is_open() );
	}

	public function test_a_server_error_recovers_on_retry(): void {
		$this->http
			->respond( 503, 'Service Unavailable' )
			->respond( 200, FakeHttp::noul_body() );

		$this->call();

		$this->assertCount( 2, $this->http->requests );
		$this->assertFalse( $this->breaker()->is_open() );
	}

	public function test_timeout_is_retried_then_reported(): void {
		$this->http
			->fail( 'cURL error 28: Operation timed out after 3001 milliseconds with 0 bytes received' )
			->fail( 'cURL error 28: Operation timed out after 3001 milliseconds with 0 bytes received' )
			->fail( 'cURL error 28: Operation timed out after 3001 milliseconds with 0 bytes received' );

		$error = $this->expect_failure( ErrorKind::Timeout );

		$this->assertSame( 0, $error->http_status );
		$this->assertCount( 3, $this->http->requests );
		$this->assertTrue( $this->breaker()->is_open() );
	}

	public function test_a_retry_gets_what_is_left_of_the_budget(): void {
		// Real-time options: 2.5 s per attempt, 3 s in all, one retry.
		$realtime = new RequestOptions( timeout: 2.5, budget: 3.0, max_retries: 1 );
		$slow     = function ( float $seconds, \WP_Error|array $outcome ): \Closure {
			return function ( array $args ) use ( $seconds, $outcome ) {
				$this->clock->time += min( $seconds, (float) $args['timeout'] );
				return $outcome;
			};
		};

		// A provider that never answers: the first timeout uses the budget,
		// no second attempt starts.
		$start = $this->clock->now();
		$this->http->respond_with( $slow( 10.0, new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 2500 milliseconds' ) ) );
		$this->expect_failure( ErrorKind::Timeout, $realtime );
		$this->assertCount( 1, $this->http->requests, 'No retry: 0.5 s of delay would leave nothing.' );
		$this->assertLessThanOrEqual( 3.0, $this->clock->now() - $start );

		// A quick 503 after 1.5 s: the retry gets the 1 s left, not 2.5 s.
		$this->breaker()->reset();
		$this->http->requests = array();
		$this->http->respond_with( $slow( 1.5, FakeHttp::response( 503, 'Service Unavailable' ) ) );
		$start = $this->clock->now();
		$this->expect_failure( ErrorKind::Server, $realtime );
		$this->assertCount( 2, $this->http->requests );
		$this->assertEqualsWithDelta( 2.5, $this->http->requests[0]['args']['timeout'], 0.001 );
		$this->assertEqualsWithDelta( 1.0, $this->http->requests[1]['args']['timeout'], 0.001 );
		$this->assertLessThanOrEqual( 3.0, $this->clock->now() - $start );
	}

	public function test_the_budget_limits_retries(): void {
		$this->http
			->respond( 429, '', array( 'retry-after' => '30' ) )
			->respond( 200, FakeHttp::noul_body() );

		$this->expect_failure( ErrorKind::RateLimited, new RequestOptions( budget: 10.0 ) );

		$this->assertCount( 1, $this->http->requests, 'A 30 s Retry-After does not fit a 10 s budget.' );
		$this->assertSame( array(), $this->clock->sleeps );
		$this->assertEqualsWithDelta( 30.0, $this->breaker()->remaining(), 1.0 );
	}

	public function test_an_invalid_200_body_is_reported(): void {
		$this->http->respond( 200, '<html>Gateway</html>' );

		$this->expect_failure( ErrorKind::InvalidResponse );
	}

	public function test_402_is_a_payment_error(): void {
		$this->http->respond( 402, '{"error":{"code":402,"message":"Insufficient credits"}}' );

		$this->assertStringContainsString( 'no credit left', $this->expect_failure( ErrorKind::PaymentRequired )->user_message() );
	}
}
