<?php
/**
 * Posts, custom post types and taxonomies Source.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Capabilities;
use SortCapy\Db\DecisionRepository;
use SortCapy\Db\FeedbackRepository;
use SortCapy\Db\MetaMirror;
use SortCapy\Pipeline\Decision;
use SortCapy\Pipeline\RealtimeGate;
use SortCapy\Review\Reviewer;
use SortCapy\Sources\Posts\PostsSource;
use SortCapy\Sources\Registry;
use SortCapy\Sources\SourceSettingsStore;
use SortCapy\Tests\Integration\Support\FakeHttp;
use SortCapy\Tests\Integration\Support\SourceTestCase;

require_once __DIR__ . '/Support/SourceTestCase.php';

/**
 * @covers \SortCapy\Sources\Posts\PostsSource
 * @covers \SortCapy\Sources\Posts\PostFeedback
 */
final class PostsSourceTest extends SourceTestCase {

	private int $author;

	private int $editor;

	private int $recipes;

	private int $travel;

	public function set_up(): void {
		parent::set_up();
		$this->author  = self::factory()->user->create(
			array(
				'role'         => 'author',
				'display_name' => 'Camille Martin',
				'user_email'   => 'camille.martin@example.org',
			)
		);
		$this->editor  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->recipes = self::factory()->category->create(
			array(
				'name'        => 'Recipes',
				'description' => 'Cooking and baking at home.',
			)
		);
		$this->travel  = self::factory()->category->create( array( 'name' => 'Travel' ) );
		$this->enable( 'posts' );
	}

	public function tear_down(): void {
		unregister_post_type( 'recipe' );
		unregister_taxonomy( 'cuisine' );
		parent::tear_down();
	}

	private function source(): PostsSource {
		$source = $this->container_get( Registry::class )->get( 'posts' );
		$this->assertInstanceOf( PostsSource::class, $source );
		return $source;
	}

	/**
	 * Publishes a post as $user, the way the editor saves it.
	 *
	 * @param array<string, mixed> $data Overrides.
	 */
	private function publish( int $user, string $title, array $data = array() ): int {
		wp_set_current_user( $user );
		$id = wp_insert_post(
			wp_slash(
				$data + array(
					'post_title'   => $title,
					'post_content' => '<p>Peel the apples, caramelise the sugar and bake for 40 minutes.</p>',
					'post_status'  => 'publish',
					'post_author'  => $user,
				)
			),
			true
		);
		$this->assertIsInt( $id );
		return $id;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function rows( int $post_id ): array {
		return $this->container_get( DecisionRepository::class )->for_object( 'post', $post_id );
	}

	/**
	 * @return list<string>
	 */
	private function terms( int $post_id, string $taxonomy = 'category' ): array {
		clean_object_term_cache( $post_id, get_post_type( $post_id ) );
		$names = wp_get_object_terms( $post_id, $taxonomy, array( 'fields' => 'names' ) );
		sort( $names );
		return $names;
	}

	public function test_a_published_post_gets_a_suggested_term(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 't' . $this->recipes, 0.95 ) );

		$id = $this->publish( $this->author, 'The real tarte Tatin recipe' );

