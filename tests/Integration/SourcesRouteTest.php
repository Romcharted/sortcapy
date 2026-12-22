<?php
/**
 * Sources REST routes.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Sources\Category;
use SortCapy\Sources\Hook;
use SortCapy\Sources\Item;
use SortCapy\Sources\Registry;
use SortCapy\Sources\Requirement;
use SortCapy\Sources\SourceSettingsStore;
use SortCapy\Tests\Integration\Support\SourceTestCase;
use WP_REST_Request;

require_once __DIR__ . '/Support/SourceTestCase.php';

/**
 * @covers \SortCapy\Rest\SourcesController
 * @covers \SortCapy\Sources\SourceSettingsStore
 * @covers \SortCapy\Sources\Registry
 */
final class SourcesRouteTest extends SourceTestCase {

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		get_role( 'administrator' )->add_cap( 'manage_sortcapy' );
		wp_get_current_user()->get_role_caps();
	}

	/**
	 * @param array<string, mixed> $body Body.
	 * @return \WP_REST_Response
	 */
	private function request( string $method, string $path, array $body = array() ) {
		$request = new WP_REST_Request( $method, '/sortcapy/v1' . $path );
		foreach ( $body as $name => $value ) {
			$request->set_param( $name, $value );
		}
		return rest_do_request( $request );
	}

	public function test_default_category_names_follow_the_language_and_the_owners_are_kept(): void {
		$french = static fn ( string $translation, string $text, string $domain ): string => 'sortcapy' === $domain && 'Legitimate' === $text ? 'Légitime' : $translation;
		$read   = fn (): array => array_column( $this->request( 'GET', '/sources' )->get_data()['sources'], 'settings', 'id' )['comments']['categories'];
		$labels = static fn (): array => array_column( $read(), 'label' );

		add_filter( 'gettext', $french, 10, 3 );
		$categories = $read();
		$this->assertSame( 'Légitime', $categories[0]['label'] );
		$categories[1]['label'] = 'Publicité';
		$this->assertSame( 200, $this->request( 'POST', '/sources/comments', array( 'categories' => $categories ) )->get_status() );
		$this->assertSame( array( 'Légitime', 'Publicité' ), array_slice( $labels(), 0, 2 ) );
		remove_filter( 'gettext', $french, 10 );

		$this->assertSame( array( 'Legitimate', 'Publicité' ), array_slice( $labels(), 0, 2 ), 'A name left as it was follows the language; the one typed does not change.' );
	}

	public function test_the_list_describes_every_source(): void {
		$response = $this->request( 'GET', '/sources' );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertTrue( $data['has_key'] );
		$ids = array_column( $data['sources'], 'id' );
		$this->assertContains( 'comments', $ids );
		$this->assertContains( 'woocommerce_reviews', $ids );

		$comments = $data['sources'][ array_search( 'comments', $ids, true ) ];
		$this->assertFalse( $comments['enabled'], 'Disabled by default: nothing is sent before the owner turns a source on.' );
		$this->assertTrue( $comments['available'] );
		$this->assertSame( 0.85, $comments['settings']['auto_threshold'] );
		$this->assertSame( 0.6, $comments['settings']['review_floor'] );
		$this->assertSame( array( 'ham', 'spam', 'toxic' ), array_column( $comments['settings']['categories'], 'id' ) );
		$this->assertSame( array( 'approve', 'hold', 'spam', 'trash' ), array_column( $comments['outcomes'], 'id' ) );
	}

	public function test_sources_come_forms_first_with_their_group(): void {
		$data = $this->request( 'GET', '/sources' )->get_data();

		$core = array( 'cf7', 'wpforms', 'fluentforms', 'forminator', 'ninja_forms', 'formidable', 'comments', 'woocommerce_reviews', 'registrations', 'forums', 'activity', 'bp_signups', 'posts', 'products', 'orders' );
		$this->assertSame( $core, array_values( array_intersect( array_column( $data['sources'], 'id' ), $core ) ) );

		$groups = array_column( $data['sources'], 'group', 'id' );
		$this->assertSame( 'forms', $groups['cf7'] );
		$this->assertSame( 'forms', $groups['formidable'] );
		$this->assertSame( 'comments', $groups['woocommerce_reviews'] );
		$this->assertSame( 'community', $groups['bp_signups'] );
		$this->assertSame( 'community', $groups['registrations'] );
		$this->assertSame( 'more', $groups['orders'] );
		$this->assertSame( 'more', $groups['posts'] );
	}

	public function test_update_and_reset(): void {
		$sources      = array_column( $this->request( 'GET', '/sources' )->get_data()['sources'], null, 'id' );
		$categories   = $sources['comments']['settings']['categories'];
		$categories[] = array(
			'id'          => 'promo',
			'label'       => 'Self-promotion',
			'description' => 'The author promotes their own product or site.',
			'action'      => 'hold',
		);

		$response = $this->request(
			'POST',
			'/sources/comments',
			array(
				'enabled'        => true,
				'auto_threshold' => 0.9,
				'review_floor'   => 0.5,
				'categories'     => $categories,
			)
		);

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertTrue( $response->get_data()['enabled'] );
		$this->assertSame( 0.9, $response->get_data()['settings']['auto_threshold'] );
		$this->assertSame( 'promo', $response->get_data()['settings']['categories'][3]['id'] );

		$reset = $this->request( 'POST', '/sources/comments/reset' )->get_data();
		$this->assertTrue( $reset['enabled'], 'Reset keeps the switch.' );
		$this->assertSame( 0.85, $reset['settings']['auto_threshold'] );
		$this->assertCount( 3, $reset['settings']['categories'] );
	}

	/**
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function invalid_bodies(): array {
		$one = array(
			array(
				'id'          => 'ham',
				'label'       => 'Ham',
				'description' => 'Fine.',
				'action'      => 'approve',
			),
		);
		return array(
			'floor above auto'   => array(
				array(
					'auto_threshold' => 0.5,
					'review_floor'   => 0.7,
				),
			),
			'out of range'       => array( array( 'auto_threshold' => 1.5 ) ),
			'one category'       => array( array( 'categories' => $one ) ),
			'duplicate id'       => array( array( 'categories' => array( $one[0], $one[0] ) ) ),
			'unknown action'     => array( array( 'categories' => array( $one[0], array( 'action' => 'delete' ) + $one[0] ) ) ),
			'invalid identifier' => array( array( 'categories' => array( $one[0], array( 'id' => 'Not Valid' ) + $one[0] ) ) ),
		);
	}

	/**
	 * @dataProvider invalid_bodies
	 * @param array<string, mixed> $body Body.
	 */
	public function test_invalid_settings_are_refused( array $body ): void {
		$response = $this->request( 'POST', '/sources/comments', $body );

		$this->assertSame( 400, $response->get_status() );
		$this->assertFalse( get_option( SourceSettingsStore::OPTION ) );
	}

	public function test_an_unknown_source_is_404(): void {
		$this->assertSame( 404, $this->request( 'POST', '/sources/nope', array( 'enabled' => true ) )->get_status() );
	}

	public function test_a_source_whose_plugin_is_missing_cannot_be_enabled(): void {
		$missing = new class() extends \SortCapy\Sources\Comments\CommentsSource {
			public function id(): string {
				return 'missing_forms';
			}
			public function requires(): array {
				return array( new Requirement( 'class', 'Sortcapy_Missing_Forms_Plugin', 'Missing Forms' ) );
			}
		};
		$this->container_get( Registry::class )->add( $missing );

		$listed = array_values( array_filter( $this->request( 'GET', '/sources' )->get_data()['sources'], static fn ( $s ) => 'missing_forms' === $s['id'] ) );
		$this->assertFalse( $listed[0]['available'] );
		$this->assertSame( 'Missing Forms', $listed[0]['missing'][0]['plugin'] );
		$this->assertStringContainsString( 'Requires Missing Forms', $listed[0]['missing'][0]['message'] );

		$this->assertSame( 409, $this->request( 'POST', '/sources/missing_forms', array( 'enabled' => true ) )->get_status() );
	}

	public function test_a_source_needing_a_newer_api_is_rejected(): void {
		$future   = new class() extends \SortCapy\Sources\Comments\CommentsSource {
			public function id(): string {
				return 'future';
			}
			public function min_core_version(): string {
				return '2';
			}
		};
		$registry = $this->container_get( Registry::class );
		$this->assertFalse( $registry->add( $future ) );

		$rejected = $this->request( 'GET', '/sources' )->get_data()['rejected'];
		$this->assertSame( 'future', end( $rejected )['id'] );
		$this->assertStringContainsString( 'version 2', end( $rejected )['reason'] );
	}

	public function test_routes_require_manage_sortcapy(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( 403, $this->request( 'GET', '/sources' )->get_status() );
		$this->assertSame( 403, $this->request( 'POST', '/sources/comments', array( 'enabled' => true ) )->get_status() );
	}
}
