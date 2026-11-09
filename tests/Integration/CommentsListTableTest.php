<?php
/**
 * SortCapy on the Comments screen: column, filters, bulk actions, links.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Capabilities;
use SortCapy\Db\FeedbackRepository;
use SortCapy\Db\MetaMirror;
use SortCapy\Pipeline\Decision;
use SortCapy\Review\CommentsListTable;
use SortCapy\Review\ListTable;
use SortCapy\Review\ReviewLinks;
use SortCapy\Review\Reviewer;
use SortCapy\Tests\Integration\Support\FakeHttp;
use SortCapy\Tests\Integration\Support\SourceTestCase;

require_once __DIR__ . '/Support/SourceTestCase.php';

/**
 * @covers \SortCapy\Review\ListTable
 * @covers \SortCapy\Review\CommentsListTable
 * @covers \SortCapy\Review\ReviewLinks
 */
final class CommentsListTableTest extends SourceTestCase {

	private int $admin;

	public function set_up(): void {
		parent::set_up();
		$this->enable( 'comments' );
		get_role( 'administrator' )->add_cap( Capabilities::REVIEW );
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
	}

	public function tear_down(): void {
		unset( $_REQUEST['_wpnonce'], $_GET[ ListTable::FILTER_LABEL ], $_GET[ ListTable::FILTER_STATUS ] );
		parent::tear_down();
	}

	private function table(): CommentsListTable {
		return $this->container_get( CommentsListTable::class );
	}

	/**
	 * Comments posted by visitors and answered by Jev.
	 *
	 * @param list<array{0: string, 1: float}> $answers Label and confidence of each.
	 * @return list<int>
	 */
	private function classified( array $answers ): array {
		wp_set_current_user( 0 );
		$ids = array();
		foreach ( $answers as $n => $answer ) {
			$this->http->respond( 200, FakeHttp::choice_body( $answer[0], $answer[1] ) );
			$id = $this->post_comment( "Comment number {$n} for the list table test." );
			$this->assertIsInt( $id );
			$ids[] = $id;
		}
		wp_set_current_user( $this->admin );
		return $ids;
	}

	private function feedback_count( int $comment_id ): int {
		$decision_id = $this->mirror( $comment_id )['decision_id'];
		return count( $this->container_get( FeedbackRepository::class )->for_decision( $decision_id ) );
	}

