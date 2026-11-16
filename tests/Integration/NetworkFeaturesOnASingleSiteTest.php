<?php
/**
 * Outside a network, the network key and network bulk do not exist.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Jev\ProviderId;
use SortCapy\Plugin;
use SortCapy\Settings\InvalidKeyException;
use SortCapy\Settings\KeySource;
use SortCapy\Settings\ApiKeyStore;
use SortCapy\Settings\NetworkKeyStore;
use SortCapy\Settings\NetworkSettings;
use SortCapy\Settings\Settings;
use WP_REST_Request;
use Yoast\WPTestUtils\WPIntegration\TestCase;

final class NetworkFeaturesOnASingleSiteTest extends TestCase {

	public function set_up(): void {
		parent::set_up();
		Plugin::instance()->container()->reset_all_resolved();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		delete_option( NetworkKeyStore::OPTION );
		Plugin::instance()->container()->reset_all_resolved();
		parent::tear_down();
	}

	public function test_the_network_routes_are_not_registered(): void {
		foreach ( array( '/sortcapy/v1/network/settings', '/sortcapy/v1/network/bulk' ) as $route ) {
			$this->assertSame( 404, rest_do_request( new WP_REST_Request( 'GET', $route ) )->get_status(), $route );
		}
	}

	public function test_no_network_key_can_be_stored_or_used(): void {
		$container = Plugin::instance()->container();
		try {
			$container->get( NetworkKeyStore::class )->save( ProviderId::OpenRouter, 'sk-or-v1-single-site-test-key-000' );
			$this->fail( 'A network key was stored on a single site.' );
		} catch ( InvalidKeyException $error ) {
			$this->assertSame( 'sortcapy_not_multisite', $error->error_code );
		}

		// An option of the same name on a single site is not a network key.
		update_option(
			NetworkKeyStore::OPTION,
			array(
				'openrouter' => array(
					'ciphertext'  => 'sc1:x',
					'fingerprint' => 'deadbeef',
				),
			)
		);
		$this->assertSame( KeySource::None, $container->get( ApiKeyStore::class )->source( ProviderId::OpenRouter ) );
		$this->assertNull( $container->get( NetworkSettings::class )->provider() );
		$this->assertFalse( $container->get( Settings::class )->follows_network() );
	}
}
