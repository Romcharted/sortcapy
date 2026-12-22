<?php
/**
 * Connection and privacy fields.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Jev;

use InvalidArgumentException;
use LogicException;
use SortCapy\Jev\Connection;
use SortCapy\Jev\Privacy;
use SortCapy\Jev\ModelFamily;
use SortCapy\Jev\ProviderId;
use SortCapy\Jev\ProviderProfiles;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * @covers \SortCapy\Jev\Connection
 * @covers \SortCapy\Jev\Privacy
 * @covers \SortCapy\Jev\ProviderProfile
 * @covers \SortCapy\Jev\ProviderProfiles
 */
final class ConnectionTest extends TestCase {

	private const KEY = 'sk-or-v1-secret-for-connection-test';

	private const ACCOUNT = '0123456789abcdef0123456789abcdef';

	private function connection( ProviderId $id = ProviderId::OpenRouter ): Connection {
		$profile = ( new ProviderProfiles() )->get( $id );
		return new Connection( $profile, $profile->default_model(), new Privacy(), self::KEY );
	}

	public function test_the_key_is_hidden_from_var_dump_and_print_r(): void {
		$connection = $this->connection();

		$this->assertStringNotContainsString( self::KEY, print_r( $connection, true ) );
		ob_start();
		var_dump( $connection );
		$this->assertStringNotContainsString( self::KEY, (string) ob_get_clean() );
	}

	public function test_a_connection_cannot_be_serialized(): void {
		$this->expectException( LogicException::class );
		serialize( $this->connection() );
	}

	public function test_redact_removes_an_echoed_key(): void {
		$this->assertSame( 'Invalid key [redacted]', $this->connection()->redact( 'Invalid key ' . self::KEY ) );
	}

	public function test_authorization_header(): void {
		$this->assertSame( 'Bearer ' . self::KEY, $this->connection()->authorization() );
	}

	public function test_endpoints_and_pinned_models(): void {
		$profiles = new ProviderProfiles();
		$endpoint = static fn ( ProviderId $id ): string => $profiles->get( $id )->endpoint( $profiles->get( $id )->models[0] );

		$this->assertSame( 'https://openrouter.ai/api/v1/systemone', $endpoint( ProviderId::OpenRouter ) );
		$this->assertSame( 'https://api.typesafe.ai/v1/systemone', $endpoint( ProviderId::TypeSafe ) );
		$this->assertSame( 'https://ai-gateway.vercel.sh/typesafe/v1/systemone', $endpoint( ProviderId::Vercel ) );

		$this->assertSame( 'typesafe/jev-1.16', $profiles->get( ProviderId::OpenRouter )->default_model() );
		$this->assertSame( 'jev-1.16.0', $profiles->get( ProviderId::TypeSafe )->default_model() );
		$this->assertSame( 'typesafe-ai/jev-1.16.0', $profiles->get( ProviderId::Vercel )->default_model() );
		$this->assertSame( 'typesafe/jev-1.14.0', $profiles->get( ProviderId::Cloudflare )->default_model(), 'Cloudflare does not serve Jev 1.16.' );
		$this->assertSame( 'gemini-decision-1', $profiles->get( ProviderId::Google )->default_model() );

		foreach ( $profiles->all() as $profile ) {
			foreach ( $profile->models as $model ) {
				$this->assertStringNotContainsString( 'latest', $model->id, 'Aliases are never offered.' );
				$this->assertNotSame( 'typesafe/jev', $model->id, 'Cloudflare moving Jev alias is never offered.' );
				if ( ModelFamily::Connector === $model->family ) {
					$this->assertSame( 0.0, $model->price, 'SortCapy does not know what a connector costs.' );
				} else {
					$this->assertGreaterThan( 0, $model->price );
				}
				$this->assertLessThan( $model->context_tokens, $model->text_limit, 'The text limit leaves room for the questions.' );
			}
		}
	}