	/**
	 * @return array<string, string>
	 */
	private static function query( string $url ): array {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $args );
		return $args;
	}

	public function test_bulk_confirm_with_the_nonce_and_the_capability(): void {
		$ids                  = $this->classified( array( array( 'spam', 0.4 ), array( 'toxic', 0.5 ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'bulk-comments' );

		$url = $this->table()->handle_bulk_actions( admin_url( 'edit-comments.php' ), ListTable::BULK_CONFIRM, $ids );

		$args = self::query( (string) $url );
		$this->assertSame( '2', $args[ ReviewLinks::ARG_DONE ] );
		$this->assertSame( '0', $args[ ReviewLinks::ARG_FAILED ] );
		$this->assertSame( Reviewer::CONFIRM, $args[ ReviewLinks::ARG_ACTION ] );
		$this->assertSame( 'spam', $this->status_of( $ids[0] ) );
		$this->assertSame( '0', $this->status_of( $ids[1] ), 'Aggressive comments stay on hold (their action).' );
		$this->assertSame( 1, $this->feedback_count( $ids[0] ) );
		$this->assertSame( 1, $this->feedback_count( $ids[1] ) );
	}

	public function test_bulk_change_label(): void {
		$ids                  = $this->classified( array( array( 'spam', 0.45 ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'bulk-comments' );

		$this->table()->handle_bulk_actions( admin_url( 'edit-comments.php' ), ListTable::BULK_LABEL . 'ham', $ids );

		$this->assertSame( '1', $this->status_of( $ids[0] ) );
		$this->assertSame( 'ham', $this->mirror( $ids[0] )['label'] );
		$this->assertSame( Reviewer::STATUS_CORRECTED, $this->mirror( $ids[0] )['status'] );
	}

	public function test_bulk_reclassify_queues_the_selected_comments(): void {
		$ids                  = $this->classified( array( array( 'spam', 0.45 ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'bulk-comments' );

		$this->table()->handle_bulk_actions( admin_url( 'edit-comments.php' ), ListTable::BULK_RECLASSIFY, $ids );

		$this->assertTrue( $this->is_queued( 'comments', $ids[0] ) );
	}

	public function test_bulk_without_a_valid_nonce_changes_nothing(): void {
		$ids                  = $this->classified( array( array( 'spam', 0.4 ) ) );
		$_REQUEST['_wpnonce'] = 'not-a-nonce';

		$url = $this->table()->handle_bulk_actions( admin_url( 'edit-comments.php' ), ListTable::BULK_CONFIRM, $ids );

		$args = self::query( (string) $url );
		$this->assertSame( '0', $args[ ReviewLinks::ARG_DONE ] );
		$this->assertSame( 'sortcapy_review_forbidden', $args[ ReviewLinks::ARG_ERROR ] );
		$this->assertSame( '0', $this->status_of( $ids[0] ) );
		$this->assertSame( 0, $this->feedback_count( $ids[0] ) );
	}

	public function test_bulk_without_review_sortcapy_changes_nothing(): void {
		$ids = $this->classified( array( array( 'spam', 0.4 ) ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'bulk-comments' );

		$this->table()->handle_bulk_actions( admin_url( 'edit-comments.php' ), ListTable::BULK_CONFIRM, $ids );

		$this->assertSame( '0', $this->status_of( $ids[0] ) );
		$this->assertSame( 0, $this->feedback_count( $ids[0] ) );
	}

	public function test_other_bulk_actions_are_left_to_core(): void {
		$this->assertSame( 'https://example.org/back', $this->table()->handle_bulk_actions( 'https://example.org/back', 'approve', array( 1 ) ) );
	}

	public function test_the_tools_are_only_offered_to_reviewers(): void {
		$actions = $this->table()->bulk_actions( array( 'approve' => 'Approve' ) );
		$this->assertIsArray( $actions );
		$this->assertArrayHasKey( ListTable::BULK_CONFIRM, $actions );
		$this->assertArrayHasKey( ListTable::BULK_RECLASSIFY, $actions );
		$this->assertSame(
			array(
				ListTable::BULK_LABEL . 'ham'   => 'Legitimate',
				ListTable::BULK_LABEL . 'spam'  => 'Spam',
				ListTable::BULK_LABEL . 'toxic' => 'Aggressive',
			),
			$actions['Change SortCapy label to'],
			'An optgroup (WP_List_Table::bulk_actions(), since 5.6).'
		);
		$columns = $this->table()->add_column(
			array(
				'cb'       => '',
				'comment'  => 'Comment',
				'response' => 'In response to',
			),
			'response'
		);
		$this->assertSame( array( 'cb', 'comment', ListTable::COLUMN, 'response' ), array_keys( (array) $columns ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( array( 'approve' => 'Approve' ), $this->table()->bulk_actions( array( 'approve' => 'Approve' ) ) );
		$this->assertSame( array( 'comment' => 'Comment' ), $this->table()->add_column( array( 'comment' => 'Comment' ), 'response' ) );
		ob_start();
		$this->table()->filters();
		$this->assertSame( '', ob_get_clean() );
	}

	public function test_the_cell_shows_the_label_the_confidence_and_signed_links(): void {
		$ids  = $this->classified( array( array( 'spam', 0.4 ) ) );
		$cell = $this->table()->cell( $ids[0] );

		$this->assertStringContainsString( '<strong class="sortcapy-label">Spam</strong>', $cell );
		$this->assertStringContainsString( 'sortcapy-pill--low', $cell );
		$this->assertStringContainsString( '40', $cell );
		$this->assertStringContainsString( 'Needs review', $cell );
		$this->assertStringContainsString( 'action=sortcapy_review', $cell );
		$this->assertStringContainsString( '_wpnonce=', $cell );
		$this->assertStringContainsString( 'data-sortcapy-label="ham"', $cell );
		$this->assertStringNotContainsString( 'data-sortcapy-label="spam"', $cell );

		$decision_id = $this->mirror( $ids[0] )['decision_id'];
		$url         = $this->container_get( ReviewLinks::class )->url( $decision_id, Reviewer::CONFIRM );
		$args        = self::query( $url );
		$this->assertSame( 1, wp_verify_nonce( $args['_wpnonce'], ReviewLinks::nonce_action( $decision_id ) ) );
		$this->assertFalse( wp_verify_nonce( $args['_wpnonce'], ReviewLinks::nonce_action( $decision_id + 1 ) ), 'One nonce per decision.' );

		$this->assertStringContainsString( 'Not checked yet', $this->table()->cell( self::factory()->comment->create( array( 'comment_post_ID' => $this->post_id ) ) ) );
	}

	public function test_the_filters_narrow_the_comment_query(): void {
		// Held for review, approved, held as a suggestion (status "all" leaves spam out).
		$ids = $this->classified( array( array( 'spam', 0.4 ), array( 'ham', 0.97 ), array( 'spam', 0.7 ) ) );

		$_GET[ ListTable::FILTER_STATUS ] = Decision::PENDING_REVIEW;
		$args                             = $this->table()->query_args( array( 'status' => 'all' ) );
		$this->assertIsArray( $args );
		$found = get_comments( $args + array( 'fields' => 'ids' ) );
		$this->assertSame( array( $ids[0] ), array_map( 'intval', $found ) );

		unset( $_GET[ ListTable::FILTER_STATUS ] );
		$_GET[ ListTable::FILTER_LABEL ] = 'spam';
		$found                           = get_comments( (array) $this->table()->query_args( array( 'status' => 'all' ) ) + array( 'fields' => 'ids' ) );
		sort( $found );
		$this->assertSame( array( $ids[0], $ids[2] ), array_map( 'intval', $found ) );

		$_GET[ ListTable::FILTER_LABEL ] = 'not-a-category';
		$this->assertSame( array( 'status' => 'all' ), $this->table()->query_args( array( 'status' => 'all' ) ) );

		$this->assertSame( MetaMirror::LABEL, '_sortcapy_label' );
	}
}
