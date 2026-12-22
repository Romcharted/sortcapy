<?php
/**
 * Bulk processing on several sites: estimated and started in each site's own
 * queue, followed and stopped from the network, data kept per site.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration\Multisite;

use SortCapy\Db\JobRepository;
use SortCapy\Installer;
use SortCapy\Jev\ProviderId;
use SortCapy\Jobs\BulkJobs;
use SortCapy\Jobs\BulkRunner;
use SortCapy\Jobs\BulkScheduler;
use SortCapy\Jobs\Job;
use SortCapy\Multisite\NetworkBulk;
use SortCapy\Multisite\NetworkRuns;
use SortCapy\Multisite\SiteRun;
use SortCapy\Plugin;
use SortCapy\Settings\NetworkKeyStore;
use SortCapy\Settings\NetworkSettings;
use SortCapy\Sources\BulkSelection;
use WP_REST_Request;
use WP_REST_Response;
use Yoast\WPTestUtils\WPIntegration\TestCase;

/**
 * Runs on a multisite network only (phpunit-integration-multisite.xml.dist).
 */
final class NetworkBulkTest extends TestCase {

	private const NETWORK_KEY = 'sk-or-v1-network-bulk-test-key-0000000';

	private const TEXT = 'Thanks, this guide helped me fix my bike';

	private int $shop = 0;

	private int $blog = 0;

	private int $super = 0;

	/**
	 * Requests sent through WordPress' HTTP API.
	 *
	 * @var list<string>
	 */
	private array $urls = array();

