<?php
/**
 * SortCapy on the list of posts and on the Users screen.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Capabilities;
use SortCapy\Db\FeedbackRepository;
use SortCapy\Db\MetaMirror;
use SortCapy\Pipeline\Decision;
use SortCapy\Review\ListTable;
use SortCapy\Review\PostsListTable;
use SortCapy\Review\ReviewLinks;
use SortCapy\Review\Reviewer;
use SortCapy\Review\UsersListTable;
use SortCapy\Sources\Registrations\RegistrationsSource;
use SortCapy\Tests\Integration\Support\FakeHttp;
use SortCapy\Tests\Integration\Support\SourceTestCase;
use WP_Query;

require_once __DIR__ . '/Support/SourceTestCase.php';

/**
 * @covers \SortCapy\Review\PostsListTable
 * @covers \SortCapy\Review\UsersListTable
 */
final class PostsUsersListTableTest extends SourceTestCase {

	private int $admin;

	private int $recipes;

	public function set_up(): void {
		parent::set_up();
		update_option( 'users_can_register', 1 );
		$this->enable( 'posts', array( 'options' => array( 'mode' => 'assign' ) ) );
		$this->enable( 'registrations' );
		$this->recipes = self::factory()->category->create( array( 'name' => 'Recipes' ) );
		self::factory()->category->create( array( 'name' => 'Travel' ) );
		get_role( 'administrator' )->add_cap( Capabilities::REVIEW );
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
	}

	public function tear_down(): void {
		unset( $_REQUEST['_wpnonce'], $_GET[ ListTable::FILTER_LABEL ], $_GET[ ListTable::FILTER_STATUS ] );
		parent::tear_down();
	}

	private function posts_table(): PostsListTable {
		return $this->container_get( PostsListTable::class );
	}

	private function users_table(): UsersListTable {
		return $this->container_get( UsersListTable::class );
	}