	public function test_cloudflare_puts_the_account_in_the_url_and_one_path_per_clef_model(): void {
		$cloudflare = ( new ProviderProfiles() )->get( ProviderId::Cloudflare );
		$base       = 'https://api.cloudflare.com/client/v4/accounts/' . self::ACCOUNT;

		$this->assertTrue( $cloudflare->needs_account() );
		$this->assertSame( 'SORTCAPY_CLOUDFLARE_API_TOKEN', $cloudflare->key_constant );
		$this->assertSame( $base . '/ai/run', $cloudflare->endpoint( $cloudflare->model( 'typesafe/jev-1.14.0' ), self::ACCOUNT ) );
		$this->assertSame( $base . '/ai/run/@cf/cloudflare/clef', $cloudflare->endpoint( $cloudflare->model( '@cf/cloudflare/clef' ), self::ACCOUNT ) );
		$this->assertSame( $base . '/ai/run/@cf/cloudflare/clef-flash', $cloudflare->endpoint( $cloudflare->model( '@cf/cloudflare/clef-flash' ), self::ACCOUNT ) );
		$this->assertSame( $base . '/ai/run/@cf/cloudflare/clef-omni', $cloudflare->endpoint( $cloudflare->model( '@cf/cloudflare/clef-omni' ), self::ACCOUNT ) );
		$this->assertSame( array( 'typesafe/jev-1.14.0', '@cf/cloudflare/clef-flash', '@cf/cloudflare/clef', '@cf/cloudflare/clef-omni' ), $cloudflare->model_ids() );
		$this->assertSame( array( 32000, 24576, 65536, 64000 ), array_map( static fn ( $model ): int => $model->context_tokens, $cloudflare->models ) );
		$this->assertSame( array( 0.042, 0.038, 0.24, 0.15 ), array_map( static fn ( $model ): float => $model->price, $cloudflare->models ) );
	}

	/**
	 * Anything but 32 hexadecimal characters could point the URL, and the
	 * token, elsewhere.
	 *
	 * @dataProvider invalid_accounts
	 *
	 * @param string $account Candidate.
	 */
	public function test_a_malformed_account_never_reaches_the_url( string $account ): void {
		$cloudflare = ( new ProviderProfiles() )->get( ProviderId::Cloudflare );

		try {
			$cloudflare->endpoint( $cloudflare->models[0], $account );
			$this->fail( 'Endpoint built with ' . $account );
		} catch ( InvalidArgumentException ) {
			$this->assertTrue( true );
		}

		$this->expectException( InvalidArgumentException::class );
		new Connection( $cloudflare, $cloudflare->default_model(), new Privacy(), self::KEY, $account );
	}

	/**
	 * Malformed account identifiers.
	 *
	 * @return array<string, array{string}>
	 */
	public static function invalid_accounts(): array {
		return array(
			'empty'      => array( '' ),
			'too short'  => array( '0123456789abcdef' ),
			'upper case' => array( strtoupper( self::ACCOUNT ) ),
			'host'       => array( 'evil.example/x?' . substr( self::ACCOUNT, 0, 16 ) ),
			'path'       => array( '../' . substr( self::ACCOUNT, 3 ) ),
		);
	}

	public function test_bodies_native_and_wrapped(): void {
		$profiles     = new ProviderProfiles();
		$cloudflare   = $profiles->get( ProviderId::Cloudflare );
		$openrouter   = $profiles->get( ProviderId::OpenRouter );
		$questions    = new \stdClass();
		$questions->q = array( 'type' => 'noul' );
		$privacy      = new Privacy();

		$this->assertSame(
			array(
				'model' => 'typesafe/jev-1.14.0',
				'input' => array(
					'state'     => 'Hello',
					'questions' => $questions,
				),
			),
			$cloudflare->payload( $cloudflare->model( 'typesafe/jev-1.14.0' ), 'Hello', $questions, $privacy )
		);
		$this->assertSame(
			array(
				'model'     => 'clef',
				'state'     => 'Hello',
				'questions' => $questions,
			),
			$cloudflare->payload( $cloudflare->model( '@cf/cloudflare/clef' ), 'Hello', $questions, $privacy )
		);
		$this->assertSame( 'clef-flash', $cloudflare->payload( $cloudflare->model( '@cf/cloudflare/clef-flash' ), 'Hello', $questions, $privacy )['model'] );
		$this->assertSame(
			array(
				'model'     => 'typesafe/jev-1.16',
				'state'     => 'Hello',
				'questions' => $questions,
				'provider'  => array(
					'zdr'             => true,
					'data_collection' => 'deny',
				),
			),
			$openrouter->payload( $openrouter->models[0], 'Hello', $questions, $privacy ),
			'The other providers keep the native body.'
		);
	}