		$this->assertCount( 1, $this->http->requests );
		$row = $this->rows( $id )[0];
		$this->assertSame( 'posts', $row['source'] );
		$this->assertSame( Decision::AUTO, $row['status'] );
		$this->assertSame( 't' . $this->recipes, $row['label'] );
		$this->assertSame( 'suggest', $row['applied_action'] );
		$this->assertSame( array( 'Uncategorized' ), $this->terms( $id ), 'Suggest mode adds nothing.' );
		$this->assertSame( 't' . $this->recipes, $this->mirror_of( $id )['label'] );
		$this->assertSame( 'publish', get_post_status( $id ) );
	}

	public function test_add_mode_adds_the_term_and_keeps_the_others(): void {
		$this->enable( 'posts', array( 'options' => array( 'mode' => 'assign' ) ) );
		$this->http->respond( 200, FakeHttp::choice_body( 't' . $this->recipes, 0.95 ) );

		$id = $this->publish( $this->author, 'The real tarte Tatin recipe', array( 'post_category' => array( $this->travel ) ) );

		$this->assertSame( array( 'Recipes', 'Travel' ), $this->terms( $id ) );
		$this->assertSame( 'assign', $this->rows( $id )[0]['applied_action'] );
		$this->assertSame( array(), $this->feedback_of( $id ), 'A term SortCapy adds is not feedback.' );
	}

	public function test_below_the_automatic_threshold_the_term_is_only_suggested(): void {
		$this->enable( 'posts', array( 'options' => array( 'mode' => 'assign' ) ) );
		$this->http->respond( 200, FakeHttp::choice_body( 't' . $this->recipes, 0.7 ) );

		$id = $this->publish( $this->author, 'The real tarte Tatin recipe' );

		$this->assertSame( Decision::SUGGESTED, $this->rows( $id )[0]['status'] );
		$this->assertSame( 'suggest', $this->rows( $id )[0]['applied_action'] );
		$this->assertSame( array( 'Uncategorized' ), $this->terms( $id ) );
	}

	public function test_a_custom_post_type_with_a_custom_taxonomy(): void {
		register_post_type(
			'recipe',
			array(
				'public'  => true,
				'show_ui' => true,
				'label'   => 'Recipes',
			)
		);
		register_taxonomy(
			'cuisine',
			'recipe',
			array(
				'show_ui' => true,
				'label'   => 'Cuisines',
			)
		);
		$french  = self::factory()->term->create(
			array(
				'taxonomy'    => 'cuisine',
				'name'        => 'French',
				'description' => '',
			)
		);
		$italian = self::factory()->term->create(
			array(
				'taxonomy' => 'cuisine',
				'name'     => 'Italian',
			)
		);
		$this->enable(
			'posts',
			array(
				'options' => array(
					'post_type'  => 'recipe',
					'taxonomies' => array( 'cuisine' ),
					'mode'       => 'assign',
				),
			)
		);
		$this->http->respond( 200, FakeHttp::choice_body( 't' . $french, 0.96 ) );

		$id = $this->publish( $this->author, 'Tarte Tatin', array( 'post_type' => 'recipe' ) );

		$this->assertSame( array( 'French' ), $this->terms( $id, 'cuisine' ) );
		$criteria = $this->http->sent_body()['questions']['category']['criteria'];
		$this->assertEqualsCanonicalizing( array( 't' . $french, 't' . $italian, 'none' ), array_keys( $criteria ) );
		$this->assertSame( 'French: content about French.', $criteria[ 't' . $french ] );
		$this->assertSame( 'recipe', $this->sent_state()['post_type'] );

		// Posts of another type are left alone.
		$this->publish( $this->author, 'A post' );
		$this->assertCount( 1, $this->http->requests );
	}

	public function test_the_request_carries_no_personal_data(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'none', 0.9 ) );
		$draft = $this->publish( $this->author, 'Draft', array( 'post_status' => 'draft' ) );
		wp_set_object_terms( $draft, array( $this->travel ), 'category' );

		$this->publish(
			$this->author,
			'Weekend in <em>Lyon</em> &amp; around',
			array(
				'ID'           => $draft,
				'post_content' => '<p>Where to eat in Lyon. ' . str_repeat( 'Bouchons and markets. ', 200 ) . '</p>',
			)
		);

		$body  = (string) $this->http->requests[0]['args']['body'];
		$state = $this->sent_state();
		$this->assertSame( array( 'type', 'post_type', 'site_language', 'title', 'current_terms', 'text' ), array_keys( $state ) );
		$this->assertSame( 'post', $state['type'] );
		$this->assertSame( 'Weekend in Lyon & around', $state['title'] );
		$this->assertSame( array( 'Travel' ), $state['current_terms'] );
		$this->assertSame( PostsSource::TEXT_MAX, mb_strlen( $state['text'] ) );
		$this->assertStringStartsWith( 'Where to eat in Lyon.', $state['text'] );
		foreach ( array( 'Camille', 'Martin', 'camille.martin@example.org', 'example.org' ) as $private ) {
			$this->assertStringNotContainsString( $private, $body );
		}
	}

	public function test_only_the_first_publication_is_classified(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'none', 0.9 ) );
		$id = $this->publish( $this->author, 'Recipes of the week' );

		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => 'Updated.',
			)
		);
		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'draft',
			)
		);
		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'publish',
			)
		);
		$this->publish( $this->author, 'Draft only', array( 'post_status' => 'draft' ) );

		$this->assertCount( 1, $this->http->requests );
		$this->assertCount( 1, $this->rows( $id ) );
	}

	public function test_hold_for_review_saves_an_unsure_post_as_pending_then_the_review_publishes_it(): void {
		$this->enable( 'posts', array( 'options' => array( 'hold' => true ) ) );
		$this->http->respond( 200, FakeHttp::choice_body( 't' . $this->recipes, 0.5 ) );

		$id = $this->publish( $this->author, 'A recipe, maybe' );

		$this->assertSame( 'pending', get_post_status( $id ) );
		$this->assertSame( 'hold', $this->rows( $id )[0]['applied_action'] );
		$this->assertSame( '1', get_post_meta( $id, PostsSource::HELD, true ) );

		get_role( 'administrator' )->add_cap( Capabilities::REVIEW );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$outcome = $this->container_get( Reviewer::class )->review( (int) $this->rows( $id )[0]['id'], Reviewer::CONFIRM, null, get_current_user_id() );

		$this->assertIsArray( $outcome );
		$this->assertSame( 'assign', $outcome['applied'] );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertContains( 'Recipes', $this->terms( $id ) );
		$this->assertSame( '', get_post_meta( $id, PostsSource::HELD, true ) );
		$this->assertCount( 1, $this->http->requests, 'Publishing after the review is not classified again.' );
	}

	public function test_editors_are_never_held_and_sure_posts_are_published(): void {
		$this->enable( 'posts', array( 'options' => array( 'hold' => true ) ) );
		$this->http->respond( 200, FakeHttp::choice_body( 't' . $this->recipes, 0.5 ) );
		$this->http->respond( 200, FakeHttp::choice_body( 't' . $this->recipes, 0.95 ) );

		$by_editor = $this->publish( $this->editor, 'A recipe, maybe' );
		$sure      = $this->publish( $this->author, 'A sure recipe' );

		$this->assertSame( 'publish', get_post_status( $by_editor ) );
		$this->assertSame( 'publish', get_post_status( $sure ) );
	}

	public function test_an_outage_holds_nothing_and_the_recheck_adds_the_term(): void {
		$this->enable( 'posts', array( 'options' => array( 'mode' => 'assign' ) ) );

		$id = $this->publish( $this->author, 'Tarte Tatin, the recipe' );

		$this->assertSame( 'publish', get_post_status( $id ), 'Without "Hold for review", WordPress publishes as usual.' );
		$this->assertSame( Decision::ERROR, $this->rows( $id )[0]['status'] );
		$this->assertTrue( $this->is_queued( 'posts', $id ) );

		$this->http->respond( 200, FakeHttp::choice_body( 't' . $this->recipes, 0.95 ) );
		$this->run_queue( 'posts', $id );

		$this->assertContains( 'Recipes', $this->terms( $id ) );
		$this->assertSame( 0, $this->mirror_of( $id )['pending'] );
		$contexts = array_column( $this->rows( $id ), 'context' );
		$this->assertContains( Decision::CONTEXT_RECHECK, $contexts );
	}

	public function test_an_outage_with_hold_for_review_publishes_after_the_recheck(): void {
		$this->enable( 'posts', array( 'options' => array( 'hold' => true ) ) );

		$id = $this->publish( $this->author, 'Tarte Tatin, the recipe' );
		$this->assertSame( 'pending', get_post_status( $id ) );

		$this->http->respond( 200, FakeHttp::choice_body( 't' . $this->recipes, 0.95 ) );
		$this->run_queue( 'posts', $id );

		$this->assertSame( 'publish', get_post_status( $id ) );
	}

	public function test_an_editor_changing_the_terms_is_implicit_feedback(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 't' . $this->recipes, 0.95 ) );
		$id = $this->publish( $this->author, 'Tarte Tatin' );

		wp_set_current_user( $this->editor );
		wp_set_object_terms( $id, array( $this->travel ), 'category', true );

		$feedback = $this->feedback_of( $id );
		$this->assertCount( 1, $feedback );
		$this->assertSame( 't' . $this->travel, $feedback[0]['label'] );
		$this->assertSame( 't' . $this->recipes, $feedback[0]['predicted'] );
		$this->assertSame( '0', (string) $feedback[0]['is_correct'] );
		$this->assertSame( FeedbackRepository::IMPLICIT_STATUS_CHANGE, $feedback[0]['feedback_type'] );
		$this->assertNotEmpty( $this->rows( $id )[0]['reviewed_at'] );

		// Saving the same terms again says nothing.
		wp_set_object_terms( $id, array( $this->travel ), 'category', true );
		$this->assertCount( 1, $this->feedback_of( $id ) );
	}

	public function test_removing_the_term_sortcapy_added_says_none_of_these(): void {
		$this->enable( 'posts', array( 'options' => array( 'mode' => 'assign' ) ) );
		$this->http->respond( 200, FakeHttp::choice_body( 't' . $this->recipes, 0.95 ) );
		$id = $this->publish( $this->author, 'Tarte Tatin' );

		wp_set_current_user( $this->editor );
		// The editor saves the post with "Recipes" unticked.
		wp_set_object_terms( $id, array( (int) get_option( 'default_category' ) ), 'category' );

		$this->assertSame( 'none', $this->feedback_of( $id )[0]['label'] );
	}

	public function test_a_correction_replaces_the_term_sortcapy_added(): void {
		$this->enable( 'posts', array( 'options' => array( 'mode' => 'assign' ) ) );
		$this->http->respond( 200, FakeHttp::choice_body( 't' . $this->recipes, 0.95 ) );
		$id = $this->publish( $this->author, 'Tarte Tatin', array( 'post_category' => array( $this->travel ) ) );
		$this->assertSame( array( 'Recipes', 'Travel' ), $this->terms( $id ) );

		get_role( 'administrator' )->add_cap( Capabilities::REVIEW );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$other = self::factory()->category->create( array( 'name' => 'Desserts' ) );
		$outcome = $this->container_get( Reviewer::class )->review( (int) $this->rows( $id )[0]['id'], Reviewer::CORRECT, 't' . $other, get_current_user_id() );

		$this->assertIsArray( $outcome );
		$this->assertSame( array( 'Desserts', 'Travel' ), $this->terms( $id ), 'The term an editor chose stays.' );
		$this->assertSame( FeedbackRepository::CORRECTED, $this->feedback_of( $id )[0]['feedback_type'] );
		$this->assertSame( 1, count( $this->feedback_of( $id ) ), 'The review is not also counted as implicit feedback.' );
	}

	public function test_contributors_cannot_review_a_post(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 't' . $this->recipes, 0.95 ) );
		$id = $this->publish( $this->author, 'Tarte Tatin' );

		$contributor = self::factory()->user->create( array( 'role' => 'contributor' ) );
		get_role( 'contributor' )->add_cap( Capabilities::REVIEW );
		wp_set_current_user( $contributor );
		$this->assertFalse( $this->source()->can_review( $id ) );
		get_role( 'contributor' )->remove_cap( Capabilities::REVIEW );

		$preview = $this->source()->preview( $id );
		$this->assertNotNull( $preview );
		$this->assertSame( 'Tarte Tatin', $preview->title );
		$this->assertSame( 'Camille Martin', $preview->author );
		$this->assertSame( 'Published', $preview->state );
	}

	public function test_a_new_term_changes_the_questions_and_the_prompt_version(): void {
		$source  = $this->source();
		$store   = $this->container_get( SourceSettingsStore::class );
		$before  = RealtimeGate::prompt_version( $source->questions( $store->get( $source ) ) );
		$count   = count( $store->get( $source )->categories );
		self::factory()->category->create( array( 'name' => 'Gardening' ) );

		$after = $store->get( $source );
		$this->assertCount( $count + 1, $after->categories );
		$this->assertNotSame( $before, RealtimeGate::prompt_version( $source->questions( $after ) ) );
		$categories = $after->categories;
		$this->assertSame( 'none', end( $categories )->id, '"None of these" is always the last option.' );
		$this->assertNotContains( 't' . get_option( 'default_category' ), array_map( static fn ( $category ) => $category->id, $after->categories ), '"Uncategorized" is not offered.' );
	}

	public function test_categories_are_not_stored_and_options_are_validated(): void {
		$source = $this->source();
		$store  = $this->container_get( SourceSettingsStore::class );

		$store->update( $source, array( 'categories' => array() ) );
		$this->assertArrayNotHasKey( 'categories', get_option( SourceSettingsStore::OPTION )['posts'] );

		$this->expectException( \InvalidArgumentException::class );
		$store->update( $source, array( 'options' => array( 'taxonomies' => array( 'product_cat' ) ) ) );
	}

	/**
	 * @return array{status: string, label: string, confidence: float|null, decision_id: int, action: string, pending: int}
	 */
	private function mirror_of( int $post_id ): array {
		return $this->container_get( MetaMirror::class )->read( 'post', $post_id );
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function feedback_of( int $post_id ): array {
		return $this->container_get( FeedbackRepository::class )->for_decision( $this->mirror_of( $post_id )['decision_id'] );
	}
}
