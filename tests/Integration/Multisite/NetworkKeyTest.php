<?php
/**
 * The network key: stored by a super admin, used by sites without a key of
 * their own, never shown.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration\Multisite;

use SortCapy\Db\Migrator;
use SortCapy\Installer;
use SortCapy\Jev\ProviderId;
use SortCapy\Plugin;
use SortCapy\Settings\ApiKeyStore;
use SortCapy\Settings\KeySource;
use SortCapy\Settings\NetworkKeyStore;
use SortCapy\Settings\NetworkSettings;
use SortCapy\Settings\Settings;
use WP_REST_Request;
use WP_REST_Response;
use Yoast\WPTestUtils\WPIntegration\TestCase;

/**
 * Runs on a multisite network only (phpunit-integration-multisite.xml.dist).
 */
final class NetworkKeyTest extends TestCase {

	private const NETWORK_KEY = 'sk-or-v1-network-integration-key-0000';

	private const SITE_KEY = 'sk-or-v1-site-integration-key-00000000';

	private int $site = 0;

	public function set_up(): void {
		parent::set_up();
		Plugin::instance()->container()->reset_all_resolved();
		delete_site_option( NetworkKeyStore::OPTION );
		delete_site_option( NetworkSettings::OPTION );
		$this->site = self::factory()->blog->create( array( 'title' => 'Shop' ) );
		$this->on_site(
			$this->site,
			static function (): void {
				Plugin::instance()->container()->get( Installer::class )->install();
				update_option( 'active_plugins', array( plugin_basename( SORTCAPY_FILE ) ) );
			}
		);
	}

	public function tear_down(): void {
		delete_site_option( NetworkKeyStore::OPTION );
		delete_site_option( NetworkSettings::OPTION );
		Plugin::instance()->container()->reset_all_resolved();
		parent::tear_down();
	}

