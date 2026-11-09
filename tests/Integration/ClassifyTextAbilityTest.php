<?php
/**
 * The sortcapy/classify-text ability.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use InvalidArgumentException;
use SortCapy\Abilities\ClassifyText;
use SortCapy\Capabilities;
use SortCapy\Db\Schema;
use SortCapy\Jev\ProviderId;
use SortCapy\Settings\ApiKeyStore;
use SortCapy\Settings\Settings;
use SortCapy\Tests\Integration\Support\FakeHttp;
use SortCapy\Tests\Integration\Support\SourceTestCase;
use WP_Error;
use WP_REST_Request;

require_once __DIR__ . '/Support/SourceTestCase.php';

// phpcs:disable WordPress.DB -- Counting rows of the plugin's own tables.

/**
 * @covers \SortCapy\Abilities\ClassifyText
 */
final class ClassifyTextAbilityTest extends SourceTestCase {

	private const TEXT = 'Cheap watches at unbeatable prices, click here now!';

	private int $admin;

	public function set_up(): void {
		parent::set_up();
		get_role( 'administrator' )->add_cap( Capabilities::MANAGE );
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->enable( 'comments' );
	}

	public function test_it_is_registered_as_documented(): void {
		$this->assertTrue( wp_has_ability( ClassifyText::NAME ) );
		$ability = wp_get_ability( ClassifyText::NAME );
		$this->assertNotNull( $ability );
		$this->assertSame( ClassifyText::CATEGORY, $ability->get_category() );
		$meta = $ability->get_meta();
		$this->assertSame(
			array(
				'readonly'    => false,
				'destructive' => false,
				'idempotent'  => true,
			),
			$meta['annotations']
		);
		$this->assertTrue( $meta['show_in_rest'] );
		$this->assertTrue( $meta['mcp']['public'] );
		$this->assertTrue( wp_has_ability_category( ClassifyText::CATEGORY ) );
	}

	public function test_only_users_who_manage_sortcapy_may_run_it(): void {
		$ability = wp_get_ability( ClassifyText::NAME );
		$editor  = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );
		$this->assertFalse( $ability->check_permissions( array( 'text' => self::TEXT ) ) );
		$this->assertCount( 0, $this->http->requests );

