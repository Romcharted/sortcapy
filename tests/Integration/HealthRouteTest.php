<?php
/**
 * GET /sortcapy/v1/health.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Capabilities;
use SortCapy\Plugin;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use Yoast\WPTestUtils\WPIntegration\TestCase;

/**
 * @covers \SortCapy\Rest\HealthController
 */
final class HealthRouteTest extends TestCase {

	private const ROUTE = '/sortcapy/v1/health';

	private WP_REST_Server $server;

	public function set_up(): void {
		parent::set_up();

		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		$this->server   = $wp_rest_server;
		do_action( 'rest_api_init', $this->server );

		Plugin::instance()->activate();
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		( new Capabilities() )->remove_from_all_roles();
		parent::tear_down();
	}

	private function get(): WP_REST_Response {
		return $this->server->dispatch( new WP_REST_Request( 'GET', self::ROUTE ) );
	}

	public function test_route_is_registered(): void {
		$this->assertArrayHasKey( self::ROUTE, $this->server->get_routes() );
	}

	public function test_anonymous_request_is_refused_with_401(): void {
		wp_set_current_user( 0 );

		$response = $this->get();

		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 'rest_forbidden', $response->get_data()['code'] );
	}

	public function test_user_without_capability_is_refused_with_403(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( 403, $this->get()->get_status() );
	}

	public function test_administrator_without_capability_is_refused(): void {
		( new Capabilities() )->remove_from_all_roles();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertSame( 403, $this->get()->get_status() );
	}

	public function test_user_with_capability_gets_the_report(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$response = $this->get();
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( SORTCAPY_VERSION, $data['plugin_version'] );
		$this->assertSame( SORTCAPY_API_VERSION, $data['api_version'] );
		$this->assertSame( get_bloginfo( 'version' ), $data['wordpress_version'] );
		$this->assertSame( PHP_VERSION, $data['php_version'] );
		$this->assertSame(
			array(
				'wordpress' => '6.9',
				'php'       => '8.1',
			),
			$data['requirements']
		);
		$this->assertTrue( $data['action_scheduler']['ready'] );
		$this->assertMatchesRegularExpression( '/^\d+\.\d+\.\d+$/', $data['action_scheduler']['version'] );
		// WooCommerce may bundle the same version: the first copy registered then serves both.
		$this->assertContains( $data['action_scheduler']['source'], array( 'sortcapy', 'woocommerce' ) );
		$this->assertGreaterThanOrEqual( 1, $data['action_scheduler']['copies'] );
	}

	public function test_response_matches_the_published_schema(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$schema = $this->server->dispatch( new WP_REST_Request( 'OPTIONS', self::ROUTE ) )->get_data()['schema'];
		$data   = $this->get()->get_data();

		$this->assertSame( 'sortcapy-health', $schema['title'] );
		$this->assertEqualsCanonicalizing( array_keys( $schema['properties'] ), array_keys( $data ) );
		$this->assertTrue( rest_validate_value_from_schema( $data, $schema ) );
		$this->assertEqualsCanonicalizing(
			array_keys( $schema['properties']['action_scheduler']['properties'] ),
			array_keys( $data['action_scheduler'] )
		);
	}
}