	public function set_up(): void {
		parent::set_up();
		Plugin::instance()->container()->reset_all_resolved();
		delete_site_option( NetworkRuns::OPTION );
		delete_site_transient( NetworkBulk::KICKS );
		$this->get( NetworkKeyStore::class )->save( ProviderId::OpenRouter, self::NETWORK_KEY );
		$this->get( NetworkSettings::class )->update( ProviderId::OpenRouter );

		$this->urls = array();
		add_filter( 'pre_http_request', array( $this, 'answer' ), 10, 3 );

		$this->shop = $this->site( 'Shop', 3 );
		$this->blog = $this->site( 'Blog', 2 );

		$this->super = self::factory()->user->create();
		grant_super_admin( $this->super );
		wp_set_current_user( $this->super );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'answer' ), 10 );
		delete_site_option( NetworkKeyStore::OPTION );
		delete_site_option( NetworkSettings::OPTION );
		delete_site_option( NetworkRuns::OPTION );
		delete_site_transient( NetworkBulk::KICKS );
		Plugin::instance()->container()->reset_all_resolved();
		parent::tear_down();
	}

	/**
	 * Answers every request: the provider says "ham", wp-cron.php says nothing.
	 *
	 * @param mixed                $preempt Preempted response.
	 * @param array<string, mixed> $args    Request arguments.
	 * @param string               $url     URL.
	 * @return array<string, mixed>
	 */
	public function answer( $preempt, $args, $url ): array {
		$this->urls[] = $url;
		$body         = str_contains( $url, 'wp-cron.php' ) ? '' : (string) wp_json_encode(
			array(
				'id'      => 'gen-network-test',
				'model'   => 'typesafe/jev-1.14-20261014',
				'answers' => array(
					'category' => array(
						'type'          => 'choice',
						'choice'        => 'ham',
						'confidence'    => 0.95,
						'probabilities' => array( 'ham' => 0.95 ),
					),
				),
				'usage'   => array(
					'input_tokens'  => 300,
					'output_tokens' => 20,
					'cost'          => 0.00001,
				),
			)
		);
		return array(
			'headers'  => array(),
			'body'     => $body,
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	public function test_each_site_estimates_and_starts_in_its_own_queue_and_keeps_its_data(): void {
		$response = $this->request( 'POST', '/sortcapy/v1/network/bulk/runs', $this->selection() );

		$this->assertSame( 201, $response->get_status() );
		$run = $response->get_data();
		$this->assertSame( 'estimating', $run['state'] );
		foreach ( array( $this->shop, $this->blog ) as $site ) {
			$this->on_site(
				$site,
				function () use ( $run ): void {
					$this->assertTrue( as_has_scheduled_action( SiteRun::ESTIMATE_HOOK, array( $run['id'] ), BulkScheduler::GROUP ), 'The estimate waits in the site\'s own queue.' );
				}
			);
		}
		$this->assertFalse( as_has_scheduled_action( SiteRun::ESTIMATE_HOOK, array( $run['id'] ), BulkScheduler::GROUP ), 'Nothing is queued on the main site.' );
		$this->assertContains( get_site_url( $this->shop, 'wp-cron.php' ), $this->urls, 'The site\'s queue is woken.' );
		$this->assertContains( get_site_url( $this->blog, 'wp-cron.php' ), $this->urls );

		$this->run_queue( $this->shop, SiteRun::ESTIMATE_HOOK, $run['id'] );
		$this->assertSame( 'estimating', $this->describe( $run['id'] )['state'], 'One site is still estimating.' );
		$this->run_queue( $this->blog, SiteRun::ESTIMATE_HOOK, $run['id'] );

		$run = $this->describe( $run['id'] );
		$this->assertSame( 'ready', $run['state'] );
		$this->assertSame( 2, $run['startable'] );
		$this->assertSame( 5, $run['totals']['count'] );
		$this->assertGreaterThan( 0, $run['totals']['high_nanos'] );

		$started = $this->request( 'POST', '/sortcapy/v1/network/bulk/runs/' . $run['id'] . '/start' );
		$this->assertSame( 200, $started->get_status() );
		$this->assertSame( 'running', $started->get_data()['state'] );

		$this->run_queue( $this->shop, SiteRun::START_HOOK, $run['id'] );
		$this->run_queue( $this->blog, SiteRun::START_HOOK, $run['id'] );

		$shop_job = $this->on_site(
			$this->shop,
			function (): Job {
				$part = SiteRun::read();
				$this->assertNotNull( $part );
				$job = $this->get( JobRepository::class )->get( $part['job_id'] );
				$this->assertNotNull( $job, 'The job lives in the site\'s own table.' );
				$this->assertSame( $this->super, $job->user_id );
				$this->assertSame( 3, $job->total );
				$this->assertTrue( $this->get( BulkJobs::class )->describe( $job )['from_network'] );

				for ( $i = 0; $i < 10 && Job::RUNNING === $job->status; ++$i ) {
					$job = $this->get( BulkRunner::class )->run( $job->id, BulkRunner::SCHEDULER_BUDGET );
					$this->assertNotNull( $job );
				}
				$this->assertSame( Job::DONE, $job->status );
				$this->assertSame( 3, $this->count_decisions() );
				return $job;
			}
		);
		$this->assertSame( 0, $this->count_decisions(), 'The main site stores no decision of another site.' );
		$this->on_site( $this->blog, fn () => $this->assertSame( 0, $this->count_decisions() ) );

		$run  = $this->describe( $run['id'] );
		$rows = array_column( $run['sites'], null, 'id' );
		$this->assertSame( 'done', $rows[ $this->shop ]['job']['status'] );
		$this->assertSame( 3, $rows[ $this->shop ]['job']['handled'] );
		$this->assertSame( 'running', $rows[ $this->blog ]['job']['status'] );
		$this->assertSame( 'running', $run['state'] );
		$this->assertSame( 'running', $this->get( NetworkBulk::class )->history()[0]['state'], 'The list shows the state of the run, not "stopped".' );
		$this->assertSame( $shop_job->spent_nanos, $run['totals']['spent_nanos'] );

		// The run itself holds identifiers and settings only.
		$stored = get_site_option( NetworkRuns::OPTION );
		$this->assertStringNotContainsString( self::TEXT, (string) wp_json_encode( $stored ) );
		$this->assertSame(
			array( 'id', 'source', 'selection', 'per_request', 'sites', 'user_id', 'state', 'created_at', 'started_at', 'finished_at' ),
			array_keys( $stored['runs'][0] )
		);
		$this->assertSame( array( 'status', 'after', 'before', 'unclassified' ), array_keys( $stored['runs'][0]['selection'] ) );
	}

	public function test_pause_resume_and_stop_reach_every_site_at_once(): void {
		$id = $this->started_run();

		$paused = $this->request( 'POST', "/sortcapy/v1/network/bulk/runs/{$id}/pause" )->get_data();
		$this->assertSame( 'paused', $paused['state'] );
		foreach ( $paused['sites'] as $row ) {
			$this->assertSame( Job::PAUSED, $row['job']['status'] );
		}

		$resumed = $this->request( 'POST', "/sortcapy/v1/network/bulk/runs/{$id}/resume" )->get_data();
		$this->assertSame( 'running', $resumed['state'] );
		$this->on_site(
			$this->shop,
			function (): void {
				$job_id = SiteRun::read()['job_id'] ?? 0;
				$this->assertTrue( as_has_scheduled_action( BulkScheduler::HOOK, array( $job_id ), BulkScheduler::GROUP ), 'Resuming queues the next batch on the site.' );
			}
		);

		$stopped = $this->request( 'POST', "/sortcapy/v1/network/bulk/runs/{$id}/cancel" )->get_data();
		$this->assertSame( 'cancelled', $stopped['state'] );
		foreach ( $stopped['sites'] as $row ) {
			$this->assertSame( Job::CANCELLED, $row['job']['status'] );
		}
		$this->on_site(
			$this->blog,
			function (): void {
				$job_id = SiteRun::read()['job_id'] ?? 0;
				$this->assertFalse( as_has_scheduled_action( BulkScheduler::HOOK, array( $job_id ), BulkScheduler::GROUP ) );
			}
		);
	}

	public function test_a_pause_before_the_sites_start_their_jobs_holds_them(): void {
		$id = $this->request( 'POST', '/sortcapy/v1/network/bulk/runs', $this->selection() )->get_data()['id'];
		foreach ( array( $this->shop, $this->blog ) as $site ) {
			$this->run_queue( $site, SiteRun::ESTIMATE_HOOK, $id );
		}
		$this->request( 'POST', "/sortcapy/v1/network/bulk/runs/{$id}/start" );

		$paused = $this->request( 'POST', "/sortcapy/v1/network/bulk/runs/{$id}/pause" )->get_data();
		$this->assertSame( 'paused', $paused['state'], 'Sites still starting count as paused.' );
		foreach ( $paused['sites'] as $row ) {
			$this->assertSame( SiteRun::STARTING, $row['state'] );
		}

		foreach ( array( $this->shop, $this->blog ) as $site ) {
			$this->run_queue( $site, SiteRun::START_HOOK, $id );
		}
		$started = $this->describe( $id );
		$this->assertSame( 'paused', $started['state'] );
		foreach ( $started['sites'] as $row ) {
			$this->assertSame( Job::PAUSED, $row['job']['status'], 'A site that starts after the pause starts paused.' );
		}
		$this->on_site(
			$this->shop,
			function (): void {
				$job_id = SiteRun::read()['job_id'] ?? 0;
				$this->assertFalse( as_has_scheduled_action( BulkScheduler::HOOK, array( $job_id ), BulkScheduler::GROUP ), 'No batch is queued while paused.' );
			}
		);

		$resumed = $this->request( 'POST', "/sortcapy/v1/network/bulk/runs/{$id}/resume" )->get_data();
		$this->assertSame( 'running', $resumed['state'] );
		foreach ( $resumed['sites'] as $row ) {
			$this->assertSame( Job::RUNNING, $row['job']['status'] );
		}
	}

	public function test_a_site_says_when_it_cannot_take_part(): void {
		// The blog already runs a job for comments; the quiet site has no SortCapy.
		$this->on_site(
			$this->blog,
			function (): void {
				$bulk   = $this->get( BulkJobs::class );
				$source = $bulk->source( 'comments' );
				$this->assertNotNull( $source );
				$bulk->start( $source, BulkSelection::from_array( array(), $source->bulk_statuses() ), null, $this->super );
			}
		);
		$quiet = self::factory()->blog->create( array( 'title' => 'Quiet' ) );

		$run = $this->request( 'POST', '/sortcapy/v1/network/bulk/runs', $this->selection( array( $this->blog, $quiet ) ) )->get_data();
		$this->run_queue( $this->blog, SiteRun::ESTIMATE_HOOK, $run['id'] );

		$described = $this->describe( $run['id'] );
		$rows      = array_column( $described['sites'], null, 'id' );
		$this->assertSame( SiteRun::BUSY, $rows[ $this->blog ]['state'] );
		$this->assertSame( SiteRun::UNAVAILABLE, $rows[ $quiet ]['state'], 'SortCapy is not set up there: nothing was queued.' );
		$this->assertSame( 'ready', $described['state'] );
		$this->assertSame( 0, $described['startable'] );

		$refused = $this->request( 'POST', '/sortcapy/v1/network/bulk/runs/' . $run['id'] . '/start' );
		$this->assertSame( 400, $refused->get_status() );
		$this->assertSame( 'sortcapy_nothing_to_start', $refused->get_data()['code'] );
	}

	public function test_a_new_run_waits_for_a_started_one_and_replaces_one_never_started(): void {
		$first  = $this->request( 'POST', '/sortcapy/v1/network/bulk/runs', $this->selection() )->get_data();
		$second = $this->request( 'POST', '/sortcapy/v1/network/bulk/runs', $this->selection() );
		$this->assertSame( 201, $second->get_status() );
		$this->assertSame( 'cancelled', $this->describe( $first['id'] )['state'], 'An estimate never started is replaced.' );
		$this->on_site(
			$this->shop,
			function () use ( $first ): void {
				$this->assertFalse( as_has_scheduled_action( SiteRun::ESTIMATE_HOOK, array( $first['id'] ), BulkScheduler::GROUP ) );
			}
		);

		$this->started_run();
		$third = $this->request( 'POST', '/sortcapy/v1/network/bulk/runs', $this->selection() );
		$this->assertSame( 409, $third->get_status() );
	}

	public function test_the_queues_are_woken_at_most_once_a_minute(): void {
		$id         = $this->request( 'POST', '/sortcapy/v1/network/bulk/runs', $this->selection() )->get_data()['id'];
		$this->urls = array();

		$this->request( 'POST', "/sortcapy/v1/network/bulk/runs/{$id}/tick" );
		$this->request( 'POST', "/sortcapy/v1/network/bulk/runs/{$id}/tick" );
		$this->assertSame( array(), $this->urls, 'Woken when the run was created, less than a minute ago.' );

		set_site_transient(
			NetworkBulk::KICKS,
			array(
				$this->shop => time() - 61,
				$this->blog => time() - 30,
			),
			HOUR_IN_SECONDS
		);
		$this->request( 'POST', "/sortcapy/v1/network/bulk/runs/{$id}/tick" );
		$this->assertSame( array( get_site_url( $this->shop, 'wp-cron.php' ) ), $this->urls );
	}

	public function test_network_bulk_is_for_super_admins_only(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		add_user_to_blog( $this->shop, $admin, 'administrator' );
		wp_set_current_user( $admin );

		$this->assertSame( 403, $this->request( 'GET', '/sortcapy/v1/network/bulk' )->get_status() );
		$this->assertSame( 403, $this->request( 'POST', '/sortcapy/v1/network/bulk/runs', $this->selection() )->get_status() );
		$this->assertSame( array(), get_site_option( NetworkRuns::OPTION, array() ) );
	}

	public function test_sites_of_another_network_or_too_many_sites_are_refused(): void {
		$this->assertSame( 400, $this->request( 'POST', '/sortcapy/v1/network/bulk/runs', $this->selection( array( 999999 ) ) )->get_status() );
		$this->assertSame( 400, $this->request( 'POST', '/sortcapy/v1/network/bulk/runs', $this->selection( range( 1, NetworkBulk::MAX_SITES + 1 ) ) )->get_status() );
	}

	/**
	 * A run started on both sites.
	 */
	private function started_run(): int {
		$id = $this->request( 'POST', '/sortcapy/v1/network/bulk/runs', $this->selection() )->get_data()['id'];
		foreach ( array( $this->shop, $this->blog ) as $site ) {
			$this->run_queue( $site, SiteRun::ESTIMATE_HOOK, $id );
		}
		$this->request( 'POST', "/sortcapy/v1/network/bulk/runs/{$id}/start" );
		foreach ( array( $this->shop, $this->blog ) as $site ) {
			$this->run_queue( $site, SiteRun::START_HOOK, $id );
		}
		return $id;
	}

	/**
	 * The body of POST /network/bulk/runs.
	 *
	 * @param list<int>|null $sites Sites (the shop and the blog by default).
	 * @return array<string, mixed>
	 */
	private function selection( ?array $sites = null ): array {
		return array(
			'source'      => 'comments',
			'status'      => 'pending',
			'per_request' => 1,
			'sites'       => $sites ?? array( $this->shop, $this->blog ),
		);
	}

	/**
	 * What a site's queue does with the action: run it in that site.
	 *
	 * @param int    $site Site.
	 * @param string $hook Action.
	 * @param int    $run  Run identifier.
	 */
	private function run_queue( int $site, string $hook, int $run ): void {
		$this->on_site(
			$site,
			function () use ( $hook, $run ): void {
				Plugin::instance()->container()->reset_all_resolved();
				$this->assertTrue( as_has_scheduled_action( $hook, array( $run ), BulkScheduler::GROUP ) );
				as_unschedule_all_actions( $hook, array( $run ), BulkScheduler::GROUP );
				do_action( $hook, $run );
			}
		);
	}

	/**
	 * The run as the network screen reads it.
	 *
	 * @param int $id Run identifier.
	 * @return array<string, mixed>
	 */
	private function describe( int $id ): array {
		$response = $this->request( 'GET', "/sortcapy/v1/network/bulk/runs/{$id}" );
		$this->assertSame( 200, $response->get_status() );
		return $response->get_data();
	}

	/**
	 * A site with SortCapy active and pending comments.
	 *
	 * @param string $title    Site title.
	 * @param int    $comments Pending comments.
	 */
	private function site( string $title, int $comments ): int {
		$site = self::factory()->blog->create( array( 'title' => $title ) );
		$this->on_site(
			$site,
			function () use ( $comments ): void {
				( new \ActionScheduler_StoreSchema() )->register_tables( true );
				( new \ActionScheduler_LoggerSchema() )->register_tables( true );
				$this->get( Installer::class )->install();
				update_option( 'active_plugins', array( plugin_basename( SORTCAPY_FILE ) ) );
				$post = self::factory()->post->create();
				for ( $i = 0; $i < $comments; ++$i ) {
					self::factory()->comment->create(
						array(
							'comment_post_ID'  => $post,
							'comment_approved' => '0',
							'comment_content'  => self::TEXT . ' #' . $i,
						)
					);
				}
			}
		);
		return $site;
	}

	private function count_decisions(): int {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}sortcapy_decisions" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A check in the plugin's own table.
	}

	/**
	 * A REST request.
	 *
	 * @param string               $method Method.
	 * @param string               $route  Route.
	 * @param array<string, mixed> $params Parameters.
	 */
	private function request( string $method, string $route, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		foreach ( $params as $name => $value ) {
			$request->set_param( $name, $value );
		}
		return rest_do_request( $request );
	}

	/**
	 * A fresh service, built for the current (switched) site.
	 *
	 * @template T of object
	 * @param class-string<T> $id Service.
	 * @return T
	 */
	private function get( string $id ): object {
		Plugin::instance()->container()->reset_all_resolved();
		return Plugin::instance()->container()->get( $id );
	}

	/**
	 * Runs a callback on another site and returns its result.
	 *
	 * @template R
	 * @param int             $site     Site identifier.
	 * @param callable(): R   $callback Work.
	 * @return R
	 */
	private function on_site( int $site, callable $callback ): mixed {
		switch_to_blog( $site );
		try {
			return $callback();
		} finally {
			restore_current_blog();
		}
	}
}
