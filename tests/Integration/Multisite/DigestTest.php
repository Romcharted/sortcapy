<?php
/**
 * The weekly summary on a network: one per site.
 *
 * Runs on a network (phpunit-integration-multisite.xml.dist, WP_MULTISITE=1).
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration\Multisite;

use SortCapy\Digest\DigestStore;
use SortCapy\Digest\Unsubscribe;
use SortCapy\Plugin;
use Yoast\WPTestUtils\WPIntegration\TestCase;

/**
 * @covers \SortCapy\Digest\DigestStore
 * @covers \SortCapy\Digest\Unsubscribe
 */
final class DigestTest extends TestCase {

	public function set_up(): void {
		parent::set_up();
		Plugin::instance()->container()->reset_all_resolved();
	}

	public function tear_down(): void {
		Plugin::instance()->container()->reset_all_resolved();
		parent::tear_down();
	}

	private function store(): DigestStore {
		return Plugin::instance()->container()->get( DigestStore::class );
	}

	public function test_each_site_has_its_own_summary_recipients_and_links(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->store()->save(
			array(
				'enabled'    => true,
				'day'        => 4,
				'recipients' => array( $admin ),
			)
		);
		$token = Plugin::instance()->container()->get( Unsubscribe::class )->token( $admin );

		$other = (int) self::factory()->blog->create();
		switch_to_blog( $other );
		try {
			// Nothing is sent from a site whose admins did not ask for it.
			$this->assertFalse( $this->store()->get()->enabled );
			$this->assertSame( array(), $this->store()->get()->recipients );

			// An administrator of another site is no reader of this one.
			$this->assertFalse( DigestStore::can_receive( $admin ) );
			try {
				$this->store()->save(
					array(
						'enabled'    => true,
						'recipients' => array( $admin ),
					)
				);
				$this->fail( 'A user of another site was accepted.' );
			} catch ( \InvalidArgumentException $error ) {
				$this->assertStringContainsString( 'accounts of this site', $error->getMessage() );
			}

			// A link of the first site does not work here.
			$unsubscribe = Plugin::instance()->container()->get( Unsubscribe::class );
			$this->assertFalse( $unsubscribe->verify( $admin, $token ) );

			// Once a member who can review, they may receive this site's summary too.
			add_user_to_blog( $other, $admin, 'administrator' );
			Plugin::instance()->activate();
			$this->assertTrue( DigestStore::can_receive( $admin ) );
		} finally {
			restore_current_blog();
		}

		$this->assertTrue( $this->store()->get()->enabled );
		$this->assertSame( 4, $this->store()->get()->day );
	}
}
