<?php
/**
 * Confirmations, corrections, reclassification and the review routes.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Capabilities;
use SortCapy\Db\FeedbackRepository;
use SortCapy\Pipeline\Decision;
use SortCapy\Review\Reviewer;
use SortCapy\Tests\Integration\Support\FakeHttp;
use SortCapy\Tests\Integration\Support\SourceTestCase;
use WP_Error;
use WP_REST_Request;

require_once __DIR__ . '/Support/SourceTestCase.php';

/**
 * @covers \SortCapy\Review\Reviewer
 * @covers \SortCapy\Review\ReviewGuard
 * @covers \SortCapy\Review\DecisionPresenter
 * @covers \SortCapy\Rest\ReviewController
 * @covers \SortCapy\Sources\Comments\CommentsSource
 * @covers \SortCapy\Sources\Comments\CommentFeedback
 * @covers \SortCapy\Db\DecisionRepository
 */
final class ReviewTest extends SourceTestCase {

	private const SPAM = 'Buy cheap backlinks now!!! 10000 links for $5 >>> http://cheap-seo-links.example/buy-now';
	private const HAM  = 'Finally! Will you also ship to Switzerland and Norway, or only EU countries?';

	private int $admin;

	public function set_up(): void {
		parent::set_up();
		$this->enable( 'comments' );
		get_role( 'administrator' )->add_cap( Capabilities::REVIEW );
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
	}

	/**
	 * A visitor's comment that Jev answered with low confidence: held, pending_review.
	 */
	private function held( string $content, string $label = 'spam', float $confidence = 0.4 ): int {
		wp_set_current_user( 0 );
		$this->http->respond( 200, FakeHttp::choice_body( $label, $confidence ) );
		$id = $this->post_comment( $content );
		$this->assertIsInt( $id );
		$this->assertSame( '0', $this->status_of( $id ) );
		$this->assertSame( Decision::PENDING_REVIEW, $this->mirror( $id )['status'] );
		wp_set_current_user( $this->admin );
		return $id;
	}