	public function test_cloudflare_headers_keep_payloads_out_of_the_gateway_logs(): void {
		$cloudflare = ( new ProviderProfiles() )->get( ProviderId::Cloudflare );
		$connection = new Connection( $cloudflare, '@cf/cloudflare/clef', new Privacy(), self::KEY, self::ACCOUNT );

		$this->assertSame( 'false', $connection->headers()['cf-aig-collect-log-payload'] );
		$this->assertSame( 'Bearer ' . self::KEY, $connection->headers()['Authorization'] );
		$this->assertSame( 'https://api.cloudflare.com/client/v4/accounts/' . self::ACCOUNT . '/ai/run/@cf/cloudflare/clef', $connection->endpoint() );
		$this->assertArrayNotHasKey( 'cf-aig-collect-log-payload', ( new Connection( $cloudflare, '@cf/cloudflare/clef', new Privacy( cloudflare_skip_payload_logs: false ), self::KEY, self::ACCOUNT ) )->headers() );
		$this->assertArrayNotHasKey( 'cf-aig-collect-log-payload', $this->connection()->headers(), 'Only Cloudflare reads it.' );
		$this->assertArrayNotHasKey( 'cf-aig-collect-log', $connection->headers(), 'This header inverts the gateway default: never sent.' );
	}

	public function test_default_privacy_fields(): void {
		$profiles = new ProviderProfiles();
		$privacy  = new Privacy();

		$this->assertSame(
			array(
				'provider' => array(
					'zdr'             => true,
					'data_collection' => 'deny',
				),
			),
			$profiles->get( ProviderId::OpenRouter )->privacy_fields( $privacy )
		);
		$this->assertSame(
			array( 'providerOptions' => array( 'gateway' => array( 'disallowPromptTraining' => true ) ) ),
			$profiles->get( ProviderId::Vercel )->privacy_fields( $privacy )
		);
		$this->assertSame( array(), $profiles->get( ProviderId::TypeSafe )->privacy_fields( $privacy ) );
	}

	public function test_privacy_fields_follow_the_options(): void {
		$profiles = new ProviderProfiles();
		$privacy  = new Privacy( false, false, false, true );

		$this->assertSame( array(), $profiles->get( ProviderId::OpenRouter )->privacy_fields( $privacy ) );
		$this->assertSame(
			array( 'providerOptions' => array( 'gateway' => array( 'zeroDataRetention' => true ) ) ),
			$profiles->get( ProviderId::Vercel )->privacy_fields( $privacy )
		);
	}

	public function test_every_jev_version_has_the_same_price_limits_and_zero_data_retention(): void {
		$profiles = new ProviderProfiles();
		$versions = array(
			ProviderId::OpenRouter->value => array( 'typesafe/jev-1.16', 'typesafe/jev-1.14', 'typesafe/jev-1.13' ),
			ProviderId::TypeSafe->value   => array( 'jev-1.16.0', 'jev-1.14.0', 'jev-1.13.0' ),
			ProviderId::Vercel->value     => array( 'typesafe-ai/jev-1.16.0', 'typesafe-ai/jev-1.14.0' ),
		);

		foreach ( $versions as $provider => $ids ) {
			foreach ( $ids as $id ) {
				$profile = $profiles->get( ProviderId::from( $provider ) );
				$this->assertTrue( $profile->supports_model( $id ), $id );
				$model = $profile->model( $id );
				$this->assertSame( ModelFamily::Jev, $model->family, $id );
				$this->assertSame( 0.042, $model->price, $id . ': the standard price, not a launch offer.' );
				$this->assertSame( 32000, $model->context_tokens, $id );
				$this->assertSame( 30000, $model->text_limit, $id );
				$this->assertTrue( $model->zero_data_retention, $id );
			}
		}
	}

