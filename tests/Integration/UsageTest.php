<?php
/**
 * The anonymous usage statistics.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Admin\Onboarding;
use SortCapy\Capabilities;
use SortCapy\Db\FeedbackRepository;
use SortCapy\Db\Schema;
use SortCapy\Jev\Clock;
use SortCapy\Jev\ProviderId;
use SortCapy\Plugin;
use SortCapy\Settings\ApiKeyStore;
use SortCapy\Tests\Integration\Support\SourceTestCase;
use SortCapy\Usage\UsageReport;
use SortCapy\Usage\UsageSender;
use SortCapy\Usage\UsageStore;
use WP_REST_Request;
use WP_REST_Response;

require_once __DIR__ . '/Support/SourceTestCase.php';

// phpcs:disable WordPress.DB -- Fixtures in the plugin's own tables.

/**
 * Nothing leaves the site without consent, and what leaves tells nothing
 * about the site nor its visitors.
 *
 * @covers \SortCapy\Usage\UsageStore
 * @covers \SortCapy\Usage\UsageReport
 * @covers \SortCapy\Usage\UsageSender
 * @covers \SortCapy\Rest\UsageController
 */
final class UsageTest extends SourceTestCase {

	private const COLLECTION = '00000000-0000-4000-8000-000000000000';

	public function set_up(): void {
		parent::set_up();
		global $wpdb, $wp_rest_server;
		( new Capabilities() )->grant_to_administrators();
		$wp_rest_server = new \WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
		$wpdb->query( 'DELETE FROM ' . Schema::decisions_table() );
		$wpdb->query( 'DELETE FROM ' . Schema::feedback_table() );
		delete_option( UsageStore::OPTION );
		delete_option( Onboarding::OPTION );
		UsageSender::unschedule();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		UsageSender::unschedule();
		parent::tear_down();
	}

	public function test_without_consent_no_request_leaves_the_site(): void {
		$sender = $this->sender();
		$sender->ensure_scheduled();
		$this->assertFalse( $this->planned() );

		// Even if an action was left behind, or run by hand.
		$sender->run();
		$this->assertCount( 0, $this->http->requests );

		// An answer to the question is not a consent.
		$this->store()->save( null, 'friend' );
		$sender->follow_consent();
		$sender->run();
		$this->assertFalse( $this->planned() );
		$this->assertCount( 0, $this->http->requests );
	}

	public function test_with_consent_one_summary_leaves_a_week(): void {
		$this->http->respond( 200, '{}' );
		$this->store()->save( true, 'friend' );
		$sender = $this->sender();
		$sender->follow_consent();

		$first = as_next_scheduled_action( UsageSender::HOOK, array(), Plugin::ACTION_GROUP );
		$this->assertSame( (int) $this->clock->now() + DAY_IN_SECONDS, $first, 'Not on the spot: time to change one\'s mind.' );
		$this->assertCount( 0, $this->http->requests );

		$sender->run();
		$this->assertCount( 1, $this->http->requests );
		$this->assertSame( UsageSender::ENDPOINT, $this->http->requests[0]['url'] );
		$this->assertSame( $sender->payload(), $this->http->sent_body(), 'What is sent is what the page shows.' );
		$this->assertSame( (int) $this->clock->now() + WEEK_IN_SECONDS, as_next_scheduled_action( UsageSender::HOOK, array(), Plugin::ACTION_GROUP ) );

		// Refusing stops everything at once.
		$this->store()->save( false, null );
		$sender->follow_consent();
		$this->assertFalse( $this->planned() );
		$sender->run();
		$this->assertCount( 1, $this->http->requests );
	}

	public function test_a_failed_send_is_dropped(): void {
		$this->http->fail( 'Could not resolve host' );
		$this->store()->save( true, null );
		$this->sender()->run();

		$this->assertCount( 1, $this->http->requests, 'No retry.' );
		$this->assertSame( (int) $this->clock->now() + WEEK_IN_SECONDS, as_next_scheduled_action( UsageSender::HOOK, array(), Plugin::ACTION_GROUP ) );
	}

	public function test_a_development_site_sends_nothing(): void {
		$this->store()->save( true, null );
		foreach ( array( 'local', 'development' ) as $environment ) {
			$sender = $this->sender( $environment );
			$sender->follow_consent();
			$sender->run();
		}
		$this->assertFalse( $this->planned() );
		$this->assertCount( 0, $this->http->requests );
	}

	public function test_the_request_tells_nothing_about_the_site(): void {
		update_option( 'blogname', 'Zyxwv Llama Shop' );
		update_option( 'admin_email', 'zebulon.quux@private-person.example' );
		$key = 'sk-or-v1-usage-test-key-3333333333333';
		$this->container_get( ApiKeyStore::class )->save( ProviderId::OpenRouter, $key );
		$post = self::factory()->post->create();
		$id   = self::factory()->comment->create(
			array(
				'comment_post_ID'      => $post,
				'comment_content'      => 'Unique text about blue llamas',
				'comment_author'       => 'Quentin Quux',
				'comment_author_email' => 'quentin@private-person.example',
			)
		);
		$this->add_decisions( 3, $id );
		$custom = $this->rest(
			'POST',
			'/custom-sources',
			array(
				'name'         => 'Secret Zebra Intake',
				'description'  => 'Zebra requests',
				'instructions' => 'Sort the zebra requests.',
			)
		);
		$this->assertContains( $custom->get_status(), array( 200, 201 ) );
		$this->rest( 'POST', '/sources/' . $custom->get_data()['id'], array( 'enabled' => true ) );

		$this->store()->save( true, 'search' );
		$this->http->respond( 200, '{}' );
		$before = count( $this->http->requests );
		$this->sender()->run();
		$request = $this->http->requests[ $before ];
		$sent    = (string) wp_json_encode( $request );

		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		foreach ( array( $host, 'Llama', 'llamas', 'Quux', 'quentin', 'private-person', $key, 'Zebra', 'zebra', get_bloginfo( 'url' ) ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $sent, $secret );
		}
		$this->assertSame( 'SortCapy', $request['args']['user-agent'], 'WordPress\' own user agent contains the address of the site.' );
	}