	private function reviewer(): Reviewer {
		return $this->container_get( Reviewer::class );
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function feedback( int $comment_id ): array {
		return $this->container_get( FeedbackRepository::class )->for_decision( $this->mirror( $comment_id )['decision_id'] );
	}

	/**
	 * @param array<string, mixed> $params Parameters.
	 * @return \WP_REST_Response
	 */
	private function rest( string $method, string $path, array $params = array() ) {
		$request = new WP_REST_Request( $method, '/sortcapy/v1' . $path );
		foreach ( $params as $name => $value ) {
			$request->set_param( $name, $value );
		}
		return rest_do_request( $request );
	}

	public function test_confirming_applies_the_label_and_records_one_feedback_row(): void {
		$id          = $this->held( self::SPAM );
		$decision_id = $this->mirror( $id )['decision_id'];

		$result = $this->reviewer()->review( $decision_id, Reviewer::CONFIRM, null, $this->admin );

		$this->assertIsArray( $result );
		$this->assertSame( 'spam', $result['applied'] );
		$this->assertSame( 'spam', $this->status_of( $id ), 'The spam held for review goes to the spam folder.' );

		$feedback = $this->feedback( $id );
		$this->assertCount( 1, $feedback, 'No implicit row on top of the explicit one.' );
		$this->assertSame( FeedbackRepository::CONFIRMED, $feedback[0]['feedback_type'] );
		$this->assertSame( 'spam', $feedback[0]['predicted'] );
		$this->assertSame( 'spam', $feedback[0]['label'] );
		$this->assertSame( '1', (string) $feedback[0]['is_correct'] );
		$this->assertSame( (string) $this->admin, (string) $feedback[0]['user_id'] );

		$row = $this->decisions( $id )[0];
		$this->assertNotEmpty( $row['reviewed_at'] );
		$this->assertSame( (string) $this->admin, (string) $row['reviewed_by'] );
		$this->assertSame( Reviewer::STATUS_CONFIRMED, $this->mirror( $id )['status'] );
	}

	public function test_correcting_applies_the_action_of_the_new_category(): void {
		$id          = $this->held( self::HAM, 'spam', 0.45 );
		$decision_id = $this->mirror( $id )['decision_id'];

		$result = $this->reviewer()->review( $decision_id, Reviewer::CORRECT, 'ham', $this->admin );

		$this->assertIsArray( $result );
		$this->assertSame( 'approve', $result['applied'] );
		$this->assertSame( '1', $this->status_of( $id ) );

		$feedback = $this->feedback( $id );
		$this->assertCount( 1, $feedback );
		$this->assertSame( FeedbackRepository::CORRECTED, $feedback[0]['feedback_type'] );
		$this->assertSame( 'spam', $feedback[0]['predicted'] );
		$this->assertSame( 'ham', $feedback[0]['label'] );
		$this->assertSame( '0', (string) $feedback[0]['is_correct'] );

		$mirror = $this->mirror( $id );
		$this->assertSame( 'ham', $mirror['label'] );
		$this->assertSame( Reviewer::STATUS_CORRECTED, $mirror['status'] );
		$this->assertSame( 'approve', $mirror['action'] );
	}

	public function test_correcting_to_the_same_label_counts_as_a_confirmation(): void {
		$id = $this->held( self::SPAM );

		$this->reviewer()->review( $this->mirror( $id )['decision_id'], Reviewer::CORRECT, 'spam', $this->admin );

		$this->assertSame( FeedbackRepository::CONFIRMED, $this->feedback( $id )[0]['feedback_type'] );
	}

	public function test_a_failed_attempt_can_be_labelled_but_not_confirmed(): void {
		wp_set_current_user( 0 );
		$id = $this->post_comment( self::SPAM ); // No scripted answer: an outage.
		wp_set_current_user( $this->admin );
		$decision_id = $this->mirror( $id )['decision_id'];
		$this->assertSame( Decision::ERROR, $this->mirror( $id )['status'] );

		$refused = $this->reviewer()->review( $decision_id, Reviewer::CONFIRM, null, $this->admin );
		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertSame( 'sortcapy_nothing_to_confirm', $refused->get_error_code() );

		$this->assertIsArray( $this->reviewer()->review( $decision_id, Reviewer::CORRECT, 'spam', $this->admin ) );
		$this->assertSame( 'spam', $this->status_of( $id ) );
		$this->assertNull( $this->feedback( $id )[0]['predicted'] );
		$this->assertSame( 0, $this->mirror( $id )['pending'], 'A human decided: no more background attempts.' );
	}

	public function test_an_outdated_decision_is_refused(): void {
		wp_set_current_user( 0 );
		$id = $this->post_comment( self::HAM ); // Outage.
		wp_set_current_user( $this->admin );
		$first = $this->mirror( $id )['decision_id'];

		$this->http->respond( 200, FakeHttp::choice_body( 'ham', 0.4 ) );
		$this->run_queue( 'comments', $id );
		$this->assertNotSame( $first, $this->mirror( $id )['decision_id'] );

		$refused = $this->reviewer()->review( $first, Reviewer::CORRECT, 'ham', $this->admin );
		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertSame( 'sortcapy_decision_outdated', $refused->get_error_code() );
		$this->assertSame( 409, $refused->get_error_data()['status'] );
	}

	public function test_an_unknown_category_is_refused(): void {
		$id      = $this->held( self::SPAM );
		$refused = $this->reviewer()->review( $this->mirror( $id )['decision_id'], Reviewer::CORRECT, 'nonsense', $this->admin );

		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertSame( 'sortcapy_invalid_label', $refused->get_error_code() );
		$this->assertSame( array(), $this->feedback( $id ) );
	}

	public function test_reclassify_queues_the_item_and_the_recheck_applies_the_new_answer(): void {
		$id = $this->held( self::SPAM );

		$result = $this->reviewer()->review( $this->mirror( $id )['decision_id'], Reviewer::RECLASSIFY, null, $this->admin );

		$this->assertIsArray( $result );
		$this->assertTrue( $this->is_queued( 'comments', $id ) );
		$this->assertGreaterThan( 0, $this->mirror( $id )['pending'] );

		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.97 ) );
		$this->run_queue( 'comments', $id );

