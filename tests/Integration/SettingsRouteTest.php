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
		$this->assertSame( 'typesafe/jev-1.14', $data['model'] );
		$this->assertFalse( $data['key']['has_key'] );
		$this->assertSame( 'none', $data['key']['source'] );
		$this->assertSame( 'SORTCAPY_OPENROUTER_API_KEY', $data['key']['constant_name'] );
		$this->assertTrue( $data['privacy']['openrouter_zdr'] );
		$this->assertFalse( $data['privacy']['vercel_zero_data_retention'] );
		$this->assertSame( array( 'openrouter', 'typesafe', 'vercel' ), array_column( $data['providers'], 'id' ) );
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
