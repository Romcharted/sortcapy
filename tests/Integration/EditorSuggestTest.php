<?php
/**
 * The SortCapy panel of the block editor (lot 20.4): the suggest route and
 * the assets.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Admin\EditorAssets;
use SortCapy\Editor\SuggestLimits;
use SortCapy\Editor\Suggester;
use SortCapy\Jev\CircuitBreaker;
use SortCapy\Jev\ErrorKind;
use SortCapy\Jev\ProviderId;
use SortCapy\Settings\ApiKeyStore;
use SortCapy\Settings\Settings;
use SortCapy\Sources\Images\ImageRef;
use SortCapy\Sources\Images\SourceImages;
use SortCapy\Sources\Posts\PostsSource;
use SortCapy\Sources\SourceSettingsStore;
use SortCapy\Tests\Integration\Support\FakeHttp;
use SortCapy\Tests\Integration\Support\SourceTestCase;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_Screen;

require_once __DIR__ . '/Support/SourceTestCase.php';

// phpcs:disable WordPress.DB -- Counting rows of the plugin's own tables.

/**
 * @covers \SortCapy\Rest\EditorController
 * @covers \SortCapy\Editor\Suggester
 * @covers \SortCapy\Editor\SuggestLimits
 * @covers \SortCapy\Admin\EditorAssets
 * @covers \SortCapy\Sources\Posts\TermsSource::editor_state
 */
final class EditorSuggestTest extends SourceTestCase {

	private const ROUTE = '/sortcapy/v1/editor/suggest';

	private const GEMINI = 'google/gemini-decision-1';

	private WP_REST_Server $server;

	private int $admin;

	private int $author;

	private int $draft;

	private int $music;

	private int $travel;

	private int $garden;

	/**
	 * Files to delete after the test.
	 *
	 * @var list<string>
	 */
	private array $files = array();

