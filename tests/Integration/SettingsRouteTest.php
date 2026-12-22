<?php
/**
 * /sortcapy/v1/settings routes.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Capabilities;
use SortCapy\Jev\CircuitBreaker;
use SortCapy\Plugin;
use SortCapy\Settings\ApiKeyStore;
use SortCapy\Settings\Settings;
use SortCapy\Tests\Integration\Support\FakeHttp;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use Yoast\WPTestUtils\WPIntegration\TestCase;

require_once __DIR__ . '/Support/FakeHttp.php';

/**
 * @covers \SortCapy\Rest\SettingsController
 * @covers \SortCapy\Settings\Settings
 * @covers \SortCapy\Settings\ApiKeyStore
 * @covers \SortCapy\Jev\ConnectionTester
 */
final class SettingsRouteTest extends TestCase {

	private const KEY = 'sk-or-v1-route-test-key-1111111111111111';

	private WP_REST_Server $server;

	private FakeHttp $http;

	public function set_up(): void {
		parent::set_up();

		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		$this->server   = $wp_rest_server;
		do_action( 'rest_api_init', $this->server );

		Plugin::instance()->activate();
		Plugin::instance()->container()->reset_all_resolved();
		delete_option( Settings::OPTION );
		delete_option( ApiKeyStore::OPTION );
		delete_option( CircuitBreaker::OPTION );
		$this->http = ( new FakeHttp() )->install();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		$this->http->uninstall();
		( new Capabilities() )->remove_from_all_roles();
		parent::tear_down();
	}

	/**
	 * @param array<string, mixed> $params Body parameters.
	 */
	private function request( string $method, string $route, array $params = array() ): WP_REST_Response {
		$path    = (string) wp_parse_url( $route, PHP_URL_PATH );
		$request = new WP_REST_Request( $method, '/sortcapy/v1' . $path );
		parse_str( (string) wp_parse_url( $route, PHP_URL_QUERY ), $query );
		$request->set_query_params( $query );
		if ( array() !== $params ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}
		return $this->server->dispatch( $request );
	}

	private function assert_no_key( WP_REST_Response $response, string $key = self::KEY ): void {
		$json = (string) wp_json_encode( $response->get_data() );
		$this->assertStringNotContainsString( $key, $json );
		$this->assertStringNotContainsString( 'sc1:', $json, 'The ciphertext is never returned either.' );
	}

	public function test_routes_are_registered(): void {
		$routes = $this->server->get_routes();

		foreach ( array( '/sortcapy/v1/settings', '/sortcapy/v1/settings/key', '/sortcapy/v1/settings/test-key' ) as $route ) {
			$this->assertArrayHasKey( $route, $routes );
		}
	}

