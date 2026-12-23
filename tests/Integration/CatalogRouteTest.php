<?php
/**
 * SortCapy > Catalog: the REST route and the installed Source plugins.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use ExampleSourceForSortCapy\Guestbook_Source;
use SortCapy\Catalog\Catalog;
use SortCapy\Catalog\SourcePlugins;
use SortCapy\Plugin;
use SortCapy\Sources\Comments\CommentsSource;
use SortCapy\Sources\Registry;
use WP_REST_Request;
use Yoast\WPTestUtils\WPIntegration\TestCase;

/**
 * @covers \SortCapy\Rest\CatalogController
 * @covers \SortCapy\Catalog\SourcePlugins
 * @covers \SortCapy\Catalog\Catalog
 */
final class CatalogRouteTest extends TestCase {

	private const EXAMPLE = 'example-source-for-sortcapy/example-source-for-sortcapy.php';

	/**
	 * Active plugins of the test site before the test.
	 *
	 * @var mixed
	 */
	private $active;

	public function set_up(): void {
		parent::set_up();
		$this->active = get_option( 'active_plugins' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		get_role( 'administrator' )->add_cap( 'manage_sortcapy' );
		wp_get_current_user()->get_role_caps();
		wp_cache_delete( 'plugins', 'plugins' );
	}

	public function tear_down(): void {
		update_option( 'active_plugins', $this->active );
		wp_cache_delete( 'plugins', 'plugins' );
		Plugin::instance()->container()->reset_replacements();
		parent::tear_down();
	}

	/**
	 * GET /sortcapy/v1/catalog.
	 *
	 * @return array<string, mixed>
	 */
	private function catalog( int $status = 200 ): array {
		$response = rest_do_request( new WP_REST_Request( 'GET', '/sortcapy/v1/catalog' ) );
		$this->assertSame( $status, $response->get_status() );
		return (array) $response->get_data();
	}

	/**
	 * Entries added with the public filter.
	 *
	 * @param list<array<string, mixed>> $entries Entries.
	 */
	private function add_entries( array $entries ): void {
		add_filter( Catalog::FILTER, static fn ( array $shipped ): array => array_merge( $shipped, $entries ) );
	}

	public function test_only_users_who_manage_sortcapy_see_the_catalog(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->catalog( 403 );
	}

	public function test_the_shipped_catalog_is_empty_and_says_what_the_user_may_do(): void {
		$data = $this->catalog();

		$this->assertSame( array(), $data['entries'], 'No third-party Source is published yet.' );
		$this->assertGreaterThanOrEqual( 15, $data['built_in'] );
		$this->assertSame( SORTCAPY_API_VERSION, $data['api_version'] );
		$this->assertSame(
			array(
				'can_install'       => true,
				'can_activate'      => true,
				'file_mods_allowed' => true,
				'multisite'         => false,
			),
			$data['permissions']
		);
	}

	public function test_entries_carry_their_install_state(): void {
		// The list of installed plugins WordPress reads, whatever this site has.
		$headers = array_fill_keys( array( 'Name', 'Version', 'Description', 'Author', 'RequiresPlugins' ), '' );
		wp_cache_set(
			'plugins',
			array(
				'' => array(
					'flamingo/flamingo.php'                => array( 'Name' => 'Flamingo' ) + $headers,
					'contact-form-7/wp-contact-form-7.php' => array( 'Name' => 'Contact Form 7' ) + $headers,
				),
			),
			'plugins'
		);
		update_option( 'active_plugins', array( 'flamingo/flamingo.php' ) );
		$this->add_entries(
			array(
				array(
					'slug'            => 'flamingo',
					'name'            => 'Flamingo',
					'description'     => 'An installed and active plugin.',
					'author'          => 'Takayuki Miyoshi',
					'integrates_with' => array(
						array(
							'name' => 'Contact Form 7',
							'slug' => 'contact-form-7',
						),
						array( 'name' => 'Acme Pro' ),
					),
				),
				array(
					'slug'        => 'contact-form-7',
					'name'        => 'Contact Form 7',
					'description' => 'An installed, inactive plugin.',
					'author'      => 'Takayuki Miyoshi',
				),
				array(
					'slug'        => 'not-on-this-site',
					'name'        => 'Not installed',
					'description' => 'A plugin this site does not have.',
					'author'      => 'Nobody',
					'min_api'     => '99.0',
				),
				array(
					'slug'        => 'https://example.com/plugin.zip',
					'name'        => 'Refused',
					'description' => 'Not a slug: left out.',
					'author'      => 'Nobody',
				),
			)
		);

		$entries = array_column( $this->catalog()['entries'], null, 'slug' );

		$this->assertSame( array( 'flamingo', 'contact-form-7', 'not-on-this-site' ), array_keys( $entries ) );
		$this->assertSame( 'active', $entries['flamingo']['state'] );
		$this->assertSame( 'flamingo/flamingo', $entries['flamingo']['plugin'], 'The identifier of /wp/v2/plugins.' );
		$this->assertSame( 'https://wordpress.org/plugins/flamingo/', $entries['flamingo']['url'] );
		$this->assertSame(
			array(
				array(
					'name'  => 'Contact Form 7',
					'slug'  => 'contact-form-7',
					'state' => 'inactive',
				),
				array(
					'name'  => 'Acme Pro',
					'slug'  => '',
					'state' => '',
				),
			),
			$entries['flamingo']['integrates_with']
		);
		$this->assertTrue( $entries['flamingo']['api_ok'] );
		$this->assertSame( 'inactive', $entries['contact-form-7']['state'] );
		$this->assertSame( 'not_installed', $entries['not-on-this-site']['state'] );
		$this->assertSame( '', $entries['not-on-this-site']['plugin'] );
		$this->assertFalse( $entries['not-on-this-site']['api_ok'] );
	}

	public function test_disallow_file_mods_turns_installation_off(): void {
		add_filter( 'file_mod_allowed', '__return_false' );

		$permissions = $this->catalog()['permissions'];

		$this->assertFalse( $permissions['can_install'] );
		$this->assertFalse( $permissions['file_mods_allowed'] );
		$this->assertTrue( $permissions['can_activate'] );
	}

	public function test_the_example_plugin_is_listed_as_an_installed_source_plugin(): void {
		$installed = array_column( $this->catalog()['installed'], null, 'plugin' );

		$this->assertArrayHasKey( 'example-source-for-sortcapy/example-source-for-sortcapy', $installed, 'It declares Requires Plugins: sortcapy.' );
		$example = $installed['example-source-for-sortcapy/example-source-for-sortcapy'];
		$this->assertSame( 'Example Source for SortCapy', $example['name'] );
		$this->assertSame( 'inactive', $example['state'] );
		$this->assertSame( array(), $example['sources'] );
		$this->assertFalse( $example['listed'] );
		$this->assertArrayNotHasKey( 'sortcapy/sortcapy', $installed, 'SortCapy itself is not a Source plugin.' );
	}

	public function test_sources_and_refusals_are_tied_to_their_plugin(): void {
		require_once WP_PLUGIN_DIR . '/example-source-for-sortcapy/includes/class-guestbook.php';
		require_once WP_PLUGIN_DIR . '/example-source-for-sortcapy/includes/class-guestbook-source.php';
		update_option( 'active_plugins', array( self::EXAMPLE ) );

		$registry = new Registry();
		$registry->add( new CommentsSource() );
		$this->assertTrue( $registry->add( new Guestbook_Source() ) );
		$this->assertFalse( $registry->add( new Guestbook_Source() ), 'A second Source with the same identifier is refused.' );
		$plugins = new SourcePlugins( $registry, new Catalog() );

		$installed = array_column( $plugins->installed(), null, 'plugin' );

		$example = $installed['example-source-for-sortcapy/example-source-for-sortcapy'];
		$this->assertSame( 'active', $example['state'] );
		$this->assertSame(
			array(
				array(
					'id'        => 'example_guestbook',
					'label'     => 'Guestbook (example)',
					'available' => true,
					'missing'   => array(),
				),
			),
			$example['sources']
		);
		$this->assertCount( 1, $example['rejected'] );
		$this->assertStringContainsString( 'example_guestbook', $example['rejected'][0]['reason'] );
		$this->assertSame( 1, $plugins->built_in(), 'Only SortCapy\'s own Sources count as built in.' );
	}
}
