<?php
/**
 * WordPress Multisite: activation, new and deleted sites, background work,
 * privacy tools, uninstall and the network overview.
 *
 * Runs on a network (phpunit-integration-multisite.xml.dist, WP_MULTISITE=1).
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration\Multisite;

use SortCapy\Capabilities;
use SortCapy\Db\ItemRepository;
use SortCapy\Db\Migrator;
use SortCapy\Db\Schema;
use SortCapy\Installer;
use SortCapy\Plugin;
use SortCapy\Sources\Custom\DefinitionStore;
use WP_REST_Request;
use Yoast\WPTestUtils\WPIntegration\TestCase;

// phpcs:disable WordPress.DB -- Fixtures and checks in the plugin's own tables.

/**
 * The test framework turns CREATE TABLE into CREATE TEMPORARY TABLE inside
 * its transaction: the tables of the sites created here vanish after each
 * test, like the rest of their rows.
 *
 * @coversNothing
 */
final class NetworkTest extends TestCase {

	private const EMAIL = 'ada@example.org';

	/**
	 * DROP TABLE statements seen since record_drops().
	 *
	 * @var list<string>
	 */
	private array $drops = array();

	public function set_up(): void {
		parent::set_up();
		Plugin::instance()->container()->reset_all_resolved();
		Plugin::instance()->register_sources();
	}

	public function tear_down(): void {
		Plugin::instance()->container()->reset_all_resolved();
		parent::tear_down();
	}

	public function test_runs_on_a_network(): void {
		$this->assertTrue( is_multisite() );
	}

	public function test_network_activation_installs_every_site(): void {
		$sites = array( self::factory()->blog->create(), self::factory()->blog->create() );
		foreach ( $sites as $site ) {
			$this->on_site(
				$site,
				function (): void {
					$this->assertFalse( $this->installed(), 'Not installed before the network activation.' );
				}
			);
		}

		Plugin::instance()->activate( true );

		foreach ( array_merge( array( get_main_site_id() ), $sites ) as $site ) {
			$this->on_site(
				$site,
				function () use ( $site ): void {
					$this->assertTrue( $this->installed(), "Site $site has its tables." );
					$this->assertTrue( get_role( 'administrator' )->has_cap( Capabilities::MANAGE ), "Site $site administrators manage SortCapy." );
					$this->assertNotNull( get_role( Capabilities::INTEGRATION_ROLE ), "Site $site has the integration role." );
					$this->assertSame( SORTCAPY_VERSION, get_option( Plugin::VERSION_OPTION ) );
				}
			);
		}
	}

	public function test_a_fresh_site_gets_the_items_tables_in_one_pass(): void {
		$site = self::factory()->blog->create();
		$this->on_site(
			$site,
			function () use ( $site ): void {
				Plugin::instance()->container()->get( Installer::class )->install();
				$migrator = Plugin::instance()->container()->get( Migrator::class );
				$this->assertSame( Migrator::VERSION, $migrator->installed_version() );
				$this->assertTrue( $migrator->table_exists( Schema::items_table() ), "Site $site has sortcapy_items." );
				$this->assertTrue( $migrator->has_column( Schema::items_table(), 'submitted_by' ), "Site $site has schema 7." );
				$this->assertTrue( $migrator->has_column( Schema::item_meta_table(), 'sortcapy_item_id' ), "Site $site has sortcapy_itemmeta." );
				$this->assertNotNull( get_role( Capabilities::INTEGRATION_ROLE ) );
			}
		);
	}

	public function test_a_site_at_schema_6_gets_submitted_by_on_its_next_request(): void {
		global $wpdb;
		$site = self::factory()->blog->create();
		$this->on_site(
			$site,
			function () use ( $wpdb ): void {
				$installer = Plugin::instance()->container()->get( Installer::class );
				$migrator  = Plugin::instance()->container()->get( Migrator::class );
				$installer->install();
				// The site as lot 18 bis left it, with one item.
				$wpdb->query( 'ALTER TABLE ' . Schema::items_table() . ' DROP COLUMN submitted_by' );
				update_option( Migrator::OPTION, 6 );
				$wpdb->insert(
					Schema::items_table(),
					array(
						'source'     => 'custom_tickets',
						'text'       => 'Hello',
						'created_at' => '2026-11-09 10:00:00',
					)
				);
				$item = (int) $wpdb->insert_id;

				$installer->maybe_install();

				$this->assertSame( Migrator::VERSION, $migrator->installed_version() );
				$this->assertTrue( $migrator->has_column( Schema::items_table(), 'submitted_by' ) );
				$this->assertTrue( $migrator->table_exists( Schema::shadow_table() ), 'And the later steps: the shadow table (schema 8).' );
				$stored = Plugin::instance()->container()->get( ItemRepository::class )->get( $item );
				$this->assertNotNull( $stored );
				$this->assertSame( 0, $stored['submitted_by'], 'An item from before has no known sender.' );
			}
		);
	}

