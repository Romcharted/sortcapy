<?php
/**
 * Source fields and derived categories over REST (Source API 1.2).
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Sources\SourceSettingsStore;
use SortCapy\Tests\Integration\Support\SourceTestCase;
use WP_REST_Request;

require_once __DIR__ . '/Support/SourceTestCase.php';

/**
 * @covers \SortCapy\Rest\SourcesController
 * @covers \SortCapy\Sources\SourceSettingsStore
 */
final class SourceFieldsRouteTest extends SourceTestCase {

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		get_role( 'administrator' )->add_cap( 'manage_sortcapy' );
		wp_get_current_user()->get_role_caps();
		self::factory()->category->create( array( 'name' => 'Recipes' ) );
	}

	/**
	 * @param array<string, mixed> $body Parameters.
	 */
	private function request( string $method, string $path, array $body = array() ): \WP_REST_Response {
		$request = new WP_REST_Request( $method, '/sortcapy/v1' . $path );
		foreach ( $body as $name => $value ) {
			$request->set_param( $name, $value );
		}
		return rest_do_request( $request );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function source( string $id ): array {
		$sources = $this->request( 'GET', '/sources' )->get_data()['sources'];
		return $sources[ array_search( $id, array_column( $sources, 'id' ), true ) ];
	}

	public function test_the_posts_source_describes_its_fields_and_its_terms(): void {
		$posts = $this->source( 'posts' );

		$this->assertFalse( $posts['categories_editable'] );
		// The "Send images" group follows the Source's own fields (lot 20.3).
		$this->assertSame( array( 'post_type', 'taxonomies', 'term_choice', 'meta_fields', 'mode', 'hold', 'editor', 'text_max', 'images', 'images_max', 'images_side' ), array_column( $posts['fields'], 'id' ) );
		// The block editor panel (lot 20.4) is on by default.
		$this->assertSame( array( 'toggle', true ), array( $posts['fields'][6]['type'], $posts['fields'][6]['default'] ) );
		$this->assertFalse( $posts['fields'][8]['default'], 'Images are off by default.' );
		$this->assertSame( array( 1, '768' ), array( $posts['fields'][9]['default'], $posts['fields'][10]['default'] ) );
		$this->assertSame( array( 'number', 200, 58000 ), array( $posts['fields'][7]['type'], $posts['fields'][7]['min'], $posts['fields'][7]['max'] ) );
		$this->assertSame( 'post_type', $posts['fields'][1]['depends_on'] );
		$this->assertSame( array( 'flat', 'hierarchical' ), array_column( $posts['fields'][2]['choices'], 'value' ) );
		$this->assertSame( array( 'multiselect', 'post_type', 0 ), array( $posts['fields'][3]['type'], $posts['fields'][3]['depends_on'], $posts['fields'][3]['min'] ) );
		$this->assertContains( 'post', array_column( $posts['fields'][0]['choices'], 'value' ) );
		$this->assertNotContains( 'attachment', array_column( $posts['fields'][0]['choices'], 'value' ) );
		$this->assertSame( array( 'Recipes', 'None of these' ), array_column( $posts['settings']['categories'], 'label' ) );
		$this->assertEquals(
			(object) array(
				'post_type'   => 'post',
				'taxonomies'  => array( 'category' ),
				'term_choice' => 'flat',
				'meta_fields' => array(),
				'mode'        => 'suggest',
				'hold'        => false,
				'text_max'    => 2000,
				'images'      => false,
				'images_max'  => 1,
				'images_side' => '768',
				'editor'      => true,
			),
			$posts['settings']['options']
		);

		$registrations = $this->source( 'registrations' );
		$this->assertTrue( $registrations['categories_editable'] );
		$this->assertSame( array(), $registrations['fields'] );
	}

	public function test_options_are_saved_and_validated(): void {
		$saved = $this->request(
			'POST',
			'/sources/posts',
			array(
				'options' => array(
					'taxonomies' => array( 'category', 'post_tag' ),
					'mode'       => 'assign',
				),
			)
		);
		$this->assertSame( 200, $saved->get_status() );
		$this->assertSame( array( 'category', 'post_tag' ), get_option( SourceSettingsStore::OPTION )['posts']['options']['taxonomies'] );
		$this->assertSame( 'assign', $saved->get_data()['settings']['categories'][0]['action'], 'Derived categories follow the mode.' );

		$invalid = $this->request( 'POST', '/sources/posts', array( 'options' => array( 'mode' => 'delete' ) ) );
		$this->assertSame( 400, $invalid->get_status() );
		$this->assertSame( 'sortcapy_invalid_source_settings', $invalid->as_error()->get_error_code() );
	}

	public function test_categories_sent_for_the_posts_source_are_ignored(): void {
		$response = $this->request(
			'POST',
			'/sources/posts',
			array(
				'categories' => array(
					array(
						'id'          => 'a',
						'label'       => 'A',
						'description' => 'A.',
						'action'      => 'assign',
					),
					array(
						'id'          => 'b',
						'label'       => 'B',
						'description' => 'B.',
						'action'      => 'assign',
					),
				),
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'Recipes', 'None of these' ), array_column( $response->get_data()['settings']['categories'], 'label' ) );
	}

	public function test_reset_restores_the_default_fields(): void {
		$this->request( 'POST', '/sources/posts', array( 'options' => array( 'hold' => true ) ) );

		$reset = $this->request( 'POST', '/sources/posts/reset' );

		$this->assertFalse( $reset->get_data()['settings']['options']->hold );
	}
}
