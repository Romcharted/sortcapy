<?php
/**
 * Uninstall: everything is erased by default, or kept on request.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Capabilities;
use SortCapy\Plugin;
use SortCapy\Settings\Settings;
use Yoast\WPTestUtils\WPIntegration\TestCase;

// phpcs:disable WordPress.DB -- Uninstall leftovers, read from the core tables.

/**
 * Runs uninstall.php as core does (WP_UNINSTALL_PLUGIN defined). Core
 * includes it with include_once, so each test includes it again itself.
 *
 * The test framework turns DROP TABLE into DROP TEMPORARY TABLE inside its
 * transaction, so the real tables survive: the DROP statements are recorded
 * instead, and the rest is rolled back after each test.
 *
 * @coversNothing
 */
final class UninstallTest extends TestCase {

	public function test_uninstall_erases_everything_by_default(): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$drops = array();
		add_filter(
			'query',
			static function ( $query ) use ( &$drops ) {
				if ( is_string( $query ) && 1 === preg_match( '/^DROP .*TABLE IF EXISTS (\S+)/', $query, $match ) ) {
					$drops[] = $match[1];
				}
				return $query;
			}
		);

		Plugin::instance()->activate();
		// A site owner may have granted a capability to another role.
		get_role( 'editor' )->add_cap( Capabilities::REVIEW );
		$this->assertTrue( get_role( 'administrator' )->has_cap( Capabilities::MANAGE ) );
		$this->assertNotFalse( get_option( Plugin::VERSION_OPTION ) );
		update_option( 'sortcapy_settings', array( 'provider' => 'openrouter' ) );
		update_option( 'sortcapy_api_keys', array( 'openrouter' => array( 'ciphertext' => 'sc1:x' ) ), false );
		update_option( 'sortcapy_api_down_until', time() + 60, false );
		update_option( 'sortcapy_onboarding', 'done', false );
		set_transient( 'sortcapy_test', 'x' );
		$user = self::factory()->user->create();
		update_user_meta( $user, '_sortcapy_account', 'awaiting_approval' );
		update_user_meta( $user, '_sortcapy_registration', array( 'form' => 'wp-login' ) );
		update_user_meta( $user, 'sortcapy_setup_notice_dismissed', '1' );
		$post = self::factory()->post->create();
		update_post_meta( $post, '_sortcapy_held', '1' );
		$comment = self::factory()->comment->create( array( 'comment_post_ID' => $post ) );
		update_comment_meta( $comment, '_sortcapy_label', 'spam' );

		$this->uninstall();

		foreach ( wp_roles()->role_objects as $name => $role ) {
			foreach ( Capabilities::all() as $capability ) {
				$this->assertFalse( $role->has_cap( $capability ), "$name still has $capability" );
			}
		}
		$this->assertNull( get_role( Capabilities::INTEGRATION_ROLE ), 'The integration role is removed.' );
		$this->assertSame( array(), $this->leftovers(), 'Nothing named sortcapy is left in the database.' );
		global $wpdb;
		foreach ( array( 'sortcapy_decisions', 'sortcapy_feedback', 'sortcapy_jobs', 'sortcapy_items', 'sortcapy_itemmeta', 'sortcapy_shadow' ) as $table ) {
			$this->assertContains( $wpdb->prefix . $table, $drops, "$table is dropped." );
		}
	}

	public function test_uninstall_keeps_the_data_when_asked(): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		Plugin::instance()->activate();
		update_option( 'sortcapy_settings', array( Settings::ERASE_ON_UNINSTALL => false ) );
		$post = self::factory()->post->create();
		update_post_meta( $post, '_sortcapy_label', 'news' );
		wp_schedule_single_event( time() + 60, 'sortcapy_classify', array( 'comments', 1 ) );

		$this->uninstall();

		$this->assertTrue( get_role( 'administrator' )->has_cap( Capabilities::MANAGE ) );
		$this->assertNotFalse( get_option( 'sortcapy_settings' ) );
		$this->assertSame( 'news', get_post_meta( $post, '_sortcapy_label', true ) );
		global $wpdb;
		$this->assertSame( $wpdb->prefix . 'sortcapy_decisions', $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'sortcapy_decisions' ) ) );
		$this->assertFalse( wp_next_scheduled( 'sortcapy_classify', array( 'comments', 1 ) ), 'Scheduled work is removed in every case.' );
	}

	/**
	 * Runs uninstall.php the way uninstall_plugin() does.
	 */
	private function uninstall(): void {
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'sortcapy/sortcapy.php' );
		}
		include SORTCAPY_PATH . 'uninstall.php';
	}

	/**
	 * Options and meta keys whose name contains "sortcapy".
	 *
	 * @return list<string>
	 */
	private function leftovers(): array {
		global $wpdb;
		$like  = '%' . $wpdb->esc_like( 'sortcapy' ) . '%';
		$found = array();
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) ) as $name ) {
			$found[] = 'option ' . $name;
		}
		foreach ( array( $wpdb->usermeta, $wpdb->postmeta, $wpdb->commentmeta ) as $table ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core table names.
			foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$table} WHERE meta_key LIKE %s", $like ) ) as $key ) {
				$found[] = $table . ' ' . $key;
			}
		}
		return $found;
	}
}