	public function test_a_site_past_the_first_batch_installs_itself_on_its_first_request(): void {
		$site = self::factory()->blog->create();

		$this->on_site(
			$site,
			function (): void {
				$installer = Plugin::instance()->container()->get( Installer::class );
				$installer->maybe_install();
				$this->assertTrue( $this->installed() );
				$this->assertTrue( get_role( 'administrator' )->has_cap( Capabilities::REVIEW ) );

				// Later requests leave the site owner's choices alone.
				get_role( 'administrator' )->remove_cap( Capabilities::REVIEW );
				$installer->maybe_install();
				$this->assertFalse( get_role( 'administrator' )->has_cap( Capabilities::REVIEW ) );
			}
		);
	}

	public function test_a_new_site_is_installed_while_sortcapy_is_network_active(): void {
		// A filter, not the option: the framework restores the hooks after
		// each test, while a network option would stay in the object cache.
		add_filter( 'pre_site_option_active_sitewide_plugins', static fn () => array( plugin_basename( SORTCAPY_FILE ) => time() ) );

		$site = self::factory()->blog->create();

		$this->on_site(
			$site,
			function (): void {
				$this->assertTrue( $this->installed() );
				$this->assertTrue( get_role( 'administrator' )->has_cap( Capabilities::MANAGE ) );
			}
		);
	}

	public function test_a_new_site_is_left_alone_otherwise(): void {
		$site = self::factory()->blog->create();

		$this->on_site(
			$site,
			function (): void {
				$this->assertFalse( $this->installed() );
				$this->assertFalse( get_role( 'administrator' )->has_cap( Capabilities::MANAGE ) );
			}
		);
	}

	public function test_a_deleted_site_drops_its_tables(): void {
		global $wpdb;
		$site = self::factory()->blog->create();
		$this->on_site( $site, static fn () => Plugin::instance()->container()->get( Installer::class )->install() );
		$this->record_drops();

		wp_delete_site( $site );

		foreach ( Schema::TABLES as $table ) {
			$this->assertContains( $wpdb->get_blog_prefix( $site ) . $table, $this->drops, "$table is dropped with the site." );
		}
	}

	public function test_action_scheduler_queues_are_per_site(): void {
		$site = self::factory()->blog->create();

		$this->on_site(
			$site,
			function (): void {
				$this->action_scheduler_tables();
				as_enqueue_async_action( 'sortcapy_test_per_site', array(), Plugin::ACTION_GROUP );
				$this->assertTrue( as_has_scheduled_action( 'sortcapy_test_per_site', null, Plugin::ACTION_GROUP ) );
			}
		);

		$this->assertFalse( as_has_scheduled_action( 'sortcapy_test_per_site', null, Plugin::ACTION_GROUP ), 'The main site does not see the action of another site.' );
	}

	public function test_network_deactivation_cancels_the_background_work_of_the_sites(): void {
		$site = self::factory()->blog->create();
		$this->on_site(
			$site,
			function (): void {
				$this->action_scheduler_tables();
				as_schedule_single_action( time() + HOUR_IN_SECONDS, 'sortcapy_test_deactivation', array(), Plugin::ACTION_GROUP );
			}
		);

		Plugin::instance()->deactivate( true );

		$this->on_site(
			$site,
			function (): void {
				$this->assertFalse( as_has_scheduled_action( 'sortcapy_test_deactivation', null, Plugin::ACTION_GROUP ) );
			}
		);
	}

	public function test_privacy_tools_erase_on_their_own_site_only(): void {
		$site = self::factory()->blog->create();
		$this->on_site( $site, static fn () => Plugin::instance()->container()->get( Installer::class )->install() );
		$this->assertGreaterThan( 0, $this->decision( 'comments', 'comment', $this->comment( self::EMAIL ) ) );

		$this->on_site(
			$site,
			function (): void {
				$this->decision( 'comments', 'comment', $this->comment( self::EMAIL ) );

				$erasers = apply_filters( 'wp_privacy_personal_data_erasers', array() );
				$erase   = call_user_func( $erasers['sortcapy']['callback'], self::EMAIL, 1 );
				$this->assertTrue( $erase['items_removed'] );
				$this->assertSame( 0, $this->count_decisions() );
			}
		);

		$this->assertSame( 1, $this->count_decisions(), 'The main site keeps its decision.' );
	}

