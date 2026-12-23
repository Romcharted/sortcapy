<?php
/**
 * Demo mode, data settings and the setup assistant routes.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Admin\Onboarding;
use SortCapy\Capabilities;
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
 * @covers \SortCapy\Rest\OnboardingController
 * @covers \SortCapy\Rest\DemoGuard
 */
final class DemoOnboardingRouteTest extends TestCase {

	private const KEY = 'sk-or-v1-demo-route-test-key-22222222222';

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
		delete_option( Onboarding::OPTION );
		$this->http = ( new FakeHttp() )->install();
		$this->http->respond_with(
			static function (): array {
				throw new \LogicException( 'No request may leave the site in these tests.' );
			}
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		$this->http->uninstall();
		( new Capabilities() )->remove_from_all_roles();
		parent::tear_down();
	}

	public function test_the_demo_mode_turns_on_without_a_key_and_guards_writes(): void {
		$response = $this->request( 'POST', '/settings', array( 'demo' => true ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['demo'] );

		$review = $this->request(
			'POST',
			'/review',
			array(
				'action' => 'confirm',
				'ids'    => array( 1 ),
			)
		);
		$this->assertSame( 409, $review->get_status() );
		$this->assertSame( 'sortcapy_demo_mode', $review->as_error()->get_error_code() );

		$job = $this->request( 'POST', '/jobs', array( 'source' => 'comments' ) );
		$this->assertSame( 409, $job->get_status() );
		$this->assertSame( 409, $this->request( 'POST', '/jobs/1/cancel' )->get_status() );
	}

	public function test_the_demo_mode_is_refused_with_a_key_and_left_when_one_is_saved(): void {
		$this->request( 'POST', '/settings', array( 'demo' => true ) );
		$saved = $this->request( 'POST', '/settings', array( 'api_key' => self::KEY ) );
		$this->assertSame( 200, $saved->get_status() );
		$this->assertFalse( $saved->get_data()['demo'], 'Saving a key leaves the demo.' );
		$this->assertFalse( $saved->get_data()['demo_available'] );

		$refused = $this->request( 'POST', '/settings', array( 'demo' => true ) );
		$this->assertSame( 409, $refused->get_status() );
		$this->assertSame( 'sortcapy_demo_refused', $refused->as_error()->get_error_code() );

		// Even a stale option cannot turn it back on while the key exists.
		$stored         = get_option( Settings::OPTION );
		$stored['demo'] = true;
		update_option( Settings::OPTION, $stored );
		$this->assertFalse( Plugin::instance()->container()->get( Settings::class )->demo() );
	}

	public function test_a_key_and_the_demo_together_are_refused(): void {
		$response = $this->request(
			'POST',
			'/settings',
			array(
				'demo'    => true,
				'api_key' => self::KEY,
			)
		);
		$this->assertSame( 409, $response->get_status() );
		$this->assertFalse( Plugin::instance()->container()->get( ApiKeyStore::class )->any() );
	}

	public function test_retention_and_uninstall_settings(): void {
		$data = $this->request( 'GET', '/settings' )->get_data();
		$this->assertSame(
			array(
				'raw_days'      => 15,
				'decision_days' => 90,
				'feedback_days' => 0,
			),
			$data['retention']
		);
		$this->assertTrue( $data['erase_on_uninstall'] );

		$data = $this->request(
			'POST',
			'/settings',
			array(
				'retention'          => array( 'decision_days' => 30 ),
				'erase_on_uninstall' => false,
			)
		)->get_data();
		$this->assertSame( 30, $data['retention']['decision_days'] );
		$this->assertSame( 15, $data['retention']['raw_days'] );
		$this->assertFalse( $data['erase_on_uninstall'] );

		$this->assertSame( 400, $this->request( 'POST', '/settings', array( 'retention' => array( 'raw_days' => 0 ) ) )->get_status() );
	}

	public function test_the_assistant_state(): void {
		$this->assertSame(
			array(
				'status' => 'pending',
				'needed' => true,
			),
			$this->request( 'GET', '/onboarding' )->get_data()
		);
		$done = $this->request( 'POST', '/onboarding', array( 'status' => 'done' ) )->get_data();
		$this->assertSame( 'done', $done['status'] );
		$this->assertFalse( $done['needed'] );
		$this->assertSame( 400, $this->request( 'POST', '/onboarding', array( 'status' => 'nope' ) )->get_status() );
	}

	public function test_the_assistant_turns_on_what_was_chosen(): void {
		$enabled = fn (): array => array_keys( array_filter( array_column( $this->request( 'GET', '/sources' )->get_data()['sources'], 'enabled', 'id' ) ) );
		$this->request( 'POST', '/sources/registrations', array( 'enabled' => true ) );

		$this->request( 'POST', '/onboarding', array( 'status' => 'skipped' ) );
		$this->assertSame( array( 'registrations' ), $enabled(), 'Nothing changes without a list.' );

		$done = $this->request(
			'POST',
			'/onboarding',
			array(
				'status'  => 'done',
				'sources' => array( 'comments', 'unknown' ),
			)
		);
		$this->assertSame( 200, $done->get_status() );
		$this->assertSame( array( 'comments' ), $enabled() );
	}

	public function test_the_estimate_describes_the_site_without_calling_a_provider(): void {
		$post = self::factory()->post->create();
		self::factory()->comment->create_many( 4, array( 'comment_post_ID' => $post ) );
		self::factory()->comment->create(
			array(
				'comment_post_ID'  => $post,
				'comment_date'     => gmdate( 'Y-m-d H:i:s', time() - 60 * DAY_IN_SECONDS ),
				'comment_approved' => '0',
			)
		);
		$this->request( 'POST', '/sources/comments', array( 'enabled' => true ) );

		$data = $this->request( 'GET', '/onboarding/estimate' )->get_data();
		$this->assertSame( 30, $data['days'] );
		$sources = array_column( $data['sources'], null, 'id' );
		$this->assertSame( 4, $sources['comments']['count'] );
		$this->assertSame( 1, $sources['comments']['waiting'], 'Whatever its age.' );
		$this->assertSame( 'comments', $sources['comments']['group'] );
		$this->assertTrue( $sources['comments']['enabled'] );
		$this->assertFalse( $sources['registrations']['enabled'] );
		// 350 tokens at $0.042 per million, plus half.
		$this->assertSame( 22050, $data['item_nanos'] );
	}

	public function test_the_assistant_routes_need_the_capability(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->request( 'GET', '/onboarding' )->get_status() );
		$this->assertSame( 403, $this->request( 'GET', '/onboarding/estimate' )->get_status() );
	}

	/**
	 * @param array<string, mixed> $params Body parameters.
	 */
	private function request( string $method, string $route, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/sortcapy/v1' . $route );
		if ( array() !== $params ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}
		return $this->server->dispatch( $request );
	}
}
