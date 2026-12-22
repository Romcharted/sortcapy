<?php
/**
 * wp-config.php constant priority.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Capabilities;
use SortCapy\Db\Migrator;
use SortCapy\Installer;
use SortCapy\Jev\ProviderId;
use SortCapy\Plugin;
use SortCapy\Settings\ApiKeyStore;
use SortCapy\Settings\InvalidKeyException;
use SortCapy\Settings\Settings;
use WP_REST_Request;
use WP_REST_Server;
use Yoast\WPTestUtils\WPIntegration\TestCase;

/**
 * Runs in its own process: a PHP constant cannot be undefined, and other
 * tests expect the TypeSafe key to come from the database.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 *
 * @covers \SortCapy\Settings\ApiKeyStore
 * @covers \SortCapy\Rest\SettingsController
 */
final class KeyConstantTest extends TestCase {

	private const CONSTANT_KEY = 'sk-constant-key-from-wp-config-3333';

	public function set_up(): void {
		parent::set_up();
		if ( ! defined( 'SORTCAPY_TYPESAFE_API_KEY' ) ) {
			define( 'SORTCAPY_TYPESAFE_API_KEY', self::CONSTANT_KEY );
		}
		Plugin::instance()->activate();
		Plugin::instance()->container()->reset_all_resolved();
		delete_option( ApiKeyStore::OPTION );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		( new Capabilities() )->remove_from_all_roles();
		parent::tear_down();
	}

	public function test_the_constant_wins_and_cannot_be_overwritten(): void {
		$store = Plugin::instance()->container()->get( ApiKeyStore::class );

		$this->assertSame( self::CONSTANT_KEY, $store->key( ProviderId::TypeSafe ) );
		$description = $store->describe( ProviderId::TypeSafe );
		$this->assertSame( 'constant', $description['source'] );
		$this->assertTrue( $description['constant_defined'] );
		$this->assertSame( ApiKeyStore::fingerprint( self::CONSTANT_KEY ), $description['fingerprint'] );

		$this->expectException( InvalidKeyException::class );
		$store->save( ProviderId::TypeSafe, 'sk-another-key-4444' );
	}

	public function test_the_update_keeps_the_model_of_a_key_defined_in_wp_config(): void {
		delete_option( Settings::OPTION );
		update_option( Migrator::OPTION, 9 );

		Plugin::instance()->container()->get( Installer::class )->maybe_install();

		$this->assertSame( 'jev-1.14.0', Plugin::instance()->container()->get( Settings::class )->model( ProviderId::TypeSafe ) );
	}

	public function test_rest_refuses_to_store_a_key_defined_in_wp_config(): void {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );

		$request = new WP_REST_Request( 'POST', '/sortcapy/v1/settings' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			(string) wp_json_encode(
				array(
					'provider' => 'typesafe',
					'api_key'  => 'sk-another-key-4444',
				)
			)
		);
		$response = $wp_rest_server->dispatch( $request );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'sortcapy_key_defined_in_config', $response->get_data()['code'] );
		$this->assertFalse( get_option( ApiKeyStore::OPTION ) );

		$get = $wp_rest_server->dispatch( new WP_REST_Request( 'GET', '/sortcapy/v1/settings' ) );
		$this->assertStringNotContainsString( self::CONSTANT_KEY, (string) wp_json_encode( $get->get_data() ) );
	}
}