	public function set_up(): void {
		parent::set_up();
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		$this->server   = $wp_rest_server;
		do_action( 'rest_api_init', $this->server );

		$this->admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->author = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->music  = self::factory()->category->create(
			array(
				'name'        => 'Music',
				'description' => 'Concerts and records.',
			)
		);
		$this->travel = self::factory()->category->create( array( 'name' => 'Travel' ) );
		$this->garden = self::factory()->category->create( array( 'name' => 'Garden' ) );
		$this->draft  = self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_author' => $this->author,
				'post_title'  => 'Saved title',
			)
		);
		$this->enable( 'posts' );
		delete_option( SuggestLimits::USAGE_OPTION );
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		foreach ( $this->files as $file ) {
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
		unset( $GLOBALS['current_screen'], $GLOBALS['post'] );
		wp_dequeue_script( EditorAssets::HANDLE );
		wp_deregister_script( EditorAssets::HANDLE );
		wp_dequeue_style( EditorAssets::HANDLE );
		parent::tear_down();
	}

	/**
	 * Calls the route.
	 *
	 * @param array<string, mixed> $body Body.
	 */
	private function suggest( array $body = array() ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', self::ROUTE );
		$request->set_body_params(
			$body + array(
				'post_id' => $this->draft,
				'title'   => 'A night at the jazz club',
				'content' => '<!-- wp:paragraph --><p>A <strong>concert</strong> review, unsaved.</p><!-- /wp:paragraph -->',
			)
		);
		return $this->server->dispatch( $request );
	}

	/**
	 * The same answer to every request.
	 */
	private function answer( string $choice, float $confidence, array $others, string $model = 'typesafe/jev-1.14-20261014' ): void {
		$body = FakeHttp::choice_body( $choice, $confidence, $others, $model );
		$this->http->respond_with( static fn (): array => FakeHttp::response( 200, $body ) );
	}

	/**
	 * Counts the rows of a SortCapy table.
	 */
	private function rows( string $table ): int {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}sortcapy_{$table}" );
	}

	public function test_it_suggests_terms_for_the_content_on_screen_and_stores_nothing(): void {
		wp_set_current_user( $this->admin );
		$this->answer(
			't' . $this->music,
			0.81,
			array(
				't' . $this->travel => 0.12,
				't' . $this->garden => 0.03,
				'none'              => 0.04,
			)
		);
		$decisions = $this->rows( 'decisions' );

		$response = $this->suggest( array( 'terms' => array( $this->travel ) ) );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$this->assertSame( array( 'Music', 'Travel' ), array_column( $data['suggestions'], 'name' ), 'Most probable first; under 5 % and "none" are left out.' );
		$this->assertSame(
			array(
				'term_id'        => $this->music,
				'taxonomy'       => 'category',
				'taxonomy_label' => 'Category',
				'rest_base'      => 'categories',
				'name'           => 'Music',
				'path'           => 'Music',
				'probability'    => 0.81,
				'best'           => true,
			),
			$data['suggestions'][0]
		);
		$this->assertFalse( $data['suggestions'][1]['best'] );
		$this->assertFalse( $data['none'] );
		$this->assertFalse( $data['cached'] );
		$this->assertSame( 13020, $data['cost_nanos'] );
		$this->assertSame( 0, $data['images_sent'] );

		// The state of a first publication, from the screen.
		$state = $this->sent_state();
		$this->assertSame( 'A night at the jazz club', $state['title'] );
		$this->assertSame( 'A concert review, unsaved.', $state['text'] );
		$this->assertSame( array( 'Travel' ), $state['current_terms'], 'The terms checked on screen, not the saved ones.' );
		$this->assertSame( 'post', $state['post_type'] );
		$this->assertArrayNotHasKey( 'author', $state );

		// Nothing applied, nothing stored but the counter of the day.
		$this->assertSame( $decisions, $this->rows( 'decisions' ) );
		$this->assertSame( array(), array_filter( array_keys( get_post_meta( $this->draft ) ), static fn ( $key ): bool => str_starts_with( (string) $key, '_sortcapy' ) ) );
		$this->assertSame( 'Saved title', get_post( $this->draft )->post_title );
		$this->assertSame( array( (int) get_option( 'default_category' ) ), wp_get_post_categories( $this->draft ) );
		$this->assertSame(
			array(
				'calls'      => 1,
				'cost_nanos' => 13020,
			),
			SuggestLimits::usage()
		);
		$this->assertStringContainsString( 'Requests today: 1 ($0.0000)', SuggestLimits::describe() );

		// The same content again: the answer kept, no request, no cost.
		$again = $this->suggest( array( 'terms' => array( $this->travel ) ) )->get_data();
		$this->assertTrue( $again['cached'] );
		$this->assertSame( 0, $again['cost_nanos'] );
		$this->assertSame( $data['suggestions'], $again['suggestions'] );
		$this->assertCount( 1, $this->http->requests );
		$this->assertSame( 1, SuggestLimits::usage()['calls'] );
	}

	public function test_none_is_reported(): void {
		wp_set_current_user( $this->admin );
		$this->answer( 'none', 0.9, array( 't' . $this->music => 0.06 ) );

		$data = $this->suggest()->get_data();

		$this->assertTrue( $data['none'] );
		$this->assertSame( array( 'Music' ), array_column( $data['suggestions'], 'name' ) );
	}

	public function test_only_people_who_can_edit_the_post_may_ask(): void {
		$this->answer( 't' . $this->music, 0.9, array() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->suggest()->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertSame( 403, $this->suggest()->get_status(), "Another author's draft." );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->suggest()->get_status() );
		$this->assertCount( 0, $this->http->requests );

		wp_set_current_user( $this->author );
		$this->assertSame( 200, $this->suggest()->get_status(), 'Their own draft.' );

		$contributor = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$theirs      = self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_author' => $contributor,
			)
		);
		wp_set_current_user( $contributor );
		$this->assertSame( 200, $this->suggest( array( 'post_id' => $theirs ) )->get_status() );
	}

	public function test_only_the_type_the_posts_source_files(): void {
		wp_set_current_user( $this->admin );
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );

		$response = $this->suggest( array( 'post_id' => $page ) );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'sortcapy_wrong_type', $response->get_data()['code'] );
		$this->assertSame( 404, $this->suggest( array( 'post_id' => 999999 ) )->get_status() );
	}

	public function test_an_empty_draft_is_refused(): void {
		wp_set_current_user( $this->admin );

		$response = $this->suggest(
			array(
				'title'   => ' ',
				'content' => '<!-- wp:paragraph --><p></p><!-- /wp:paragraph -->',
			)
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'sortcapy_empty_text', $response->get_data()['code'] );
		$this->assertCount( 0, $this->http->requests );
	}

	/**
	 * @return array<string, array{0: string, 1: int, 2: string}>
	 */
	public static function blocked(): array {
		return array(
			'source off'  => array( 'source_off', 409, 'sortcapy_editor_off' ),
			'option off'  => array( 'option_off', 409, 'sortcapy_editor_off' ),
			'no key'      => array( 'no_key', 409, 'sortcapy_not_configured' ),
			'demo mode'   => array( 'demo', 409, 'sortcapy_demo_mode' ),
			'paused'      => array( 'paused', 503, 'sortcapy_circuit_open' ),
			'key refused' => array( 'key_refused', 503, 'sortcapy_key_refused' ),
		);
	}

	/**
	 * @dataProvider blocked
	 */
	public function test_no_request_leaves_when_suggestions_cannot_be_made( string $situation, int $status, string $code ): void {
		wp_set_current_user( $this->admin );
		$breaker = $this->container_get( CircuitBreaker::class );
		switch ( $situation ) {
			case 'source_off':
				$this->enable( 'posts', array( 'enabled' => false ) );
				break;
			case 'option_off':
				$this->enable( 'posts', array( 'options' => array( PostsSource::EDITOR => false ) ) );
				break;
			case 'no_key':
				$this->container_get( ApiKeyStore::class )->delete( ProviderId::OpenRouter );
				break;
			case 'demo':
				$this->container_get( ApiKeyStore::class )->delete( ProviderId::OpenRouter );
				$this->container_get( Settings::class )->update_data( null, true );
				break;
			case 'paused':
				$breaker->trip( 120, ErrorKind::Server, 'OpenRouter' );
				break;
			case 'key_refused':
				$breaker->trip( 600, ErrorKind::Authentication, 'OpenRouter' );
				break;
		}

		$response = $this->suggest();

		$this->assertSame( $status, $response->get_status() );
		$this->assertSame( $code, $response->get_data()['code'] );
		if ( 503 === $status ) {
			$this->assertSame( $breaker->until(), $response->get_data()['data']['until'] );
		}
		$this->assertCount( 0, $this->http->requests );
		$this->assertSame( 0, SuggestLimits::usage()['calls'] );
	}

	public function test_a_provider_failure_is_an_error_and_is_not_counted(): void {
		wp_set_current_user( $this->admin );
		$this->http->respond( 401, '{"error":{"message":"invalid key"}}' );

		$response = $this->suggest();

		$this->assertSame( 502, $response->get_status() );
		$this->assertSame( 'sortcapy_authentication', $response->get_data()['code'] );
		$this->assertSame( 0, SuggestLimits::usage()['calls'] );
		// The refused key now pauses the requests, as everywhere else (lot 20.1).
		$this->assertSame( 'sortcapy_key_refused', $this->suggest()->get_data()['code'] );
	}

	public function test_the_limit_per_person_answers_429_with_retry_after(): void {
		wp_set_current_user( $this->admin );
		$this->answer( 't' . $this->music, 0.9, array() );
		$limit = static fn (): array => array(
			'per_user' => 1,
			'window'   => 600,
			'per_day'  => 200,
		);
		add_filter( SuggestLimits::FILTER, $limit );

		$this->assertSame( 200, $this->suggest()->get_status() );
		$this->clock->time += 100;
		$response           = $this->suggest( array( 'title' => 'Another text' ) );

		remove_filter( SuggestLimits::FILTER, $limit );
		$this->assertSame( 429, $response->get_status() );
		$this->assertSame( 'sortcapy_rate_limited', $response->get_data()['code'] );
		$this->assertSame( '500', $response->get_headers()['Retry-After'] );
		$this->assertCount( 1, $this->http->requests );
	}

	public function test_terms_outside_the_block_editor_are_not_offered(): void {
		register_taxonomy(
			'sortcapy_hidden',
			'post',
			array(
				'show_ui'      => true,
				'show_in_rest' => false,
			)
		);
		$hidden = self::factory()->term->create(
			array(
				'taxonomy' => 'sortcapy_hidden',
				'name'     => 'Hidden',
			)
		);
		$this->enable( 'posts', array( 'options' => array( 'taxonomies' => array( 'category', 'sortcapy_hidden' ) ) ) );
		wp_set_current_user( $this->admin );
		$this->answer( 't' . $hidden, 0.7, array( 't' . $this->music => 0.3 ) );

		$data = $this->suggest()->get_data();

		$this->assertSame( array( 'Music' ), array_column( $data['suggestions'], 'name' ) );
		unregister_taxonomy( 'sortcapy_hidden' );
	}

	public function test_a_setting_saved_before_this_lot_keeps_the_panel_on(): void {
		$stored = get_option( SourceSettingsStore::OPTION );
		unset( $stored['posts']['options'][ PostsSource::EDITOR ] );
		update_option( SourceSettingsStore::OPTION, $stored );

		$this->assertTrue( $this->container_get( Suggester::class )->offered_for( 'post' ) );
		$this->assertFalse( $this->container_get( Suggester::class )->offered_for( 'page' ) );
	}

	public function test_the_featured_image_goes_only_to_a_model_that_reads_images_with_the_option_on(): void {
		wp_set_current_user( $this->admin );
		$image = $this->image();
		$this->answer( 't' . $this->music, 0.9, array(), self::GEMINI );

		// The option is off by default.
		$this->container_get( Settings::class )->update( ProviderId::OpenRouter, self::GEMINI, array( 'openrouter_zdr' => false ) );
		$this->assertSame( 0, $this->suggest( array( 'featured_media' => $image ) )->get_data()['images_sent'] );

		// On, with Jev: text only.
		$this->enable( 'posts', array( 'options' => array( SourceImages::FIELD => true ) ) );
		$this->container_get( Settings::class )->update( ProviderId::OpenRouter, 'typesafe/jev-1.14' );
		$this->assertSame( 0, $this->suggest( array( 'featured_media' => $image ) )->get_data()['images_sent'] );

		// On, with Gemini Decision 1: the image on screen, not yet saved.
		$this->container_get( Settings::class )->update( ProviderId::OpenRouter, self::GEMINI, array( 'openrouter_zdr' => false ) );
		$this->assertSame( 0, (int) get_post_thumbnail_id( $this->draft ) );
		$data = $this->suggest( array( 'featured_media' => $image ) )->get_data();
		$this->assertSame( 1, $data['images_sent'] );
		$this->assertTrue( $this->container_get( Suggester::class )->sends_images() );
		$body = $this->http->sent_body( count( $this->http->requests ) - 1 );
		$this->assertStringStartsWith( 'data:image/jpeg;base64,', (string) ( $body['state'][1]['image_url']['url'] ?? '' ) );

		// An attachment this person cannot read is not sent.
		$private = $this->image( 'private' );
		wp_set_current_user( $this->author );
		$this->assertSame(
			0,
			$this->suggest(
				array(
					'featured_media' => $private,
					'title'          => 'Another title',
				)
			)->get_data()['images_sent']
		);
	}

	public function test_the_assets_load_in_the_block_editor_of_the_source_type_only(): void {
		if ( ! is_readable( SORTCAPY_PATH . 'build/editor.asset.php' ) ) {
			$this->markTestSkipped( 'Run npm run build first.' );
		}
		wp_set_current_user( $this->author );
		$assets = $this->container_get( EditorAssets::class );

		$this->open_editor( 'page', self::factory()->post->create( array( 'post_type' => 'page' ) ) );
		$assets->enqueue();
		$this->assertFalse( wp_script_is( EditorAssets::HANDLE ) );

		$this->open_editor( 'post', $this->draft );
		$assets->enqueue();
		$this->assertTrue( wp_script_is( EditorAssets::HANDLE ) );
		$this->assertTrue( wp_style_is( EditorAssets::HANDLE ) );

		$data = $assets->data( $this->container_get( Suggester::class )->taxonomies() );
		$this->assertSame( 'ready', $data['status'] );
		$this->assertSame( '', $data['settingsUrl'], 'Authors get no link to the settings.' );
		$this->assertSame( array( 'category' ), array_column( $data['taxonomies'], 'slug' ) );
		$this->assertGreaterThan( 0, $data['estimate']['baseTokens'] );
		$this->assertSame( 42.0, $data['estimate']['nanosPerToken'] );
		$this->assertNull( $data['estimate']['imageTokens'] );
	}

	/**
	 * Pretends the block editor of a post is open.
	 */
	private function open_editor( string $type, int $post_id ): void {
		$screen = WP_Screen::get( $type );
		$screen->is_block_editor( true );
		set_current_screen( $screen );
		$GLOBALS['current_screen'] = $screen; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test of the editor screen.
		$GLOBALS['post']           = get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test of the editor screen.
	}

	/**
	 * A JPEG in the Media Library, attached to nothing.
	 */
	private function image( string $status = 'inherit' ): int {
		$path          = trailingslashit( ImageRef::uploads_root() ) . 'sortcapy-editor-' . wp_generate_password( 8, false ) . '.jpg';
		$this->files[] = $path;
		$image         = imagecreatetruecolor( 400, 300 );
		imagejpeg( $image, $path, 90 );
		$id = self::factory()->attachment->create_object(
			$path,
			0,
			array(
				'post_mime_type' => 'image/jpeg',
				'post_title'     => 'Concert',
				'post_status'    => $status,
				'post_author'    => $this->admin,
			)
		);
		update_attached_file( $id, $path );
		return (int) $id;
	}
}