	public function test_a_site_without_a_key_of_its_own_uses_the_network_key(): void {
		$this->as_super_admin();
		$response = $this->request(
			'POST',
			'/sortcapy/v1/network/settings',
			array(
				'provider' => 'openrouter',
				'api_key'  => self::NETWORK_KEY,
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertTrue( $data['active'] );
		$openrouter = array_column( $data['providers'], null, 'id' )['openrouter'];
		$this->assertSame( ApiKeyStore::fingerprint( self::NETWORK_KEY ), $openrouter['key']['fingerprint'] );
		$this->assertStringNotContainsString( self::NETWORK_KEY, (string) wp_json_encode( $data ) );
		$this->assertStringNotContainsString( self::NETWORK_KEY, (string) wp_json_encode( get_site_option( NetworkKeyStore::OPTION ) ), 'Only the ciphertext is stored.' );

		$this->on_site(
			$this->site,
			function (): void {
				$keys     = $this->get( ApiKeyStore::class );
				$settings = $this->get( Settings::class );
				$this->assertSame( KeySource::Network, $keys->source( ProviderId::OpenRouter ) );
				$this->assertSame( self::NETWORK_KEY, $keys->key( ProviderId::OpenRouter ) );
				$this->assertTrue( $settings->follows_network() );
				$this->assertSame( 'network', $keys->describe( ProviderId::OpenRouter )['source'] );
				$this->assertFalse( $settings->demo(), 'A network key ends the demo mode.' );
			}
		);
	}

	public function test_a_site_key_wins_and_removing_it_brings_the_network_key_back(): void {
		$this->network_key( ProviderId::OpenRouter );

		$this->on_site(
			$this->site,
			function (): void {
				$keys = $this->get( ApiKeyStore::class );
				$keys->save( ProviderId::OpenRouter, self::SITE_KEY );
				$this->assertSame( KeySource::Database, $keys->source( ProviderId::OpenRouter ) );
				$this->assertSame( self::SITE_KEY, $keys->key( ProviderId::OpenRouter ) );
				$this->assertFalse( $this->get( Settings::class )->follows_network() );

				$keys->delete( ProviderId::OpenRouter );
				$this->assertSame( self::NETWORK_KEY, $keys->key( ProviderId::OpenRouter ) );
			}
		);
		$this->assertTrue( $this->get( NetworkKeyStore::class )->has( ProviderId::OpenRouter ), 'A site never removes the network key.' );
	}

	public function test_the_network_ciphertext_cannot_be_opened_as_a_site_key(): void {
		$this->network_key( ProviderId::OpenRouter );
		$stored = get_site_option( NetworkKeyStore::OPTION );

		$this->on_site(
			$this->site,
			function () use ( $stored ): void {
				update_option( ApiKeyStore::OPTION, $stored, false );
				$description = $this->get( ApiKeyStore::class )->describe( ProviderId::OpenRouter );
				$this->assertSame( 'database', $description['source'] );
				$this->assertSame( 'undecryptable', $description['status'] );
			}
		);
	}

	public function test_a_site_without_a_key_follows_the_network_provider_and_model(): void {
		$this->network_key( ProviderId::Vercel );
		$this->get( NetworkSettings::class )->update( ProviderId::Vercel, 'google/gemini-decision-1' );

		$this->on_site(
			$this->site,
			function (): void {
				$settings = $this->get( Settings::class );
				$this->assertSame( ProviderId::Vercel, $settings->provider() );
				$this->assertSame( 'google/gemini-decision-1', $settings->model( ProviderId::Vercel ) );
				$this->assertSame( 'google/gemini-decision-1', $settings->connection()->model );

				// Saving privacy options keeps the site's own provider stored.
				$settings->update( null, null, array( 'openrouter_deny_data_collection' => true ) );
				$this->assertSame( 'openrouter', get_option( Settings::OPTION )['provider'] );

				// A key of its own: its own provider and model again.
				$this->get( ApiKeyStore::class )->save( ProviderId::OpenRouter, self::SITE_KEY );
				$this->assertSame( ProviderId::OpenRouter, $settings->provider() );
				$this->assertSame( 'typesafe/jev-1.16', $settings->model( ProviderId::OpenRouter ) );
			}
		);
	}

	public function test_the_update_keeps_the_model_of_a_network_key_saved_without_one(): void {
		$this->network_key( ProviderId::OpenRouter );
		// As an earlier version saved it with WP-CLI: no model.
		update_site_option(
			NetworkSettings::OPTION,
			array(
				'provider' => 'openrouter',
				'models'   => array(),
				'accounts' => array(),
			)
		);

		$this->update_site_from_schema_9();

		$this->assertSame( 'typesafe/jev-1.14', $this->get( NetworkSettings::class )->model( ProviderId::OpenRouter ) );
		$this->on_site(
			$this->site,
			fn () => $this->assertSame( 'typesafe/jev-1.14', $this->get( Settings::class )->connection()->model )
		);
	}

	public function test_a_network_provider_saved_since_keeps_the_model_it_was_saved_with(): void {
		$this->network_key( ProviderId::OpenRouter );
		$this->get( NetworkSettings::class )->update( ProviderId::OpenRouter );

		// A site nobody visited since the update migrates only now.
		$this->update_site_from_schema_9();

		$this->assertSame( 'typesafe/jev-1.16', $this->get( NetworkSettings::class )->model( ProviderId::OpenRouter ) );
	}

	public function test_the_update_writes_nothing_for_a_network_without_a_key(): void {
		$this->update_site_from_schema_9();

		$this->assertFalse( get_site_option( NetworkSettings::OPTION ) );
	}

	private function update_site_from_schema_9(): void {
		$this->on_site(
			$this->site,
			function (): void {
				update_option( Migrator::OPTION, 9 );
				$this->get( Installer::class )->maybe_install();
				$this->assertSame( Migrator::VERSION, (int) get_option( Migrator::OPTION ) );
			}
		);
	}

	public function test_a_site_that_follows_the_network_uses_its_model_for_costs_and_text_length(): void {
		$this->network_key( ProviderId::Vercel );
		$this->get( NetworkSettings::class )->update( ProviderId::Vercel, 'google/gemini-decision-1' );

		$this->on_site(
			$this->site,
			function (): void {
				$this->assertEqualsWithDelta( 100.0, Settings::nanos_per_token(), 0.0001 );
				$this->assertSame( 200000, Settings::text_limit() );

				// A key of its own: its own model again.
				$this->get( ApiKeyStore::class )->save( ProviderId::OpenRouter, self::SITE_KEY );
				$this->assertEqualsWithDelta( 42.0, Settings::nanos_per_token(), 0.0001 );
				$this->assertSame( 30000, Settings::text_limit() );
			}
		);
	}

	public function test_a_network_model_outside_zero_data_retention_is_sent_without_it(): void {
		$this->network_key( ProviderId::OpenRouter );
		$this->get( NetworkSettings::class )->update( ProviderId::OpenRouter, 'google/gemini-decision-1' );

		$this->on_site(
			$this->site,
			function (): void {
				$settings = $this->get( Settings::class );
				$this->assertTrue( $settings->privacy()->openrouter_zdr, 'The site keeps its own option.' );
				$this->assertFalse( $settings->connection()->privacy->openrouter_zdr );
			}
		);
	}

	public function test_a_site_that_chose_the_connector_keeps_it(): void {
		$this->network_key( ProviderId::OpenRouter );

		$this->on_site(
			$this->site,
			function (): void {
				update_option( Settings::OPTION, array( 'provider' => ProviderId::WpAiClient->value ) );
				$settings = $this->get( Settings::class );
				$this->assertSame( ProviderId::WpAiClient, $settings->provider() );
				$this->assertFalse( $settings->follows_network() );
			}
		);
	}

	public function test_the_network_key_routes_are_for_super_admins_only(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		add_user_to_blog( $this->site, $admin, 'administrator' );
		wp_set_current_user( $admin );

		$this->assertSame( 403, $this->request( 'GET', '/sortcapy/v1/network/settings' )->get_status() );
		$this->assertSame( 403, $this->request( 'POST', '/sortcapy/v1/network/settings', array( 'api_key' => self::NETWORK_KEY ) )->get_status() );
		$this->assertSame( 403, $this->request( 'DELETE', '/sortcapy/v1/network/settings/key', array( 'provider' => 'openrouter' ) )->get_status() );
		$this->assertSame( 403, $this->request( 'POST', '/sortcapy/v1/network/settings/test-key' )->get_status() );
		$this->assertFalse( get_site_option( NetworkKeyStore::OPTION ) );
	}

	public function test_the_site_settings_say_where_the_key_comes_from_without_showing_it(): void {
		$this->network_key( ProviderId::OpenRouter );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		add_user_to_blog( $this->site, $admin, 'administrator' );

		$this->on_site(
			$this->site,
			function () use ( $admin ): void {
				wp_set_current_user( $admin );
				$this->get( Installer::class )->install();
				$data = $this->request( 'GET', '/sortcapy/v1/settings' )->get_data();
				$this->assertTrue( $data['follows_network'] );
				$this->assertSame( 'network', $data['key']['source'] );
				$this->assertSame( ApiKeyStore::fingerprint( self::NETWORK_KEY ), $data['key']['fingerprint'] );
				$this->assertStringNotContainsString( self::NETWORK_KEY, (string) wp_json_encode( $data ) );

				// Removing "the key" from the site leaves the network's alone.
				$this->request( 'DELETE', '/sortcapy/v1/settings/key', array( 'provider' => 'openrouter' ) );
			}
		);
		$this->assertTrue( $this->get( NetworkKeyStore::class )->has( ProviderId::OpenRouter ) );
	}

	public function test_the_network_key_test_sends_no_content_of_a_site(): void {
		$this->network_key( ProviderId::OpenRouter );
		$this->as_super_admin();
		$sent = array();
		add_filter(
			'pre_http_request',
			static function ( $preempt, $args, $url ) use ( &$sent ) {
				$sent[] = array(
					'url'  => $url,
					'body' => (string) ( $args['body'] ?? '' ),
					'auth' => (string) ( $args['headers']['Authorization'] ?? '' ),
				);
				return array(
					'headers'  => array(),
					'body'     => (string) wp_json_encode(
						array(
							'model'   => 'typesafe/jev-1.14-20261014',
							'answers' => array(
								'is_test' => array(
									'type' => 'noul',
									'noul' => 0.97,
								),
							),
							'usage'   => array(
								'input_tokens'  => 290,
								'output_tokens' => 21,
							),
						)
					),
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			10,
			3
		);

		$data = $this->request( 'POST', '/sortcapy/v1/network/settings/test-key' )->get_data();

		$this->assertTrue( $data['ok'] );
		$this->assertCount( 1, $sent );
		$this->assertSame( 'Bearer ' . self::NETWORK_KEY, $sent[0]['auth'] );
		$this->assertStringContainsString( 'connection test', $sent[0]['body'] );
	}

	public function test_the_sites_tab_says_which_key_each_site_uses(): void {
		$this->network_key( ProviderId::OpenRouter );
		$this->as_super_admin();

		$rows = array_column( $this->request( 'GET', '/sortcapy/v1/network/sites' )->get_data()['sites'], null, 'id' );

		$this->assertSame( 'network', $rows[ $this->site ]['key_source'] );
		$this->assertTrue( $rows[ $this->site ]['has_key'] );
		$this->assertSame( 0, $rows[ $this->site ]['cost_nanos'] );
	}

	public function test_uninstall_removes_the_network_options_when_no_site_keeps_its_data(): void {
		$this->network_key( ProviderId::OpenRouter );
		$this->get( NetworkSettings::class )->update( ProviderId::OpenRouter );

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'sortcapy/sortcapy.php' );
		}
		include SORTCAPY_PATH . 'uninstall.php';

		$this->assertFalse( get_site_option( NetworkKeyStore::OPTION ) );
		$this->assertFalse( get_site_option( NetworkSettings::OPTION ) );
	}

	/**
	 * Stores a network key for a provider and selects it.
	 *
	 * @param ProviderId $provider Provider.
	 */
	private function network_key( ProviderId $provider ): void {
		$this->get( NetworkKeyStore::class )->save( $provider, self::NETWORK_KEY );
		$this->get( NetworkSettings::class )->update( $provider );
	}

	private function as_super_admin(): void {
		$super = self::factory()->user->create();
		grant_super_admin( $super );
		wp_set_current_user( $super );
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
	 * Runs a callback on another site.
	 *
	 * @param int      $site     Site identifier.
	 * @param callable $callback Work.
	 */
	private function on_site( int $site, callable $callback ): void {
		switch_to_blog( $site );
		try {
			$callback();
		} finally {
			restore_current_blog();
		}
	}
}
