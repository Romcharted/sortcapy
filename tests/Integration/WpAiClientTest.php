<?php
/**
 * The WordPress AI connector as a fallback (WordPress 7.0+).
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Jev\ProviderId;
use SortCapy\Pipeline\Decision;
use SortCapy\Pipeline\RealtimeGate;
use SortCapy\Providers\WpAiClientProvider;
use SortCapy\Settings\ApiKeyStore;
use SortCapy\Settings\Settings;
use SortCapy\Tests\Integration\Support\FakeAiProvider;
use SortCapy\Tests\Integration\Support\SourceTestCase;
use WP_REST_Request;

require_once __DIR__ . '/Support/SourceTestCase.php';
// The fake provider implements the AI Client's interfaces (WordPress 7.0+):
// loading it on WordPress 6.9 would stop the whole suite (set_up() skips).
if ( interface_exists( \WordPress\AiClient\Providers\Contracts\ProviderInterface::class ) ) {
	require_once __DIR__ . '/Support/FakeAiProvider.php';
}

/**
 * A provider of the AI Client written for the tests (Support/FakeAiProvider)
 * stands in for a connector plugin: no HTTP, scripted answers.
 *
 * @coversNothing
 */
final class WpAiClientTest extends SourceTestCase {

	private const SPAM = 'Buy cheap backlinks now!!! 10000 links for $5 >>> http://cheap-seo-links.example/buy-now';

	public function set_up(): void {
		parent::set_up();
		if ( ! WpAiClientProvider::exists() ) {
			$this->markTestSkipped( 'WordPress 7.0+ only.' );
		}
		FakeAiProvider::install();
		// No SortCapy key: the situation the connector is for.
		$this->container_get( ApiKeyStore::class )->delete( ProviderId::OpenRouter );
		$this->enable( 'comments' );
	}

	public function tear_down(): void {
		FakeAiProvider::$configured = false;
		parent::tear_down();
	}

	public function test_nothing_is_sent_until_the_owner_turns_the_connector_on(): void {
		FakeAiProvider::$answers = array( $this->spam( 0.97 ) );

		$this->assertTrue( $this->connector()->available() );
		$this->assertFalse( $this->container_get( RealtimeGate::class )->is_configured() );
		$id = $this->post_comment( self::SPAM );

		$this->assertSame( array(), FakeAiProvider::$requests );
		$this->assertSame( array(), $this->decisions( (int) $id ) );
	}