	public function test_gemini_decision_is_offered_on_openrouter_vercel_and_google(): void {
		$profiles = new ProviderProfiles();
		$all      = array( 'text', 'image', 'audio', 'video', 'pdf' );
		// Provider, model, inputs, zero data retention (Gemini Decision 2 is
		// served by Vertex AI too, inside the gateways' ZDR routing).
		$expected = array(
			array( ProviderId::OpenRouter, 'google/gemini-decision-1', $all, false ),
			array( ProviderId::OpenRouter, 'google/gemini-decision-2', $all, true ),
			array( ProviderId::Vercel, 'google/gemini-decision-1', array( 'text', 'image' ), false ),
			array( ProviderId::Vercel, 'google/gemini-decision-2', array( 'text', 'image' ), true ),
			array( ProviderId::Google, 'gemini-decision-1', $all, false ),
			array( ProviderId::Google, 'gemini-decision-2', $all, false ),
		);

		foreach ( $expected as list( $provider_id, $id, $inputs, $zdr ) ) {
			$provider = $provider_id->value . ' ' . $id;
			$profile  = $profiles->get( $provider_id );
			$this->assertTrue( $profile->supports_model( $id ), $provider );
			$model = $profile->model( $id );
			$this->assertSame( ModelFamily::GeminiDecision, $model->family, $provider );
			$this->assertSame( 0.10, $model->price, $provider );
			$this->assertSame( 0.0, $model->output_price, $provider );
			$this->assertSame( 262144, $model->context_tokens, $provider );
			$this->assertSame( $inputs, $model->to_array()['inputs'], $provider );
			$this->assertSame( $zdr, $model->zero_data_retention, $provider );
		}

		$this->assertNotSame( 'google/gemini-decision-1', $profiles->get( ProviderId::OpenRouter )->default_model(), 'Jev stays the default.' );
		$this->assertTrue( $profiles->get( ProviderId::OpenRouter )->model( 'typesafe/jev-1.14' )->zero_data_retention );
		$this->assertSame( array( 'text', 'image' ), $profiles->get( ProviderId::OpenRouter )->model( 'typesafe/jev-1.14' )->to_array()['inputs'] );
		$this->assertSame( array( 'text', 'image', 'audio', 'video' ), $profiles->get( ProviderId::Cloudflare )->model( '@cf/cloudflare/clef-omni' )->to_array()['inputs'] );
	}

	public function test_google_endpoint_and_key_header(): void {
		$google     = ( new ProviderProfiles() )->get( ProviderId::Google );
		$connection = new Connection( $google, 'gemini-decision-1', new Privacy(), self::KEY );

		$this->assertSame( 'https://generativelanguage.googleapis.com/v1beta/decisions', $connection->endpoint() );
		$this->assertSame( 'SORTCAPY_GOOGLE_API_KEY', $google->key_constant );
		$this->assertSame( self::KEY, $connection->headers()['x-goog-api-key'] );
		$this->assertArrayNotHasKey( 'Authorization', $connection->headers(), 'The key travels in Google\'s own header only.' );
		$this->assertSame( 'Invalid key [redacted]', $connection->redact( 'Invalid key ' . self::KEY ) );
		$this->assertSame( array(), $google->privacy_fields( new Privacy() ) );
		$this->assertSame( array(), $google->privacy_headers( new Privacy() ) );
	}

	public function test_google_body_uses_input_and_its_own_criteria_names(): void {
		\Brain\Monkey\Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		$google    = ( new ProviderProfiles() )->get( ProviderId::Google );
		$model     = $google->model( 'gemini-decision-1' );
		$questions = ( new \SortCapy\Jev\QuestionSet(
			array(
				'category' => new \SortCapy\Jev\ChoiceQuestion(
					'Which kind of comment is this?',
					array(
						'spam' => 'Advertising.',
						'ham'  => 'A real comment.',
					)
				),
				'flag_x'   => new \SortCapy\Jev\NoulQuestion( 'Is it rude?', 'Insults or slurs.', 'Polite.' ),
			)
		) )->to_wire();

		$body = $google->payload( $model, array( 'comment' => 'Buy now' ), $questions, new Privacy() );

		$this->assertSame( array( 'model', 'input', 'questions' ), array_keys( $body ) );
		$this->assertSame( 'gemini-decision-1', $body['model'] );
		$this->assertSame( '{"comment":"Buy now"}', $body['input'], 'A JSON state is sent as text.' );
		$this->assertSame( 'choice', $body['questions']->category['type'] );
		$this->assertSame(
			array(
				'true_description'  => 'Insults or slurs.',
				'false_description' => 'Polite.',
			),
			(array) $body['questions']->flag_x['criteria']
		);
		$this->assertSame( 'Hello', $google->payload( $model, 'Hello', $questions, new Privacy() )['input'] );
	}

	public function test_google_refuses_a_question_key_it_cannot_take(): void {
		$google                    = ( new ProviderProfiles() )->get( ProviderId::Google );
		$questions                 = new \stdClass();
		$questions->{'not a key!'} = array( 'type' => 'noul' );

		$this->expectException( InvalidArgumentException::class );
		$google->payload( $google->models[0], 'Hello', $questions, new Privacy() );
	}

	public function test_privacy_from_array_ignores_bad_values(): void {
		$privacy = Privacy::from_array(
			array(
				'openrouter_zdr'             => false,
				'vercel_zero_data_retention' => 'yes',
			)
		);

		$this->assertFalse( $privacy->openrouter_zdr );
		$this->assertTrue( $privacy->openrouter_deny_data_collection );
		$this->assertFalse( $privacy->vercel_zero_data_retention );
	}
}