	private function classified_post( float $confidence ): int {
		static $n = 0;
		++$n;
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author );
		$this->http->respond( 200, FakeHttp::choice_body( 't' . $this->recipes, $confidence ) );
		$id = wp_insert_post(
			array(
				// Distinct texts: the gate memoises identical items for the request.
				'post_title'   => 'Tarte Tatin ' . $n,
				'post_content' => 'Apples and caramel.',
				'post_status'  => 'publish',
			)
		);
		wp_set_current_user( $this->admin );
		return (int) $id;
	}

	private function classified_user( string $label, float $confidence, string $login ): int {
		wp_set_current_user( 0 );
		$this->http->respond( 200, FakeHttp::choice_body( $label, $confidence ) );
		$id = register_new_user( $login, $login . '@example.net' );
		$this->assertIsInt( $id );
		wp_set_current_user( $this->admin );
		return $id;
	}

	/**
	 * @return array<string, string>
	 */
	private static function query( string $url ): array {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $args );
		return $args;
	}

	public function test_the_posts_list_follows_the_chosen_post_type(): void {
		$this->assertSame( 'post', $this->posts_table()->post_type() );
		$this->assertSame( 'edit-post', $this->posts_table()->screen_id() );
		$this->assertTrue( $this->posts_table()->handles( 'post' ) );
		$this->assertFalse( $this->posts_table()->handles( 'page' ) );
	}

	public function test_the_posts_column_shows_the_term_and_signed_links(): void {
		$id = $this->classified_post( 0.7 );

		$columns = $this->posts_table()->add_column(
			array(
				'cb'    => '',
				'title' => 'Title',
				'date'  => 'Date',
			),
			'date'
		);
		$this->assertSame( array( 'cb', 'title', ListTable::COLUMN, 'date' ), array_keys( $columns ) );

		$cell = $this->posts_table()->cell( $id );
		$this->assertStringContainsString( 'Recipes', $cell );
		$this->assertStringContainsString( 'Suggested', $cell );
		$this->assertStringContainsString( 'Travel', $cell, 'The other terms are offered as corrections.' );
		$this->assertStringContainsString( 'None of these', $cell );
		$this->assertStringContainsString( '_wpnonce=', $cell );
	}

	public function test_correcting_from_the_posts_list_with_the_bulk_nonce(): void {
		$id                   = $this->classified_post( 0.7 );
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'bulk-posts' );

		$url = $this->posts_table()->handle_bulk_actions( admin_url( 'edit.php' ), ListTable::BULK_CONFIRM, array( $id ) );

		$this->assertSame( '1', self::query( (string) $url )[ ReviewLinks::ARG_DONE ] );
		$this->assertContains( 'Recipes', wp_get_object_terms( $id, 'category', array( 'fields' => 'names' ) ) );
		$this->assertSame( Reviewer::STATUS_CONFIRMED, $this->container_get( MetaMirror::class )->read( 'post', $id )['status'] );
	}

	public function test_the_posts_bulk_action_needs_the_posts_nonce(): void {
		$id                   = $this->classified_post( 0.7 );
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'bulk-users' );

		$url = $this->posts_table()->handle_bulk_actions( admin_url( 'edit.php' ), ListTable::BULK_CONFIRM, array( $id ) );

		$this->assertSame( 'sortcapy_review_forbidden', self::query( (string) $url )[ ReviewLinks::ARG_ERROR ] );
		$this->assertSame( array(), $this->container_get( FeedbackRepository::class )->for_decision( $this->container_get( MetaMirror::class )->read( 'post', $id )['decision_id'] ) );
	}

	public function test_the_posts_filter_narrows_the_main_query(): void {
		$suggested = $this->classified_post( 0.7 );
		$this->classified_post( 0.95 );
		$_GET[ ListTable::FILTER_STATUS ] = Decision::SUGGESTED;

		$query                   = new WP_Query();
		$GLOBALS['wp_the_query'] = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The list's main query.
		set_current_screen( 'edit-post' );
		add_action( 'pre_get_posts', array( $this->posts_table(), 'query' ) );
		$ids = $query->query(
			array(
				'post_type' => 'post',
				'fields'    => 'ids',
			)
		);
		remove_action( 'pre_get_posts', array( $this->posts_table(), 'query' ) );
		set_current_screen( 'front' );

		$this->assertSame( array( $suggested ), $ids );
	}

	public function test_the_users_column_and_filters(): void {
		$held    = $this->classified_user( 'bot', 0.7, 'mark_t' );
		$genuine = $this->classified_user( 'legit', 0.95, 'jane_doe' );

		$columns = $this->users_table()->add_column(
			array(
				'username' => 'Username',
				'role'     => 'Role',
				'posts'    => 'Posts',
			),
			'posts'
		);
		$this->assertSame( array( 'username', 'role', ListTable::COLUMN, 'posts' ), array_keys( $columns ) );

		$cell = $this->users_table()->cell( $held );
		$this->assertStringContainsString( 'Bot or fake account', $cell );
		$this->assertStringContainsString( 'Awaiting approval', $cell );

		$_GET[ ListTable::FILTER_LABEL ] = 'legit';
		$args                            = $this->users_table()->query_args( array( 'number' => 20 ) );
		$found                           = get_users( $args + array( 'fields' => 'ids' ) );
		$this->assertSame( array( $genuine ), array_map( 'intval', $found ) );
	}

	public function test_approve_row_action_and_users_bulk_action(): void {
		$held = $this->classified_user( 'bot', 0.7, 'mark_t' );

		$actions = $this->users_table()->row_actions( array(), get_userdata( $held ) );
		$this->assertArrayHasKey( 'sortcapy_approve', $actions );
		$this->assertStringContainsString( '&label=legit&', html_entity_decode( $actions['sortcapy_approve'] ) );
		$this->assertSame( array(), $this->users_table()->row_actions( array(), get_userdata( $this->admin ) ) );

		$_REQUEST['_wpnonce'] = wp_create_nonce( 'bulk-users' );
		$this->users_table()->handle_bulk_actions( admin_url( 'users.php' ), ListTable::BULK_LABEL . 'legit', array( $held ) );

		$this->assertSame( '', get_user_meta( $held, RegistrationsSource::ACCOUNT, true ) );
		$this->assertTrue( RegistrationsSource::can_log_in( $held ) );
	}

	public function test_reviewers_without_the_capability_see_nothing(): void {
		$held = $this->classified_user( 'bot', 0.7, 'mark_t' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertFalse( $this->users_table()->visible() );
		$this->assertSame( array( 'a' => 'A' ), $this->users_table()->add_column( array( 'a' => 'A' ), 'posts' ) );
		$this->assertSame( array(), $this->users_table()->row_actions( array(), get_userdata( $held ) ) );
	}
}