	public function test_a_declared_confidence_only_suggests_by_default(): void {
		$this->use_connector();
		FakeAiProvider::$answers = array( $this->spam( 0.97 ) );

		$id = $this->post_comment( self::SPAM );

		$this->assertCount( 1, FakeAiProvider::$requests );
		$rows = $this->decisions( (int) $id );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'wp_ai_client', $rows[0]['provider'] );
		$this->assertSame( FakeAiProvider::ID . '/fake-model', $rows[0]['model'] );
		$this->assertSame( 'spam', $rows[0]['label'] );
		$this->assertSame( Decision::SUGGESTED, $rows[0]['status'], 'Capped under the automatic threshold.' );
		$this->assertLessThan( 0.97, (float) $rows[0]['confidence'] );
		$this->assertSame( '0', (string) $rows[0]['cost_nanos'], 'SortCapy does not know the connector\'s price.' );
		$this->assertSame( '120', (string) $rows[0]['input_tokens'] );
		$this->assertNotSame( 'spam', $this->status_of( (int) $id ), 'Nothing is marked spam without a human.' );
	}

	public function test_the_owner_can_let_the_connector_act_alone(): void {
		$this->use_connector();
		$this->container_get( Settings::class )->update_connector( true );
		FakeAiProvider::$answers = array( $this->spam( 0.97 ) );

		$id = $this->post_comment( self::SPAM );

		$this->assertSame( 'spam', $this->status_of( (int) $id ) );
		$this->assertSame( Decision::AUTO, $this->decisions( (int) $id )[0]['status'] );
	}

	public function test_the_request_asks_for_json_matching_the_questions(): void {
		$this->use_connector();
		FakeAiProvider::$answers = array( $this->spam( 0.6 ) );

		$this->post_comment( self::SPAM );

		$request = FakeAiProvider::$requests[0];
		$this->assertStringContainsString( 'Question "category" (choice)', $request['system'] );
		$this->assertStringContainsString( '"spam":', $request['system'] );
		$this->assertSame( 0.0, $request['temperature'] );
		$this->assertIsArray( $request['schema'] );
		$this->assertContains( 'spam', $request['schema']['properties']['category']['properties']['choice']['enum'] );
		$this->assertStringContainsString( 'cheap-seo-links', $request['text'] );
	}

	public function test_an_unreadable_answer_holds_the_comment_like_an_outage(): void {
		$this->use_connector();
		FakeAiProvider::$answers = array( 'Sure! It looks like spam to me.' );

		$id = $this->post_comment( self::SPAM );

		$this->assertSame( '0', $this->status_of( (int) $id ), 'Held for moderation.' );
		$rows = $this->decisions( (int) $id );
		$this->assertSame( Decision::ERROR, $rows[0]['status'] );
		$this->assertSame( 'invalid_response', $rows[0]['error_code'] );
	}

	public function test_without_a_usable_connector_sources_stay_inert(): void {
		$this->use_connector();
		FakeAiProvider::$configured = false;

		$id = $this->post_comment( self::SPAM );

		$this->assertSame( array(), FakeAiProvider::$requests );
		$this->assertSame( array(), $this->decisions( (int) $id ) );
	}

	public function test_a_sortcapy_key_always_wins(): void {
		$this->use_connector();

		$this->container_get( ApiKeyStore::class )->save( ProviderId::OpenRouter, self::KEY );

		$this->assertSame( ProviderId::OpenRouter, $this->container_get( Settings::class )->provider() );
	}

	public function test_the_settings_route_offers_then_uses_the_connector(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$before = rest_do_request( new WP_REST_Request( 'GET', '/sortcapy/v1/settings' ) )->get_data();
		$this->assertTrue( $before['connector']['available'] );
		$this->assertFalse( $before['connector']['in_use'] );
		$this->assertContains( 'Fake AI', $before['connector']['providers'] );
		$this->assertNotContains( 'wp_ai_client', array_column( $before['providers'], 'id' ), 'Not a provider with a key.' );

		$request = new WP_REST_Request( 'POST', '/sortcapy/v1/settings' );
		$request->set_body_params(
			array(
				'provider'             => 'wp_ai_client',
				'connector_acts_alone' => false,
			)
		);
		$after = rest_do_request( $request )->get_data();

		$this->assertSame( 'wp_ai_client', $after['provider'] );
		$this->assertTrue( $after['connector']['in_use'] );
		$this->assertFalse( $after['connector']['acts_alone'] );
	}

	public function test_the_connector_cannot_be_chosen_when_none_can_generate_text(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		FakeAiProvider::$configured = false;

		$request = new WP_REST_Request( 'POST', '/sortcapy/v1/settings' );
		$request->set_body_params( array( 'provider' => 'wp_ai_client' ) );
		$response = rest_do_request( $request );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'sortcapy_no_connector', $response->get_data()['code'] );
	}

	public function test_no_key_is_stored_for_the_connector(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->use_connector();

		$request = new WP_REST_Request( 'POST', '/sortcapy/v1/settings' );
		$request->set_body_params(
			array(
				'provider' => 'wp_ai_client',
				'api_key'  => self::KEY,
			)
		);

		$this->assertSame( 400, rest_do_request( $request )->get_status() );
		$this->assertFalse( $this->container_get( ApiKeyStore::class )->any() );
	}

	public function test_the_connection_test_reaches_the_connector(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->use_connector();
		FakeAiProvider::$answers = array( '{"category":{"choice":"genuine","confidence":0.9}}', '{}' );

		$request = new WP_REST_Request( 'POST', '/sortcapy/v1/settings/test-key' );
		$request->set_body_params( array( 'provider' => 'wp_ai_client' ) );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 1, FakeAiProvider::$requests );
	}

	public function test_the_models_check_is_cached_across_requests_until_a_connector_changes(): void {
		$this->assertTrue( ( new WpAiClientProvider() )->available() );
		$this->assertSame( 'yes', get_transient( WpAiClientProvider::CACHE ) );

		// The next request (a new instance) reuses the answer, without asking
		// the provider again, even though it would now say no.
		FakeAiProvider::$configured = false;
		$this->assertTrue( ( new WpAiClientProvider() )->available() );

		// Admin screens check afresh, and a negative answer is kept shorter.
		$this->assertFalse( ( new WpAiClientProvider() )->available( true ) );
		$this->assertSame( 'no', get_transient( WpAiClientProvider::CACHE ) );

		// A key saved in Settings > Connectors empties the cache.
		FakeAiProvider::$configured = true;
		update_option( 'connectors_ai_fake_api_key', 'sk-fake' );
		$this->assertFalse( get_transient( WpAiClientProvider::CACHE ) );
		$this->assertTrue( ( new WpAiClientProvider() )->available() );

		// Another option leaves it alone; a plugin turned off empties it.
		update_option( 'blogname', 'Renamed' );
		$this->assertSame( 'yes', get_transient( WpAiClientProvider::CACHE ) );
		do_action( 'deactivated_plugin', 'ai-provider-for-openai/plugin.php', false );
		$this->assertFalse( get_transient( WpAiClientProvider::CACHE ) );

		// AI turned off for the site wins over the cache.
		set_transient( WpAiClientProvider::CACHE, 'yes', 60 );
		add_filter( 'wp_supports_ai', '__return_false' );
		$this->assertFalse( ( new WpAiClientProvider() )->available() );
		remove_filter( 'wp_supports_ai', '__return_false' );
	}

	private function use_connector(): void {
		$this->container_get( Settings::class )->update( ProviderId::WpAiClient );
	}

	private function connector(): WpAiClientProvider {
		return $this->container_get( WpAiClientProvider::class );
	}

	private function spam( float $confidence ): string {
		return (string) wp_json_encode(
			array(
				'category' => array(
					'choice'     => 'spam',
					'confidence' => $confidence,
				),
			)
		);
	}
}
