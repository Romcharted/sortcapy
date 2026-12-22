<?php
/**
 * REST routes of bulk jobs and of the unit price.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Jobs\BulkScheduler;
use SortCapy\Tests\Integration\Support\FakeHttp;
use SortCapy\Tests\Integration\Support\SourceTestCase;
use WP_REST_Request;
use WP_REST_Response;

require_once __DIR__ . '/Support/SourceTestCase.php';

final class JobsRouteTest extends SourceTestCase {

	public function set_up(): void {
		parent::set_up();
		get_role( 'administrator' )->add_cap( 'manage_sortcapy' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		wp_get_current_user()->get_role_caps();
		for ( $i = 0; $i < 3; ++$i ) {
			self::factory()->comment->create(
				array(
					'comment_post_ID'  => $this->post_id,
					'comment_approved' => '0',
					'comment_content'  => 'Is there a French version? #' . $i,
				)
			);
		}
		$this->http->respond_with( fn () => FakeHttp::response( 200, FakeHttp::choice_body( 'ham', 0.95 ) ) );
	}

	public function tear_down(): void {
		as_unschedule_all_actions( '', array(), BulkScheduler::GROUP );
		parent::tear_down();
	}

	/**
	 * @param array<string, mixed> $body Parameters.
	 */
	private function request( string $method, string $path, array $body = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/sortcapy/v1' . $path );
		foreach ( $body as $name => $value ) {
			$request->set_param( $name, $value );
		}
		return rest_do_request( $request );
	}

	public function test_only_managers_reach_the_routes(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->request( 'GET', '/jobs' )->get_status() );
		$this->assertSame( 403, $this->request( 'POST', '/jobs/estimate', array( 'source' => 'comments' ) )->get_status() );
		$this->assertSame( 403, $this->request( 'POST', '/jobs/1/tick' )->get_status() );
	}

	public function test_the_list_offers_the_sources_and_their_statuses(): void {
		$data = $this->request( 'GET', '/jobs' )->get_data();

		$this->assertSame( array(), $data['jobs'] );
		$this->assertTrue( $data['has_key'] );
		$this->assertEqualsWithDelta( 0.042, $data['price'], 1e-9 );
		$ids = array_column( $data['sources'], 'id' );
		$this->assertContains( 'comments', $ids );
		$this->assertContains( 'posts', $ids );
		$this->assertContains( 'registrations', $ids );
		$this->assertNotContains( 'reviews', $ids, 'WooCommerce is not active on the test site.' );
		$comments = $data['sources'][ array_search( 'comments', $ids, true ) ];
		$this->assertSame( array( 'pending', 'approved', 'all' ), array_column( $comments['statuses'], 'value' ) );
	}

	public function test_estimate_start_tick_pause_resume_and_cancel(): void {
		$estimate = $this->request( 'POST', '/jobs/estimate', array( 'source' => 'comments' ) );
		$this->assertSame( 200, $estimate->get_status() );
		$data = $estimate->get_data();
		$this->assertSame( 3, $data['count'] );
		$this->assertSame( 3, $data['sample_size'] );
		$this->assertSame( 0.25, $data['margin'] );
		// 3 × 310 tokens × $0.042/M = 39 060 nanodollars, ±25 %.
		$this->assertSame( array( 29295, 48825 ), array( $data['low_nanos'], $data['high_nanos'] ) );

		$created = $this->request(
			'POST',
			'/jobs',
			array(
				'source'   => 'comments',
				'estimate' => array(
					'low_nanos'  => $data['low_nanos'],
					'high_nanos' => $data['high_nanos'],
				),
			)
		);
		$this->assertSame( 201, $created->get_status() );
		$job = $created->get_data();
		$this->assertSame( 'running', $job['status'] );
		$this->assertSame( 3, $job['total'] );
		$this->assertSame(
			array(
				'low_nanos'  => 29295,
				'high_nanos' => 48825,
			),
			$job['estimate']
		);
		$this->assertSame( 409, $this->request( 'POST', '/jobs', array( 'source' => 'comments' ) )->get_status(), 'One active job per source.' );

		$paused = $this->request( 'POST', '/jobs/' . $job['id'] . '/pause' )->get_data();
		$this->assertSame( 'paused', $paused['status'] );
		$this->assertSame( 0, $this->request( 'POST', '/jobs/' . $job['id'] . '/tick' )->get_data()['handled'], 'A paused job does not move.' );
		$this->assertSame( 'running', $this->request( 'POST', '/jobs/' . $job['id'] . '/resume' )->get_data()['status'] );

		$ticked = $this->request( 'POST', '/jobs/' . $job['id'] . '/tick' )->get_data();
		$this->assertSame( 'done', $ticked['status'] );
		$this->assertSame( 3, $ticked['processed'] );
		$this->assertSame( 3 * 13020, $ticked['spent_nanos'] );
		$this->assertNull( $ticked['eta_seconds'] );
		$this->assertSame( 409, $this->request( 'POST', '/jobs/' . $job['id'] . '/cancel' )->get_status(), 'A finished job cannot be cancelled.' );

		$this->assertSame( $job['id'], $this->request( 'GET', '/jobs/' . $job['id'] )->get_data()['id'] );
		$this->assertSame( 404, $this->request( 'GET', '/jobs/999999' )->get_status() );
		$this->assertCount( 1, $this->request( 'GET', '/jobs' )->get_data()['jobs'] );
	}

	public function test_invalid_selections_are_refused(): void {
		$this->assertSame( 400, $this->request( 'POST', '/jobs/estimate', array( 'source' => 'reviews' ) )->get_status() );
		$this->assertSame(
			400,
			$this->request(
				'POST',
				'/jobs/estimate',
				array(
					'source' => 'comments',
					'after'  => '06/11/2026',
				)
			)->get_status()
		);
		$this->assertSame(
			400,
			$this->request(
				'POST',
				'/jobs',
				array(
					'source' => 'comments',
					'status' => 'approved',
				)
			)->get_status(),
			'Nothing approved to classify.'
		);
	}

	public function test_an_estimate_without_a_key_explains_what_to_do(): void {
		$this->container_get( \SortCapy\Settings\ApiKeyStore::class )->delete( \SortCapy\Jev\ProviderId::OpenRouter );
		$this->assertFalse( $this->request( 'GET', '/jobs' )->get_data()['has_key'], 'The page asks for a key instead of showing the form.' );
		$response = $this->request( 'POST', '/jobs/estimate', array( 'source' => 'comments' ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'sortcapy_estimate_failed', $response->get_data()['code'] );
		$this->assertCount( 0, $this->http->requests );
	}

	public function test_the_unit_price_is_a_setting(): void {
		$saved = $this->request( 'POST', '/settings', array( 'price' => 0.05 ) );
		$this->assertSame( 200, $saved->get_status() );
		$this->assertEqualsWithDelta( 0.05, $saved->get_data()['price'], 1e-9 );
		$this->assertSame( 400, $this->request( 'POST', '/settings', array( 'price' => 500 ) )->get_status() );

		$data = $this->request( 'POST', '/jobs/estimate', array( 'source' => 'comments' ) )->get_data();
		// 3 × 310 tokens × $0.05/M = 46 500 nanodollars, ±25 %.
		$this->assertSame( array( 34875, 58125 ), array( $data['low_nanos'], $data['high_nanos'] ) );
	}
}