		$this->assertSame( 'spam', $this->status_of( $id ) );
		$this->assertCount( 2, $this->decisions( $id ) );
		$this->assertSame( Decision::AUTO, $this->mirror( $id )['status'] );
	}

	public function test_a_moderator_approving_a_held_comment_writes_implicit_feedback_and_leaves_the_queue(): void {
		$id = $this->held( self::HAM, 'toxic', 0.5 );

		wp_set_comment_status( $id, 'approve' );

		$feedback = $this->feedback( $id );
		$this->assertCount( 1, $feedback );
		$this->assertSame( FeedbackRepository::IMPLICIT_STATUS_CHANGE, $feedback[0]['feedback_type'] );
		$this->assertSame( 'toxic', $feedback[0]['predicted'] );
		$this->assertSame( 'ham', $feedback[0]['label'] );
		$this->assertNotEmpty( $this->decisions( $id )[0]['reviewed_at'] );
		$this->assertSame( 0, $this->rest( 'GET', '/review' )->get_data()['total'] );
	}

	public function test_the_queue_lists_waiting_items_oldest_first_and_drops_reviewed_ones(): void {
		$first  = $this->held( self::SPAM );
		$second = $this->held( self::HAM, 'ham', 0.5 );
		wp_set_current_user( 0 );
		$this->http->respond( 200, FakeHttp::choice_body( 'ham', 0.97 ) );
		$this->post_comment( 'A classified comment that needs no review.' );
		wp_set_current_user( $this->admin );

		$data = $this->rest( 'GET', '/review' )->get_data();

		$this->assertSame( 2, $data['total'] );
		$this->assertSame( array( $first, $second ), array_column( $data['items'], 'object_id' ) );
		$item = $data['items'][0];
		$this->assertSame( 'comments', $item['source'] );
		$this->assertSame( 'Spam', $item['label_name'] );
		$this->assertTrue( $item['can_review'] );
		$this->assertSame( 'Our product is now available in Europe', $item['object']['title'] );
		$this->assertStringStartsWith( 'Buy cheap backlinks', $item['object']['excerpt'] );
		$this->assertSame( 'Pending', $item['object']['state'] );
		$this->assertArrayNotHasKey( 'answers', $item );
		$this->assertArrayNotHasKey( 'object_hash', $item );
		$comments = array_values( array_filter( $data['sources'], static fn ( array $source ): bool => 'comments' === $source['id'] ) )[0];
		$this->assertSame( array( 'ham', 'spam', 'toxic' ), array_column( $comments['categories'], 'id' ) );

		$this->reviewer()->review( $item['id'], Reviewer::CONFIRM, null, $this->admin );
		$this->assertSame( 1, $this->rest( 'GET', '/review' )->get_data()['total'] );

		$page = $this->rest(
			'GET',
			'/review',
			array(
				'per_page' => 1,
				'page'     => 1,
				'status'   => Decision::PENDING_REVIEW,
			)
		);
		$this->assertSame( '1', $page->get_headers()['X-WP-Total'] );
	}

	public function test_the_queue_can_be_filtered_by_category_and_start_with_the_least_sure(): void {
		$sure   = $this->held( self::SPAM, 'spam', 0.55 );
		$unsure = $this->held( self::HAM, 'ham', 0.3 );

		$order = static fn ( array $data ): array => array_column( $data['items'], 'object_id' );

		$this->assertSame( array( $sure, $unsure ), $order( $this->rest( 'GET', '/review' )->get_data() ) );
		$this->assertSame( array( $unsure, $sure ), $order( $this->rest( 'GET', '/review', array( 'order' => 'desc' ) )->get_data() ) );
		$this->assertSame( array( $unsure, $sure ), $order( $this->rest( 'GET', '/review', array( 'order' => 'least_sure' ) )->get_data() ) );

		$spam = $this->rest( 'GET', '/review', array( 'label' => 'spam' ) )->get_data();
		$this->assertSame( array( $sure ), $order( $spam ) );
		$this->assertSame( 2, $spam['waiting'], 'The number on the tab ignores the filters.' );
		$this->assertSame( 400, $this->rest( 'GET', '/review', array( 'order' => 'random' ) )->get_status() );
	}

	public function test_the_history_lists_every_item_newest_first_with_what_was_done(): void {
		$waiting  = $this->held( self::SPAM );
		$reviewed = $this->held( self::HAM, 'spam', 0.45 );
		$this->reviewer()->review( $this->mirror( $reviewed )['decision_id'], Reviewer::CORRECT, 'ham', $this->admin );
		wp_set_current_user( 0 );
		$this->http->respond( 200, FakeHttp::choice_body( 'ham', 0.97 ) );
		$automatic = $this->post_comment( 'A classified comment that needs no review.' );
		wp_set_current_user( $this->admin );

		$history = fn ( array $params = array() ): array => $this->rest( 'GET', '/review', array( 'view' => 'history' ) + $params )->get_data();
		$ids     = static fn ( array $data ): array => array_column( $data['items'], 'object_id' );

		$all = $history();
		$this->assertSame( array( $automatic, $reviewed, $waiting ), $ids( $all ) );
		$this->assertSame( array( $automatic ), $ids( $history( array( 'status' => 'automatic' ) ) ) );
		$this->assertSame( array( $reviewed ), $ids( $history( array( 'status' => 'reviewed' ) ) ) );
		$this->assertSame( array( $waiting ), $ids( $history( array( 'status' => 'queue' ) ) ) );
		$this->assertSame( array( $automatic ), $ids( $history( array( 'label' => 'ham' ) ) ) );

		$this->assertSame( 'Approve', $all['items'][0]['action_label'] );
		$this->assertNull( $all['items'][0]['reviewer'] );
		$this->assertNull( $all['items'][0]['answer'] );
		$this->assertSame( 'spam', $all['items'][1]['label'] );
		$this->assertSame( 'ham', $all['items'][1]['answer'] );
		$this->assertTrue( $all['items'][1]['reviewer']['you'] );
		$this->assertSame( get_userdata( $this->admin )->display_name, $all['items'][1]['reviewer']['name'] );
	}

	public function test_the_history_is_limited_to_a_period_in_the_time_zone_of_the_site(): void {
		global $wpdb;
		update_option( 'timezone_string', 'Europe/Paris' );
		$id = $this->held( self::SPAM );
		// 23:30 on the 10th in London, 00:30 on the 11th in Paris.
		$wpdb->update( $wpdb->prefix . 'sortcapy_decisions', array( 'created_at' => '2026-03-10 23:30:00' ), array( 'object_id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Sets up the row.

		$total = fn ( string $after, string $before ): int => $this->rest(
			'GET',
			'/review',
			array(
				'view'   => 'history',
				'after'  => $after,
				'before' => $before,
			)
		)->get_data()['total'];

		$this->assertSame( 1, $total( '2026-03-11', '2026-03-11' ) );
		$this->assertSame( 0, $total( '2026-03-10', '2026-03-10' ) );
		$this->assertSame( 1, $total( '2026-03-11', '' ) );
		$this->assertSame( 0, $total( '', '2026-03-10' ) );
		$this->assertSame( 400, $this->rest( 'GET', '/review', array( 'after' => '2026-02-31' ) )->get_status() );
	}

	public function test_each_source_comes_with_the_confidence_from_which_it_acts(): void {
		wp_set_current_user( $this->admin );
		$sources  = $this->rest( 'GET', '/review' )->get_data()['sources'];
		$comments = array_values( array_filter( $sources, static fn ( array $source ): bool => 'comments' === $source['id'] ) )[0];

		$this->assertSame( 0.6, $comments['review_floor'] );
		$this->assertSame( 0.85, $comments['categories'][0]['auto_threshold'] );
		$this->assertNotSame( '', $comments['categories'][0]['description'] );
	}

	public function test_post_review_reports_each_result(): void {
		$id = $this->held( self::HAM, 'spam', 0.45 );

		$data = $this->rest(
			'POST',
			'/review',
			array(
				'action' => Reviewer::CORRECT,
				'label'  => 'ham',
				'ids'    => array( $this->mirror( $id )['decision_id'], 999999 ),
			)
		)->get_data();

		$this->assertSame( 1, $data['done'] );
		$this->assertSame( 1, $data['failed'] );
		$this->assertTrue( $data['results'][0]['ok'] );
		$this->assertSame( 'approve', $data['results'][0]['applied'] );
		$this->assertSame( 'sortcapy_decision_not_found', $data['results'][1]['code'] );
		$this->assertSame( '1', $this->status_of( $id ) );
	}

	public function test_post_review_validates_its_arguments(): void {
		$this->assertSame(
			400,
			$this->rest(
				'POST',
				'/review',
				array(
					'action' => 'delete',
					'ids'    => array( 1 ),
				)
			)->get_status()
		);
		$this->assertSame(
			400,
			$this->rest(
				'POST',
				'/review',
				array(
					'action' => Reviewer::CONFIRM,
					'ids'    => array(),
				)
			)->get_status()
		);
		$this->assertSame(
			400,
			$this->rest(
				'POST',
				'/review',
				array(
					'action' => Reviewer::CONFIRM,
					'ids'    => range( 1, 101 ),
				)
			)->get_status()
		);
	}

	public function test_a_decision_comes_with_its_feedback(): void {
		$id          = $this->held( self::HAM, 'spam', 0.45 );
		$decision_id = $this->mirror( $id )['decision_id'];
		$this->reviewer()->review( $decision_id, Reviewer::CORRECT, 'ham', $this->admin );

		$data = $this->rest( 'GET', '/decisions/' . $decision_id )->get_data();

		$this->assertSame( $decision_id, $data['id'] );
		$this->assertCount( 1, $data['feedback'] );
		$this->assertSame( 'corrected', $data['feedback'][0]['feedback_type'] );
		$this->assertFalse( $data['feedback'][0]['is_correct'] );
		$this->assertNotNull( $data['reviewed_at'] );

		$list = $this->rest( 'GET', '/decisions', array( 'object_id' => $id ) );
		$this->assertSame( 200, $list->get_status() );
		$this->assertCount( 1, $list->get_data() );
		$this->assertSame( 404, $this->rest( 'GET', '/decisions/999999' )->get_status() );
		$this->assertSame( 200, $this->rest( 'GET', '/decisions', array( 'object_type' => 'fluentform' ) )->get_status(), 'The objects of every Source can be filtered.' );
	}

	public function test_an_editor_without_review_sortcapy_gets_nothing(): void {
		$id = $this->held( self::SPAM );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertTrue( current_user_can( 'moderate_comments' ) );
		$this->assertFalse( current_user_can( Capabilities::REVIEW ) );

		$this->assertSame( 403, $this->rest( 'GET', '/review' )->get_status() );
		$this->assertSame(
			403,
			$this->rest(
				'POST',
				'/review',
				array(
					'action' => Reviewer::CONFIRM,
					'ids'    => array( $this->mirror( $id )['decision_id'] ),
				)
			)->get_status()
		);
		$this->assertSame( 403, $this->rest( 'GET', '/decisions' )->get_status() );
		$this->assertSame( 403, $this->rest( 'GET', '/decisions/' . $this->mirror( $id )['decision_id'] )->get_status() );
		$this->assertSame( 403, $this->rest( 'GET', '/stats' )->get_status() );

		$refused = $this->reviewer()->review( $this->mirror( $id )['decision_id'], Reviewer::CONFIRM, null, get_current_user_id() );
		$this->assertInstanceOf( WP_Error::class, $refused, 'The Comments Source requires review_sortcapy too.' );
		$this->assertSame( '0', $this->status_of( $id ) );
	}

	public function test_a_reviewer_who_cannot_edit_the_comment_sees_no_preview_and_cannot_act(): void {
		$id   = $this->held( self::SPAM );
		$user = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		get_user_by( 'id', $user )->add_cap( Capabilities::REVIEW );
		wp_set_current_user( $user );

		$item = $this->rest( 'GET', '/review' )->get_data()['items'][0];
		$this->assertFalse( $item['can_review'] );
		$this->assertNull( $item['object'], 'No comment text for a user who cannot edit it.' );

		$refused = $this->reviewer()->review( $item['id'], Reviewer::CONFIRM, null, $user );
		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertSame( 'sortcapy_review_forbidden', $refused->get_error_code() );
	}
}