	/**
	 * @dataProvider routes
	 */
	public function test_every_route_needs_the_capability( string $method, string $route ): void {
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->request( $method, $route )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->request( $method, $route )->get_status() );
		$this->assertCount( 0, $this->http->requests );
	}

	public static function routes(): array {
		return array(
			'GET settings'  => array( 'GET', '/settings' ),
			'POST settings' => array( 'POST', '/settings' ),
			'DELETE key'    => array( 'DELETE', '/settings/key?provider=openrouter' ),
			'POST test-key' => array( 'POST', '/settings/test-key' ),
		);
	}

	public function test_defaults(): void {
		$data = $this->request( 'GET', '/settings' )->get_data();

		$this->assertSame( 'openrouter', $data['provider'] );
		$this->assertSame( 'typesafe/jev-1.16', $data['model'] );
		$this->assertFalse( $data['key']['has_key'] );
		$this->assertSame( 'none', $data['key']['source'] );
		$this->assertSame( 'SORTCAPY_OPENROUTER_API_KEY', $data['key']['constant_name'] );
		$this->assertTrue( $data['privacy']['openrouter_zdr'] );
		$this->assertFalse( $data['privacy']['vercel_zero_data_retention'] );
		$this->assertSame( array( 'openrouter', 'typesafe', 'vercel', 'cloudflare', 'google' ), array_column( $data['providers'], 'id' ) );
		$this->assertFalse( $data['breaker']['open'] );
		$this->assertSame( 0.042, $data['price'] );
		$this->assertSame( 30000, $data['text_limit'] );
		$this->assertTrue( $data['privacy']['cloudflare_skip_payload_logs'] );

		$cloudflare = $data['providers'][3];
		$this->assertSame( 'SORTCAPY_CLOUDFLARE_API_TOKEN', $cloudflare['key']['constant_name'] );
		$this->assertTrue( $cloudflare['account']['required'] );
		$this->assertNull( $cloudflare['account']['account_id'] );
		$this->assertSame( 'SORTCAPY_CLOUDFLARE_ACCOUNT_ID', $cloudflare['account']['constant_name'] );
		$this->assertFalse( $data['providers'][0]['account']['required'] );
		$this->assertSame( array( 'typesafe/jev-1.14.0', '@cf/cloudflare/clef-flash', '@cf/cloudflare/clef', '@cf/cloudflare/clef-omni' ), array_column( $cloudflare['models'], 'id' ) );
		$this->assertSame( array( 0.042, 0.038, 0.24, 0.15 ), array_column( $cloudflare['models'], 'price' ) );
		$this->assertSame( array( 30000, 22000, 58000, 58000 ), array_column( $cloudflare['models'], 'text_limit' ) );
	}

	public function test_the_cloudflare_account_id_is_validated_saved_and_removed(): void {
		foreach ( array( 'not-an-account', 'evil.example.com/0123456789abcdef', str_repeat( 'g', 32 ) ) as $invalid ) {
			$response = $this->request(
				'POST',
				'/settings',
				array(
					'provider'   => 'cloudflare',
					'account_id' => $invalid,
				)
			);
			$this->assertSame( 400, $response->get_status(), $invalid );
			$this->assertSame( 'sortcapy_invalid_settings', $response->get_data()['code'] );
		}
		$this->assertFalse( get_option( Settings::OPTION ), 'Nothing is written when a value is refused.' );

		$data = $this->request(
			'POST',
			'/settings',
			array(
				'provider'   => 'cloudflare',
				'model'      => '@cf/cloudflare/clef',
				'account_id' => ' 0123456789ABCDEF0123456789ABCDEF ',
			)
		)->get_data();

		$this->assertSame( 'cloudflare', $data['provider'] );
		$this->assertSame( '@cf/cloudflare/clef', $data['model'] );
		$this->assertSame( 0.24, $data['price'], 'The price of the selected model.' );
		$this->assertSame( 58000, $data['text_limit'] );
		$this->assertSame( '0123456789abcdef0123456789abcdef', $data['providers'][3]['account']['account_id'], 'Trimmed and lower-cased.' );
		$this->assertSame( 'database', $data['providers'][3]['account']['source'] );

		$data = $this->request(
			'POST',
			'/settings',
			array(
				'provider'   => 'cloudflare',
				'account_id' => '',
			)
		)->get_data();
		$this->assertNull( $data['providers'][3]['account']['account_id'] );

		$refused = $this->request(
			'POST',
			'/settings',
			array(
				'provider'   => 'openrouter',
				'account_id' => '0123456789abcdef0123456789abcdef',
			)
		);
		$this->assertSame( 400, $refused->get_status(), 'OpenRouter has no account ID.' );
	}

	public function test_a_cloudflare_test_without_account_says_so_and_sends_nothing(): void {
		$this->request(
			'POST',
			'/settings',
			array(
				'provider' => 'cloudflare',
				'api_key'  => 'cf-token-route-test-3333333333333333333333',
			)
		);

		$data = $this->request( 'POST', '/settings/test-key', array( 'provider' => 'cloudflare' ) )->get_data();

		$this->assertFalse( $data['ok'] );
		$this->assertSame( 'not_configured', $data['error']['code'] );
		$this->assertSame( 'No Cloudflare account ID is set.', $data['error']['message'] );
		$this->assertCount( 0, $this->http->requests );

		// A typed account ID is used for the test without being saved.
		$this->http->respond( 200, FakeHttp::noul_body( 'is_test', 0.97, 'jev-1.14.0' ) );
		$data = $this->request(
			'POST',
			'/settings/test-key',
			array(
				'provider'   => 'cloudflare',
				'account_id' => 'fedcba9876543210fedcba9876543210',
			)
		)->get_data();

		$this->assertTrue( $data['ok'] );
		$this->assertSame( 'https://api.cloudflare.com/client/v4/accounts/fedcba9876543210fedcba9876543210/ai/run', $this->http->requests[0]['url'] );
		$this->assertNull( $this->request( 'GET', '/settings' )->get_data()['providers'][3]['account']['account_id'] );
	}

	public function test_prices_are_per_model_and_the_old_single_price_still_applies_to_jev(): void {
		// A site that set the single price of earlier versions.
		update_option( Settings::OPTION, array( 'price' => 0.05 ) );

		$data = $this->request( 'GET', '/settings' )->get_data();
		$this->assertSame( 0.05, $data['price'] );
		$this->assertSame( array( 0.05, 0.038, 0.24, 0.15 ), array_column( $data['providers'][3]['models'], 'price' ), 'Only Jev models take the old price.' );

		$data = $this->request(
			'POST',
			'/settings',
			array(
				'provider' => 'cloudflare',
				'model'    => '@cf/cloudflare/clef-flash',
				'price'    => 0.04,
			)
		)->get_data();

		$this->assertSame( 0.04, $data['price'] );
		$this->assertSame( array( 0.05, 0.04, 0.24, 0.15 ), array_column( $data['providers'][3]['models'], 'price' ) );
		$this->assertEqualsWithDelta( 40.0, Settings::nanos_per_token(), 0.0001, 'Decisions use the selected model\'s price.' );
		$this->assertSame( 22000, Settings::text_limit() );
	}

	public function test_each_model_shows_its_prices_context_and_inputs(): void {
		$data       = $this->request( 'GET', '/settings' )->get_data();
		$providers  = array_column( $data['providers'], null, 'id' );
		$openrouter = array_column( $providers['openrouter']['models'], null, 'id' );
		$gemini     = $openrouter['google/gemini-decision-1'];

		$this->assertSame( array( 'typesafe/jev-1.16', 'typesafe/jev-1.14', 'typesafe/jev-1.13', 'google/gemini-decision-2', 'google/gemini-decision-1' ), array_keys( $openrouter ) );
		$this->assertSame( 'gemini_decision', $gemini['family'] );
		$this->assertSame( 0.1, $gemini['list_price'] );
		$this->assertSame( 0.1, $gemini['price'] );
		$this->assertSame( 0.0, $gemini['output_price'] );
		$this->assertSame( 262144, $gemini['context_tokens'] );
		$this->assertSame( array( 'text', 'image', 'audio', 'video', 'pdf' ), $gemini['inputs'] );
		$this->assertFalse( $gemini['zero_data_retention'] );
		$this->assertTrue( $openrouter['typesafe/jev-1.16']['zero_data_retention'], 'The default model works with the default privacy options.' );
		$this->assertTrue( $openrouter['google/gemini-decision-2']['zero_data_retention'] );
		$this->assertSame( array( 'text', 'image' ), array_column( $providers['vercel']['models'], null, 'id' )['google/gemini-decision-1']['inputs'] );

		$google = $providers['google'];
		$this->assertSame( 'SORTCAPY_GOOGLE_API_KEY', $google['key']['constant_name'] );
		$this->assertSame( array( 'gemini-decision-1', 'gemini-decision-2' ), array_column( $google['models'], 'id' ) );
		$this->assertFalse( $google['account']['required'] );
	}

	public function test_zero_data_retention_and_a_model_outside_it_are_never_saved_together(): void {
		$response = $this->request(
			'POST',
			'/settings',
			array( 'model' => 'google/gemini-decision-1' )
		);
		$this->assertSame( 400, $response->get_status(), 'OpenRouter routes Gemini only outside its ZDR list.' );
		$this->assertSame( 'sortcapy_invalid_settings', $response->get_data()['code'] );
		$this->assertStringContainsString( 'Zero data retention only', $response->get_data()['message'] );
		$this->assertSame( 'typesafe/jev-1.16', $this->request( 'GET', '/settings' )->get_data()['model'], 'Nothing was written.' );

		$data = $this->request(
			'POST',
			'/settings',
			array(
				'model'   => 'google/gemini-decision-1',
				'privacy' => array( 'openrouter_zdr' => false ),
			)
		)->get_data();
		$this->assertSame( 'google/gemini-decision-1', $data['model'] );
		$this->assertFalse( $data['privacy']['openrouter_zdr'] );
		$this->assertTrue( $data['privacy']['openrouter_deny_data_collection'], 'The other options stay as they were.' );
		$this->assertSame( 0.1, $data['price'] );
		$this->assertSame( 200000, $data['text_limit'] );
		$this->assertEqualsWithDelta( 100.0, Settings::nanos_per_token(), 0.0001, 'Decisions are priced at Gemini\'s rate.' );

		$response = $this->request( 'POST', '/settings', array( 'privacy' => array( 'openrouter_zdr' => true ) ) );
		$this->assertSame( 400, $response->get_status(), 'Turning ZDR back on with Gemini selected is refused too.' );

		$response = $this->request(
			'POST',
			'/settings',
			array(
				'provider' => 'vercel',
				'model'    => 'google/gemini-decision-1',
				'privacy'  => array( 'vercel_zero_data_retention' => true ),
			)
		);
		$this->assertSame( 400, $response->get_status(), 'Vercel\'s ZDR option follows the same rule.' );
	}

	public function test_gemini_decision_2_is_saved_with_zero_data_retention_on(): void {
		$data = $this->request( 'POST', '/settings', array( 'model' => 'google/gemini-decision-2' ) )->get_data();

		$this->assertSame( 'google/gemini-decision-2', $data['model'] );
		$this->assertTrue( $data['privacy']['openrouter_zdr'] );
		$this->assertSame( 0.1, $data['price'] );
	}

	public function test_the_shadow_model_is_off_by_default_with_ten_percent_and_one_dollar(): void {
		$shadow = $this->request( 'GET', '/settings' )->get_data()['shadow'];

		$this->assertFalse( $shadow['enabled'] );
		$this->assertNull( $shadow['provider'] );
		$this->assertSame( 10, $shadow['sample_rate'] );
		$this->assertSame( 1.0, $shadow['monthly_cap'] );
		$this->assertSame( 1_000_000_000, $shadow['cap_nanos'] );
		$this->assertSame( 'off', $shadow['state'] );
		$this->assertSame( 0, $shadow['spent_nanos'] );
	}

	public function test_a_shadow_model_is_saved_with_its_own_key_without_changing_the_active_one(): void {
		$data = $this->request(
			'POST',
			'/settings',
			array(
				'shadow'       => array(
					'enabled'     => true,
					'provider'    => 'google',
					'model'       => 'gemini-decision-1',
					'sample_rate' => 20,
					'monthly_cap' => 2.5,
				),
				'api_key'      => 'AIza-route-test-key-2222222222222222222222',
				'key_provider' => 'google',
			)
		)->get_data();

		$this->assertSame( 'openrouter', $data['provider'], 'The active provider did not change.' );
		$this->assertFalse( $data['key']['has_key'], 'The key went to Google AI Studio.' );
		$this->assertTrue( $data['shadow']['enabled'] );
		$this->assertSame( 'Gemini Decision 1', $data['shadow']['model_label'] );
		$this->assertSame( 0.1, $data['shadow']['price'] );
		$this->assertTrue( $data['shadow']['has_key'] );
		$this->assertSame( 'active', $data['shadow']['state'] );
		$this->assertSame( 20, $data['shadow']['sample_rate'] );
		$this->assertSame( 2_500_000_000, $data['shadow']['cap_nanos'] );
		$this->assert_no_key( $this->request( 'GET', '/settings' ), 'AIza-route-test-key-2222222222222222222222' );
	}

	public function test_the_shadow_model_follows_the_zero_data_retention_rule_without_turning_it_off(): void {
		$shadow   = array(
			'enabled'  => true,
			'provider' => 'openrouter',
			'model'    => 'google/gemini-decision-1',
		);
		$response = $this->request( 'POST', '/settings', array( 'shadow' => $shadow ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertStringContainsString( 'it also applies to the active model', $response->get_data()['message'] );
		$data = $this->request( 'GET', '/settings' )->get_data();
		$this->assertTrue( $data['privacy']['openrouter_zdr'], 'Never turned off for the owner.' );
		$this->assertFalse( $data['shadow']['enabled'] );

		$data = $this->request(
			'POST',
			'/settings',
			array(
				'privacy' => array( 'openrouter_zdr' => false ),
				'shadow'  => $shadow,
			)
		)->get_data();
		$this->assertTrue( $data['shadow']['enabled'], 'Saved once the owner turned the option off.' );

		$response = $this->request( 'POST', '/settings', array( 'privacy' => array( 'openrouter_zdr' => true ) ) );
		$this->assertSame( 400, $response->get_status(), 'Turning it back on with that shadow model is refused too.' );
	}

	public function test_the_active_model_and_the_connector_cannot_be_the_shadow_model(): void {
		$response = $this->request(
			'POST',
			'/settings',
			array(
				'shadow' => array(
					'enabled'  => true,
					'provider' => 'openrouter',
					'model'    => 'typesafe/jev-1.16',
				),
			)
		);
		$this->assertSame( 400, $response->get_status() );

		$response = $this->request(
			'POST',
			'/settings',
			array(
				'shadow' => array(
					'enabled'  => true,
					'provider' => 'wp_ai_client',
					'model'    => 'wp-ai-client',
				),
			)
		);
		$this->assertSame( 400, $response->get_status() );

		$response = $this->request( 'POST', '/settings', array( 'shadow' => array( 'sample_rate' => 0 ) ) );
		$this->assertSame( 400, $response->get_status() );
	}

	public function test_switching_makes_the_shadow_model_active_and_keeps_comparing(): void {
		$this->request(
			'POST',
			'/settings',
			array(
				'shadow' => array(
					'enabled'  => true,
					'provider' => 'openrouter',
					'model'    => 'typesafe/jev-1.13',
				),
			)
		);

		$data = $this->request( 'POST', '/settings/switch-model' )->get_data();

		$this->assertSame( 'typesafe/jev-1.13', $data['model'] );
		$this->assertSame( 'typesafe/jev-1.16', $data['shadow']['model'] );
		$this->assertTrue( $data['shadow']['enabled'] );
	}

	public function test_only_managers_switch_the_model(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->request( 'POST', '/settings/switch-model' )->get_status() );
	}

	public function test_saving_the_settings_resumes_calls_paused_by_a_refused_key(): void {
		$breaker = Plugin::instance()->container()->get( CircuitBreaker::class );
		$breaker->trip( 300.0, \SortCapy\Jev\ErrorKind::Authentication, 'OpenRouter' );

		$data = $this->request( 'GET', '/settings' )->get_data();
		$this->assertTrue( $data['breaker']['open'] );
		$this->assertTrue( $data['breaker']['key_refused'] );
		$this->assertSame( 'authentication', $data['breaker']['reason'] );
		$this->assertSame( 'OpenRouter', $data['breaker']['provider'] );

		$data = $this->request( 'POST', '/settings', array( 'api_key' => self::KEY ) )->get_data();
		$this->assertFalse( $data['breaker']['open'] );
	}

	public function test_saving_a_key_stores_it_encrypted_and_returns_only_its_fingerprint(): void {
		$response = $this->request(
			'POST',
			'/settings',
			array(
				'provider' => 'openrouter',
				'api_key'  => self::KEY,
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assert_no_key( $response );
		$this->assertSame( 'database', $response->get_data()['key']['source'] );
		$this->assertSame( ApiKeyStore::fingerprint( self::KEY ), $response->get_data()['key']['fingerprint'] );

		global $wpdb;
		// Reads the raw row on purpose: what is really written in the database.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", ApiKeyStore::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$this->assertStringNotContainsString( self::KEY, $row->option_value );
		$this->assertStringNotContainsString( 'route-test-key', $row->option_value );
		$this->assertStringContainsString( 'sc1:', $row->option_value );
		$this->assertContains( $row->autoload, array( 'off', 'no' ) );

		$this->assert_no_key( $this->request( 'GET', '/settings' ) );
		$this->assertSame( self::KEY, Plugin::instance()->container()->get( ApiKeyStore::class )->key( \SortCapy\Jev\ProviderId::OpenRouter ) );
	}

	public function test_an_invalid_key_is_refused_without_echo(): void {
		$response = $this->request( 'POST', '/settings', array( 'api_key' => 'not a key' ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'sortcapy_invalid_key', $response->get_data()['code'] );
		$this->assert_no_key( $response, 'not a key' );
		$this->assertFalse( get_option( ApiKeyStore::OPTION ) );
	}

	public function test_an_unknown_model_is_refused(): void {
		$response = $this->request( 'POST', '/settings', array( 'model' => '~typesafe/jev-latest' ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'sortcapy_invalid_model', $response->get_data()['code'] );
	}

	public function test_an_unknown_provider_is_refused_by_the_schema(): void {
		$this->assertSame( 400, $this->request( 'POST', '/settings', array( 'provider' => 'evil' ) )->get_status() );
	}

	public function test_provider_model_and_privacy_are_saved(): void {
		$data = $this->request(
			'POST',
			'/settings',
			array(
				'provider' => 'typesafe',
				'model'    => 'jev-1.13.0',
				'privacy'  => array( 'openrouter_zdr' => false ),
			)
		)->get_data();

		$this->assertSame( 'typesafe', $data['provider'] );
		$this->assertSame( 'jev-1.13.0', $data['model'] );
		$this->assertFalse( $data['privacy']['openrouter_zdr'] );
		$this->assertTrue( $data['privacy']['openrouter_deny_data_collection'] );
	}

	public function test_deleting_a_key(): void {
		$this->request( 'POST', '/settings', array( 'api_key' => self::KEY ) );

		$data = $this->request( 'DELETE', '/settings/key?provider=openrouter' )->get_data();

		$this->assertFalse( $data['key']['has_key'] );
		$this->assertFalse( get_option( ApiKeyStore::OPTION ) );
	}

	public function test_key_test_success_with_the_stored_key(): void {
		$this->request( 'POST', '/settings', array( 'api_key' => self::KEY ) );
		$this->http->respond( 200, FakeHttp::noul_body() );

		$response = $this->request( 'POST', '/settings/test-key' );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $data['ok'] );
		$this->assertSame( 'typesafe/jev-1.14-20261014', $data['model_served'] );
		$this->assertSame( 290, $data['usage']['input_tokens'] );
		$this->assertSame( 'Bearer ' . self::KEY, $this->http->requests[0]['args']['headers']['Authorization'] );
		$this->assert_no_key( $response );

		$schema = $this->server->dispatch( new WP_REST_Request( 'OPTIONS', '/sortcapy/v1/settings/test-key' ) )->get_data()['schema'];
		$this->assertTrue( rest_validate_value_from_schema( $data, $schema ) );
	}

	public function test_testing_gemini_before_saving_it_sends_what_would_be_saved(): void {
		$this->request( 'POST', '/settings', array( 'api_key' => self::KEY ) );
		$this->http->respond( 200, FakeHttp::noul_body( 'is_test', 0.97, 'google/gemini-decision-1-20261111' ) );

		$data = $this->request( 'POST', '/settings/test-key', array( 'model' => 'google/gemini-decision-1' ) )->get_data();

		$this->assertTrue( $data['ok'] );
		$body = $this->http->sent_body();
		$this->assertSame( 'google/gemini-decision-1', $body['model'] );
		$this->assertSame( array( 'data_collection' => 'deny' ), $body['provider'], 'No zdr: the model is only saved with it off; data collection stays denied.' );
		$this->assertTrue( $this->request( 'GET', '/settings' )->get_data()['privacy']['openrouter_zdr'], 'A test saves nothing.' );
	}

	public function test_key_test_with_a_wrong_key_gives_a_clear_message(): void {
		$this->http->respond( 401, '{"error":{"code":401,"message":"User not found."}}' );

		$response = $this->request( 'POST', '/settings/test-key', array( 'api_key' => 'sk-or-v1-wrong-key-2222222222' ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $data['ok'] );
		$this->assertSame( 'authentication', $data['error']['code'] );
		$this->assertSame( 401, $data['error']['upstream_status'] );
		$this->assertStringContainsString( 'OpenRouter rejected this API key', $data['error']['message'] );
		$this->assertFalse( get_option( ApiKeyStore::OPTION ), 'A tested key is not saved.' );
		$this->assert_no_key( $response, 'sk-or-v1-wrong-key-2222222222' );
	}

	public function test_key_test_without_any_key(): void {
		$data = $this->request( 'POST', '/settings/test-key' )->get_data();

		$this->assertFalse( $data['ok'] );
		$this->assertSame( 'not_configured', $data['error']['code'] );
		$this->assertCount( 0, $this->http->requests );
	}

	public function test_an_undecryptable_key_is_reported(): void {
		$this->request( 'POST', '/settings', array( 'api_key' => self::KEY ) );
		add_filter( 'salt', array( $this, 'rotated_salt' ) );

		$key = $this->request( 'GET', '/settings' )->get_data()['key'];
		$this->assertSame( 'undecryptable', $key['status'] );
		$this->assertFalse( $key['has_key'] );

		$data = $this->request( 'POST', '/settings/test-key' )->get_data();
		$this->assertSame( 'key_unreadable', $data['error']['code'] );

		set_current_screen( 'dashboard' );
		ob_start();
		Plugin::instance()->container()->get( \SortCapy\Admin\Notices::class )->undecryptable_key();
		$notices = (string) ob_get_clean();
		$this->assertStringContainsString( 'cannot decrypt its saved API key', $notices );
		$this->assertStringContainsString( 'page=sortcapy-settings', $notices );

		remove_filter( 'salt', array( $this, 'rotated_salt' ) );
	}

	public function rotated_salt(): string {
		return 'rotated-salt-after-a-security-incident';
	}

	public function test_settings_response_matches_its_schema(): void {
		$this->request( 'POST', '/settings', array( 'api_key' => self::KEY ) );

		$schema = $this->server->dispatch( new WP_REST_Request( 'OPTIONS', '/sortcapy/v1/settings' ) )->get_data()['schema'];
		$data   = $this->request( 'GET', '/settings' )->get_data();

		$this->assertSame( 'sortcapy-settings', $schema['title'] );
		$this->assertEqualsCanonicalizing( array_keys( $schema['properties'] ), array_keys( $data ) );
		$this->assertTrue( rest_validate_value_from_schema( $data, $schema ) );
	}
}