	public function test_uninstall_erases_every_site_but_the_ones_that_keep_their_data(): void {
		$erased = self::factory()->blog->create();
		$kept   = self::factory()->blog->create();
		$user   = self::factory()->user->create();
		update_user_meta( $user, '_sortcapy_account', 'awaiting_approval' );
		$this->on_site(
			$erased,
			function (): void {
				Plugin::instance()->container()->get( Installer::class )->install();
				update_option( 'sortcapy_onboarding', 'done', false );
			}
		);
		$this->on_site(
			$kept,
			function (): void {
				Plugin::instance()->container()->get( Installer::class )->install();
				update_option( 'sortcapy_settings', array( 'erase_on_uninstall' => false ) );
			}
		);

		$this->uninstall();

		$this->on_site(
			$erased,
			function (): void {
				$this->assertFalse( get_option( 'sortcapy_onboarding' ) );
				$this->assertFalse( get_option( Plugin::VERSION_OPTION ) );
				$this->assertFalse( get_role( 'administrator' )->has_cap( Capabilities::MANAGE ) );
			}
		);
		$this->on_site(
			$kept,
			function (): void {
				$this->assertSame( SORTCAPY_VERSION, get_option( Plugin::VERSION_OPTION ) );
				$this->assertTrue( get_role( 'administrator' )->has_cap( Capabilities::MANAGE ) );
			}
		);
		$this->assertSame( 'awaiting_approval', get_user_meta( $user, '_sortcapy_account', true ), 'User meta is shared: a site keeps it.' );
	}

	public function test_uninstall_erases_the_shared_user_meta_when_no_site_keeps_its_data(): void {
		global $wpdb;
		$site = self::factory()->blog->create();
		$user = self::factory()->user->create();
		update_user_meta( $user, '_sortcapy_account', 'awaiting_approval' );
		$this->on_site( $site, static fn () => Plugin::instance()->container()->get( Installer::class )->install() );
		$this->record_drops();

		$this->uninstall();

		$this->assertSame( '', get_user_meta( $user, '_sortcapy_account', true ) );
		$this->assertContains( $wpdb->get_blog_prefix( $site ) . Schema::DECISIONS, $this->drops );
		$this->assertContains( $wpdb->get_blog_prefix( get_main_site_id() ) . Schema::DECISIONS, $this->drops );
	}

	public function test_the_network_overview_is_for_super_admins_only(): void {
		$site  = self::factory()->blog->create();
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		add_user_to_blog( $site, $admin, 'administrator' );
		wp_set_current_user( $admin );

		$response = rest_do_request( new WP_REST_Request( 'GET', '/sortcapy/v1/network/sites' ) );

		$this->assertSame( 403, $response->get_status() );
	}

	public function test_the_network_overview_lists_the_sites(): void {
		$site = self::factory()->blog->create( array( 'title' => 'Second site' ) );
		$this->on_site(
			$site,
			function (): void {
				Plugin::instance()->container()->get( Installer::class )->install();
				update_option( 'active_plugins', array( plugin_basename( SORTCAPY_FILE ) ) );
				$this->decision( 'comments', 'comment', $this->comment( self::EMAIL ), 'spam', 0.6, 'pending_review' );
				$this->decision( 'posts', 'post', self::factory()->post->create() );
			}
		);
		$quiet = self::factory()->blog->create( array( 'title' => 'Quiet site' ) );
		$super = self::factory()->user->create();
		grant_super_admin( $super );
		wp_set_current_user( $super );

		$response = rest_do_request( new WP_REST_Request( 'GET', '/sortcapy/v1/network/sites' ) );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 30, $data['days'] );
		$rows = array_column( $data['sites'], null, 'id' );
		$this->assertArrayHasKey( $site, $rows );
		$this->assertArrayHasKey( $quiet, $rows );

		$row = $rows[ $site ];
		$this->assertSame( 'Second site', $row['name'] );
		$this->assertTrue( $row['active'] );
		$this->assertTrue( $row['installed'] );
		$this->assertSame( 'openrouter', $row['provider']['id'] );
		$this->assertFalse( $row['has_key'] );
		$this->assertSame( 2, $row['decisions'] );
		$this->assertSame( 2, $row['sources'] );
		$this->assertSame( 1, $row['to_review'] );
		$this->assertStringContainsString( 'admin.php?page=sortcapy', $row['admin_url'] );