	public function test_the_figures(): void {
		$this->container_get( ApiKeyStore::class )->save( ProviderId::OpenRouter, 'sk-or-v1-usage-test-key-3333333333333' );
		$this->container_get( Onboarding::class )->finish( Onboarding::DONE );
		$this->rest( 'POST', '/sources/comments', array( 'enabled' => true ) );
		$this->store()->save( true, 'search' );
		$this->add_decisions( 101, 1 );
		// Older than a week: not counted.
		$this->add_decisions( 5, 1, 8 );
		global $wpdb;
		foreach ( array( FeedbackRepository::CORRECTED, FeedbackRepository::CONFIRMED ) as $type ) {
			$wpdb->insert(
				Schema::feedback_table(),
				array(
					'decision_id'   => 1,
					'label'         => 'spam',
					'feedback_type' => $type,
					'user_id'       => 1,
					'created_at'    => $this->ago( 1 ),
				)
			);
		}

		$data = $this->sender()->payload()['payload']['data'];
		$this->assertSame( SORTCAPY_VERSION, $data['sortcapy'] );
		$this->assertMatchesRegularExpression( '/^\d+\.\d+$/', $data['wordpress'] );
		$this->assertMatchesRegularExpression( '/^\d+\.\d+$/', $data['php'] );
		$this->assertSame( get_locale(), $data['language'] );
		$this->assertSame( 'done', $data['assistant'] );
		$this->assertTrue( $data['key'] );
		$this->assertSame( 'search', $data['heard'] );
		$this->assertSame( 'openrouter', $data['provider'] );
		$this->assertSame( 'typesafe/jev-1.16', $data['model'] );
		$this->assertTrue( $data['integration_comments'] );
		$this->assertArrayNotHasKey( 'integration_registrations', $data, 'Only what is on.' );
		$this->assertSame( 0, $data['integrations_custom'] );
		$this->assertSame( '101-1000', $data['decisions_7_days'] );
		$this->assertSame( '1-100', $data['corrections_7_days'], 'A confirmation is not a correction.' );
	}

	public function test_counts_are_ranges(): void {
		$expected = array(
			0     => '0',
			1     => '1-100',
			100   => '1-100',
			101   => '101-1000',
			10000 => '1001-10000',
			10001 => '10001+',
		);
		foreach ( $expected as $count => $range ) {
			$this->assertSame( $range, UsageReport::range( $count ) );
		}
		$this->assertSame( '7.2', UsageReport::short_version( '7.2.1-RC1-60000' ) );
	}

	public function test_the_route(): void {
		$state = $this->rest( 'GET', '/usage' )->get_data();
		$this->assertFalse( $state['enabled'], 'Off by default.' );
		$this->assertSame( '', $state['heard'] );
		$this->assertArrayNotHasKey( 'heard', $state['preview']['payload']['data'] );

		$state = $this->rest(
			'POST',
			'/usage',
			array(
				'enabled' => true,
				'heard'   => 'video',
			)
		)->get_data();
		$this->assertTrue( $state['enabled'] );
		$this->assertSame( 'video', $state['preview']['payload']['data']['heard'] );
		$this->assertTrue( $this->rest( 'POST', '/usage', array( 'heard' => '' ) )->get_data()['enabled'], 'A missing field keeps its value.' );
		$this->assertSame( 400, $this->rest( 'POST', '/usage', array( 'heard' => 'nope' ) )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->rest( 'GET', '/usage' )->get_status() );
		$this->assertSame( 403, $this->rest( 'POST', '/usage', array( 'enabled' => true ) )->get_status() );
	}

	private function rest( string $method, string $route, array $body = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/sortcapy/v1' . $route );
		foreach ( $body as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_get_server()->dispatch( $request );
	}
	private function store(): UsageStore {
		return $this->container_get( UsageStore::class );
	}

	private function sender( string $environment = 'production' ): UsageSender {
		return new UsageSender( $this->store(), $this->container_get( UsageReport::class ), $this->container_get( Clock::class ), self::COLLECTION, $environment );
	}

	private function planned(): bool {
		return as_has_scheduled_action( UsageSender::HOOK, array(), Plugin::ACTION_GROUP );
	}

	private function ago( int $days ): string {
		return gmdate( 'Y-m-d H:i:s', (int) $this->clock->now() - $days * DAY_IN_SECONDS );
	}

	private function add_decisions( int $count, int $object_id, int $days_ago = 1 ): void {
		global $wpdb;
		for ( $i = 0; $i < $count; $i++ ) {
			$wpdb->insert(
				Schema::decisions_table(),
				array(
					'source'      => 'comments',
					'object_type' => 'comment',
					'object_id'   => $object_id,
					'context'     => 'realtime',
					'label'       => 'spam',
					'provider'    => 'openrouter',
					'model'       => 'typesafe/jev-1.16',
					'status'      => 'applied',
					'created_at'  => $this->ago( $days_ago ),
				)
			);
		}
	}
}
