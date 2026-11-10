<?php
/**
 * SortCapy > Catalog on a network: only a super admin installs.
 *
 * Runs on a network (phpunit-integration-multisite.xml.dist, WP_MULTISITE=1).
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration\Multisite;

use SortCapy\Capabilities;
use SortCapy\Plugin;
use WP_REST_Request;
use Yoast\WPTestUtils\WPIntegration\TestCase;

/**
 * WordPress decides: map_meta_cap() refuses install_plugins to anyone but a
 * super admin on a network. The catalog only reports it.
 *
 * @covers \SortCapy\Rest\CatalogController
 */
final class CatalogTest extends TestCase {

	public function set_up(): void {
		parent::set_up();
		Plugin::instance()->container()->reset_all_resolved();
		Plugin::instance()->register_sources();
	}

	public function tear_down(): void {
		Plugin::instance()->container()->reset_all_resolved();
		parent::tear_down();
	}

	/**
	 * Permissions of GET /sortcapy/v1/catalog for the current user.
	 *
	 * @return array<string, bool>
	 */
	private function permissions(): array {
		$response = rest_do_request( new WP_REST_Request( 'GET', '/sortcapy/v1/catalog' ) );
		$this->assertSame( 200, $response->get_status() );
		return $response->get_data()['permissions'];
	}

	public function test_a_site_administrator_sees_the_catalog_but_cannot_install(): void {
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		get_role( 'administrator' )->add_cap( Capabilities::MANAGE );
		wp_set_current_user( $user );

		$permissions = $this->permissions();

		$this->assertFalse( is_super_admin( $user ) );
		$this->assertTrue( $permissions['multisite'] );
		$this->assertTrue( $permissions['file_mods_allowed'] );
		$this->assertFalse( $permissions['can_install'], 'Only a super admin installs plugins on a network.' );
	}

	public function test_a_super_admin_can_install(): void {
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		get_role( 'administrator' )->add_cap( Capabilities::MANAGE );
		grant_super_admin( $user );
		wp_set_current_user( $user );

		$permissions = $this->permissions();

		$this->assertTrue( $permissions['can_install'] );
		$this->assertTrue( $permissions['can_activate'] );
	}

	public function test_a_site_administrator_cannot_install_through_core_either(): void {
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );

		$request = new WP_REST_Request( 'POST', '/wp/v2/plugins' );
		$request->set_param( 'slug', 'hello-dolly' );
		$response = rest_do_request( $request );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'rest_cannot_install_plugin', $response->get_data()['code'] );
	}
}