		wp_set_current_user( $this->admin );
		$this->assertTrue( $ability->check_permissions( array( 'text' => self::TEXT ) ) );
	}

	public function test_it_classifies_with_a_source_and_stores_nothing(): void {
		wp_set_current_user( $this->admin );
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.97, array( 'ham' => 0.03 ) ) );
		$before  = $this->counts();
		$options = $this->options_with_text();

		$result = wp_get_ability( ClassifyText::NAME )->execute(
			array(
				'text'   => self::TEXT,
				'source' => 'comments',
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'spam', $result['label'] );
		$this->assertSame( 0.97, $result['confidence'] );
		$this->assertSame( 'auto', $result['status'] );
		$this->assertSame( 'spam', $result['action'] );
		$this->assertSame( 'comments', $result['source'] );
		$this->assertSame( 'typesafe/jev-1.14-20261014', $result['model'] );
		$this->assertSame( 13020, $result['cost_nanos'] );

		$state = $this->sent_state();
		$this->assertSame( self::TEXT, $state['text'] );
		$this->assertSame( 'comment', $state['type'] );
		$this->assertArrayHasKey( 'site_language', $state );
		$this->assertCount( 3, $state, 'Only the text, the type and the site language are sent.' );

		$this->assertSame( $before, $this->counts(), 'No decision, feedback or statistics row.' );
		$this->assertSame( $options, $this->options_with_text(), 'The text is stored nowhere.' );
	}

	public function test_it_classifies_into_ad_hoc_categories(): void {
		wp_set_current_user( $this->admin );
		$this->http->respond( 200, FakeHttp::choice_body( 'question', 0.88, array( 'complaint' => 0.12 ) ) );

		$result = wp_get_ability( ClassifyText::NAME )->execute(
			array(
				'text'       => 'When does the shop open on Sunday?',
				'categories' => array(
					array(
						'id'          => 'question',
						'description' => 'The customer asks something.',
					),
					array(
						'id'          => 'complaint',
						'description' => 'The customer is unhappy.',
					),
				),
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'question', $result['label'] );
		$this->assertNull( $result['status'], 'No source: no threshold to apply.' );
		$body = $this->http->sent_body();
		$this->assertSame( ClassifyText::DEFAULT_INSTRUCTIONS, $body['questions']['category']['instructions'] );
		$this->assertSame( array( 'text', 'site_language' ), array_keys( $body['state'] ) );
	}

	public function test_ad_hoc_categories_are_checked_like_a_sources(): void {
		$cases = array(
			'one category'     => array(
				array(
					'id'          => 'a',
					'description' => 'A',
				),
			),
			'identifier'       => array(
				array(
					'id'          => 'Not a slug',
					'description' => 'A',
				),
				array(
					'id'          => 'b',
					'description' => 'B',
				),
			),
			'duplicate'        => array(
				array(
					'id'          => 'a',
					'description' => 'A',
				),
				array(
					'id'          => 'a',
					'description' => 'B',
				),
			),
			'description'      => array(
				array(
					'id'          => 'a',
					'description' => '',
				),
				array(
					'id'          => 'b',
					'description' => 'B',
				),
			),
			'description long' => array(
				array(
					'id'          => 'a',
					'description' => str_repeat( 'x', 501 ),
				),
				array(
					'id'          => 'b',
					'description' => 'B',
				),
			),
		);
		foreach ( $cases as $name => $categories ) {
			try {
				ClassifyText::ad_hoc_questions( $categories, null );
				$this->fail( $name );
			} catch ( InvalidArgumentException $error ) {
				$this->assertNotSame( '', $error->getMessage(), $name );
			}
		}

		$this->expectException( InvalidArgumentException::class );
		ClassifyText::ad_hoc_questions(
			array(
				array(
					'id'          => 'a',
					'description' => 'A',
				),
				array(
					'id'          => 'b',
					'description' => 'B',
				),
			),
			str_repeat( 'x', ClassifyText::INSTRUCTIONS_MAX + 1 )
		);
	}

	public function test_a_source_or_categories_but_not_both(): void {
		wp_set_current_user( $this->admin );
		$result = wp_get_ability( ClassifyText::NAME )->execute( array( 'text' => self::TEXT ) );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'sortcapy_source_or_categories', $result->get_error_code() );
		$this->assertCount( 0, $this->http->requests );
	}

	public function test_demo_mode_answers_a_clear_error_and_no_simulated_result(): void {
		wp_set_current_user( $this->admin );
		// The demo mode needs a site without key.
		$this->container_get( ApiKeyStore::class )->delete( ProviderId::OpenRouter );
		$this->container_get( Settings::class )->update_data( null, true );

		$result = wp_get_ability( ClassifyText::NAME )->execute(
			array(
				'text'   => self::TEXT,
				'source' => 'comments',
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'sortcapy_demo_mode', $result->get_error_code() );
		$this->assertCount( 0, $this->http->requests );
	}

	public function test_a_provider_error_is_a_wp_error(): void {
		wp_set_current_user( $this->admin );
		$this->http->respond( 401, '{"error":{"message":"invalid key"}}' );

		$result = wp_get_ability( ClassifyText::NAME )->execute(
			array(
				'text'   => self::TEXT,
				'source' => 'comments',
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'sortcapy_authentication', $result->get_error_code() );
		$this->assertStringNotContainsString( self::TEXT, $result->get_error_message() );
	}

	public function test_the_rest_api_runs_it_with_post_only(): void {
		wp_set_current_user( $this->admin );
		$this->http->respond( 200, FakeHttp::choice_body( 'ham', 0.91 ) );
		$route = '/wp-abilities/v1/abilities/' . ClassifyText::NAME . '/run';

		$post = new WP_REST_Request( 'POST', $route );
		$post->set_header( 'Content-Type', 'application/json' );
		$post->set_body(
			(string) wp_json_encode(
				array(
					'input' => array(
						'text'   => 'Thanks for the recipe!',
						'source' => 'comments',
					),
				)
			)
		);
		$response = rest_do_request( $post );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'ham', $response->get_data()['label'] );

		$get = new WP_REST_Request( 'GET', $route );
		$get->set_query_params( array( 'input' => array( 'text' => 'x' ) ) );
		$response = rest_do_request( $get );
		$this->assertSame( 405, $response->get_status() );
	}

	/**
	 * Rows of the four SortCapy tables.
	 *
	 * @return array<string, int>
	 */
	private function counts(): array {
		global $wpdb;
		$counts = array();
		foreach ( array( Schema::decisions_table(), Schema::feedback_table(), Schema::jobs_table(), Schema::stats_daily_table() ) as $table ) {
			$counts[ $table ] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		}
		return $counts;
	}

	/**
	 * Options and meta holding the text.
	 */
	private function options_with_text(): int {
		global $wpdb;
		$like = '%' . $wpdb->esc_like( 'unbeatable prices' ) . '%';
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_value LIKE %s", $like ) )
			+ (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->commentmeta} WHERE meta_value LIKE %s", $like ) );
	}
}
