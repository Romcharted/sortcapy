<?php
/**
 * Activation: capabilities and version option.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Capabilities;
use SortCapy\Plugin;
use Yoast\WPTestUtils\WPIntegration\TestCase;

/**
 * @covers \SortCapy\Plugin::activate
 * @covers \SortCapy\Capabilities
 */
final class ActivationTest extends TestCase {

	public function set_up(): void {
		parent::set_up();
		( new Capabilities() )->remove_from_all_roles();
		delete_option( Plugin::VERSION_OPTION );
	}

	public function tear_down(): void {
		( new Capabilities() )->remove_from_all_roles();
		parent::tear_down();
	}

	public function test_activation_hook_grants_capabilities_to_administrators(): void {
		$this->assertFalse( get_role( 'administrator' )->has_cap( Capabilities::MANAGE ) );

		do_action( 'activate_' . plugin_basename( SORTCAPY_FILE ) );

		$administrator = get_role( 'administrator' );
		$this->assertTrue( $administrator->has_cap( Capabilities::MANAGE ) );
		$this->assertTrue( $administrator->has_cap( Capabilities::REVIEW ) );
		$this->assertSame( SORTCAPY_VERSION, get_option( Plugin::VERSION_OPTION ) );
	}

	public function test_activation_does_not_grant_capabilities_to_other_roles(): void {
		Plugin::instance()->activate();

		foreach ( array( 'editor', 'author', 'contributor', 'subscriber' ) as $role ) {
			$this->assertFalse( get_role( $role )->has_cap( Capabilities::MANAGE ), $role );
			$this->assertFalse( get_role( $role )->has_cap( Capabilities::REVIEW ), $role );
		}
	}

	public function test_administrator_users_get_the_capabilities(): void {
		Plugin::instance()->activate();
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );

		$this->assertTrue( user_can( $user_id, Capabilities::MANAGE ) );
		$this->assertTrue( user_can( $user_id, Capabilities::REVIEW ) );
	}

	public function test_activation_creates_the_integration_role(): void {
		$this->assertNull( get_role( Capabilities::INTEGRATION_ROLE ) );
		Plugin::instance()->activate();

		$role = get_role( Capabilities::INTEGRATION_ROLE );
		$this->assertNotNull( $role, 'An automation user can be given the SortCapy integration role.' );
		$this->assertSame( array( 'read', Capabilities::CLASSIFY ), array_keys( array_filter( $role->capabilities ) ) );
		$this->assertTrue( get_role( 'administrator' )->has_cap( Capabilities::CLASSIFY ) );

		$robot = self::factory()->user->create( array( 'role' => Capabilities::INTEGRATION_ROLE ) );
		$this->assertTrue( user_can( $robot, Capabilities::CLASSIFY ) );
		$this->assertFalse( user_can( $robot, Capabilities::MANAGE ) );
		$this->assertFalse( user_can( $robot, Capabilities::REVIEW ) );
		$this->assertFalse( user_can( $robot, 'edit_posts' ) );

		( new Capabilities() )->remove_from_all_roles();
		$this->assertNull( get_role( Capabilities::INTEGRATION_ROLE ) );
	}

	public function test_activation_is_idempotent(): void {
		Plugin::instance()->activate();
		Plugin::instance()->activate();

		$this->assertTrue( get_role( 'administrator' )->has_cap( Capabilities::MANAGE ) );
	}
}
