<?php
/**
 * Uninstall: capabilities and options are removed.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Capabilities;
use SortCapy\Plugin;
use Yoast\WPTestUtils\WPIntegration\TestCase;

/**
 * Runs the real core routine, uninstall_plugin(), which defines
 * WP_UNINSTALL_PLUGIN and includes uninstall.php.
 *
 * @coversNothing
 */
final class UninstallTest extends TestCase {

	public function test_uninstall_removes_capabilities_and_options(): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		Plugin::instance()->activate();
		// A site owner may have granted a capability to another role.
		get_role( 'editor' )->add_cap( Capabilities::REVIEW );
		$this->assertTrue( get_role( 'administrator' )->has_cap( Capabilities::MANAGE ) );
		$this->assertNotFalse( get_option( Plugin::VERSION_OPTION ) );
		update_option( 'sortcapy_settings', array( 'provider' => 'openrouter' ) );
		update_option( 'sortcapy_api_keys', array( 'openrouter' => array( 'ciphertext' => 'sc1:x' ) ), false );
		update_option( 'sortcapy_api_down_until', time() + 60, false );
		$user = self::factory()->user->create();
		update_user_meta( $user, '_sortcapy_account', 'awaiting_approval' );
		update_user_meta( $user, '_sortcapy_registration', array( 'form' => 'wp-login' ) );
		$post = self::factory()->post->create();
		update_post_meta( $post, '_sortcapy_held', '1' );

		$this->assertTrue( uninstall_plugin( 'sortcapy/sortcapy.php' ) );

		foreach ( wp_roles()->role_objects as $name => $role ) {
			foreach ( Capabilities::all() as $capability ) {
				$this->assertFalse( $role->has_cap( $capability ), "$name still has $capability" );
			}
		}
		$this->assertFalse( get_option( Plugin::VERSION_OPTION ) );
		foreach ( array( 'sortcapy_settings', 'sortcapy_api_keys', 'sortcapy_api_down_until' ) as $option ) {
			$this->assertFalse( get_option( $option ), "$option was not removed" );
		}
		$this->assertSame( '', get_user_meta( $user, '_sortcapy_account', true ) );
		$this->assertSame( '', get_user_meta( $user, '_sortcapy_registration', true ) );
		$this->assertSame( '', get_post_meta( $post, '_sortcapy_held', true ) );
	}
}