		$this->assertFalse( $rows[ $quiet ]['active'] );
		$this->assertFalse( $rows[ $quiet ]['installed'] );
		$this->assertNull( $rows[ $quiet ]['provider'] );
		$this->assertSame( (string) ( count( $data['sites'] ) ), $response->get_headers()['X-WP-Total'] );
	}

	public function test_custom_sources_and_their_items_belong_to_their_site(): void {
		global $wpdb;
		$site = self::factory()->blog->create( array( 'title' => 'Help desk' ) );
		$item = 0;
		$this->on_site(
			$site,
			function () use ( &$item, $site, $wpdb ): void {
				Plugin::instance()->container()->get( Installer::class )->install();
				update_option( 'active_plugins', array( plugin_basename( SORTCAPY_FILE ) ) );
				Plugin::instance()->container()->get( DefinitionStore::class )->create(
					array(
						'name'         => 'Tickets',
						'instructions' => 'Sort this ticket.',
					),
					array()
				);
				$item = Plugin::instance()->container()->get( ItemRepository::class )->insert( 'custom_tickets', 'T-1', 'My invoice is wrong.', array() );
				$this->assertSame( $wpdb->get_blog_prefix( $site ) . Schema::ITEM_META, $wpdb->sortcapy_itemmeta, 'The item meta table follows switch_to_blog().' );
				update_metadata( Schema::ITEM_TYPE, $item, '_sortcapy_status', 'auto' );
				$this->decision( 'custom_tickets', Schema::ITEM_TYPE, $item );
			}
		);

		$this->assertSame( array(), Plugin::instance()->container()->get( DefinitionStore::class )->all(), 'The main site has no custom source.' );
		$this->assertSame( $wpdb->prefix . Schema::ITEM_META, $wpdb->sortcapy_itemmeta );
		$this->on_site(
			$site,
			function () use ( $item ): void {
				$this->assertArrayHasKey( 'custom_tickets', Plugin::instance()->container()->get( DefinitionStore::class )->all() );
				$this->assertSame( 'My invoice is wrong.', Plugin::instance()->container()->get( ItemRepository::class )->get( $item )['text'] );
				$this->assertSame( 'auto', get_metadata( Schema::ITEM_TYPE, $item, '_sortcapy_status', true ) );
			}
		);

		// The network screen counts the custom Source like any other.
		$super = self::factory()->user->create();
		grant_super_admin( $super );
		wp_set_current_user( $super );
		$rows = array_column( rest_do_request( new WP_REST_Request( 'GET', '/sortcapy/v1/network/sites' ) )->get_data()['sites'], null, 'id' );
		$this->assertSame( 1, $rows[ $site ]['decisions'] );
		$this->assertSame( 1, $rows[ $site ]['sources'] );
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

	private function installed(): bool {
		$migrator = Plugin::instance()->container()->get( Migrator::class );
		return $migrator->installed_version() >= Migrator::VERSION && $migrator->table_exists( Schema::decisions_table() );
	}

	/**
	 * Action Scheduler creates its tables on a site's first request: the sites
	 * created by a test never had one.
	 */
	private function action_scheduler_tables(): void {
		( new \ActionScheduler_StoreSchema() )->register_tables( true );
		( new \ActionScheduler_LoggerSchema() )->register_tables( true );
	}

	/**
	 * Records the DROP TABLE statements in $drops (the framework only drops
	 * temporary tables).
	 */
	private function record_drops(): void {
		$this->drops = array();
		add_filter(
			'query',
			function ( $query ) {
				if ( is_string( $query ) && 1 === preg_match( '/^DROP .*TABLE IF EXISTS `?([^`\s]+)`?/', $query, $match ) ) {
					$this->drops[] = $match[1];
				}
				return $query;
			}
		);
	}

	private function uninstall(): void {
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'sortcapy/sortcapy.php' );
		}
		include SORTCAPY_PATH . 'uninstall.php';
	}

	private function comment( string $email ): int {
		return self::factory()->comment->create(
			array(
				'comment_post_ID'      => self::factory()->post->create(),
				'comment_author_email' => $email,
			)
		);
	}

	private function decision( string $source, string $type, int $object_id, string $label = 'genuine', float $confidence = 0.9, string $status = 'auto' ): int {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'sortcapy_decisions',
			array(
				'source'         => $source,
				'object_type'    => $type,
				'object_id'      => $object_id,
				'prompt_version' => 'test',
				'answers'        => '{}',
				'label'          => $label,
				'confidence'     => $confidence,
				'provider'       => 'openrouter',
				'model'          => 'typesafe/jev-1.14',
				'status'         => $status,
				'created_at'     => current_time( 'mysql', true ),
			)
		);
		return (int) $wpdb->insert_id;
	}

	private function count_decisions(): int {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}sortcapy_decisions" );
	}
}
