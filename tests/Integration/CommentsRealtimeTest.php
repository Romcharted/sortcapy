<?php
/**
 * Real-time classification of comments posted from the site.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Db\DecisionRepository;
use SortCapy\Db\FeedbackRepository;
use SortCapy\Db\MetaMirror;
use SortCapy\Jev\CircuitBreaker;
use SortCapy\Jev\ProviderId;
use SortCapy\Pipeline\Decision;
use SortCapy\Pipeline\Reclassifier;
use SortCapy\Pipeline\Scheduler;
use SortCapy\Plugin;
use SortCapy\Settings\ApiKeyStore;
use SortCapy\Tests\Integration\Support\FakeHttp;
use SortCapy\Tests\Integration\Support\SourceTestCase;

require_once __DIR__ . '/Support/SourceTestCase.php';

/**
 * @covers \SortCapy\Sources\Comments\CommentsSource
 * @covers \SortCapy\Sources\Comments\CommentFeedback
 * @covers \SortCapy\Pipeline\Pipeline
 * @covers \SortCapy\Pipeline\RealtimeGate
 * @covers \SortCapy\Pipeline\Reclassifier
 * @covers \SortCapy\Pipeline\Scheduler
 * @covers \SortCapy\Db\DecisionRepository
 * @covers \SortCapy\Db\FeedbackRepository
 * @covers \SortCapy\Db\MetaMirror
 */
final class CommentsRealtimeTest extends SourceTestCase {

	private const SPAM = 'Buy cheap backlinks now!!! 10000 links for $5 >>> http://cheap-seo-links.example/buy-now';
	private const HAM  = 'Finally! Will you also ship to Switzerland and Norway, or only EU countries?';

	public function set_up(): void {
		parent::set_up();
		$this->enable( 'comments' );
	}

	public function test_spam_goes_to_the_spam_folder(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.97 ) );

		$id = $this->post_comment( self::SPAM );

		$this->assertIsInt( $id );
		$this->assertSame( 'spam', $this->status_of( $id ) );
		$this->assertCount( 1, $this->http->requests, 'One request for one comment, although core applies the filter twice.' );

		$rows = $this->decisions( $id );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'comments', $rows[0]['source'] );
		$this->assertSame( Decision::AUTO, $rows[0]['status'] );
		$this->assertSame( 'spam', $rows[0]['label'] );
		$this->assertSame( 'spam', $rows[0]['applied_action'] );
		$this->assertSame( 'typesafe/jev-1.14-20261014', $rows[0]['model'] );
		$this->assertSame( '13020', (string) $rows[0]['cost_nanos'] );
		$this->assertSame( 64, strlen( (string) $rows[0]['object_hash'] ) );

		$mirror = $this->mirror( $id );
		$this->assertSame( 'spam', $mirror['label'] );
		$this->assertSame( 0.97, $mirror['confidence'] );
		$this->assertSame( Decision::AUTO, $mirror['status'] );
		$this->assertSame( (int) $rows[0]['id'], $mirror['decision_id'] );
		$this->assertSame( 0, $mirror['pending'] );
	}

	public function test_a_legitimate_comment_is_approved_even_from_a_first_time_commenter(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'ham', 0.95 ) );

		$id = $this->post_comment( self::HAM );

		$this->assertSame( '1', $this->status_of( $id ) );
		$this->assertSame( 'approve', $this->decisions( $id )[0]['applied_action'] );
	}

	public function test_manual_approval_in_discussion_settings_always_wins(): void {
		update_option( 'comment_moderation', '1' );
		$this->http->respond( 200, FakeHttp::choice_body( 'ham', 0.99 ) );

		$id = $this->post_comment( self::HAM );

		$this->assertSame( '0', $this->status_of( $id ) );
		$this->assertSame( 'hold', $this->decisions( $id )[0]['applied_action'] );
	}

	public function test_too_many_links_still_hold_a_legitimate_comment(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'ham', 0.99 ) );

		$id = $this->post_comment( 'Useful: https://a.example https://b.example https://c.example' );

		$this->assertSame( '0', $this->status_of( $id ) );
	}

	public function test_suggested_band_keeps_the_wordpress_verdict(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'ham', 0.7 ) );
		$id = $this->post_comment( self::HAM );
		$this->assertSame( '0', $this->status_of( $id ), 'A first-time commenter stays held by WordPress.' );
		$this->assertSame( Decision::SUGGESTED, $this->decisions( $id )[0]['status'] );

		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.7 ) );
		$spam = $this->post_comment( self::SPAM );
		$this->assertSame( '0', $this->status_of( $spam ), 'Probable spam is held, not spammed.' );
	}

	public function test_aggressive_comments_wait_for_moderation(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'toxic', 0.92 ) );

		$id = $this->post_comment( 'You are a bunch of incompetent idiots.' );

		$this->assertSame( '0', $this->status_of( $id ) );
		$this->assertSame( 'toxic', $this->mirror( $id )['label'] );
	}

	public function test_low_confidence_is_held_for_review(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.4 ) );

		$id = $this->post_comment( self::SPAM );

		$this->assertSame( '0', $this->status_of( $id ) );
		$this->assertSame( Decision::PENDING_REVIEW, $this->decisions( $id )[0]['status'] );
	}

	public function test_the_request_carries_no_personal_data(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'ham', 0.95 ) );
		$id = $this->post_comment( '<p>Nice &amp; <strong>clear</strong> post, thanks!</p>' );

		$body  = (string) $this->http->requests[0]['args']['body'];
		$state = $this->sent_state();
		$this->assertSame( 'Nice & clear post, thanks!', $state['text'] );
		$this->assertSame( 'comment', $state['type'] );
		$this->assertSame( 'Our product is now available in Europe', $state['post_title'] );
		$this->assertSame( array( 'Uncategorized' ), $state['categories'] );
		$this->assertFalse( $state['is_reply'] );
		$this->assertSame( 0, $state['link_count'] );
		$comment = get_comment( $id );
		foreach ( array( $comment->comment_author, $comment->comment_author_email, $comment->comment_author_IP, $comment->comment_agent, 'visitor.example.org' ) as $private ) {
			$this->assertStringNotContainsString( $private, $body );
		}
		$this->assertSame( array( 'category' ), array_keys( $this->http->sent_body()['questions'] ) );
	}

	public function test_an_outage_holds_the_comment_then_reclassifies_it(): void {
		// No scripted answer: every attempt fails like a network error.
		$id = $this->post_comment( self::HAM );

		$this->assertSame( '0', $this->status_of( $id ), 'Never approved during an outage.' );
		$this->assertCount( 2, $this->http->requests, 'One attempt and one quick retry.' );
		$row = $this->decisions( $id )[0];
		$this->assertSame( Decision::ERROR, $row['status'] );
		$this->assertSame( 'network', $row['error_code'] );
		$this->assertGreaterThan( 0, $this->mirror( $id )['pending'] );
		$this->assertTrue( $this->is_queued( 'comments', $id ) );

		// The API is back.
		$this->http->respond( 200, FakeHttp::choice_body( 'ham', 0.95 ) );
		$this->run_queue( 'comments', $id );

		$this->assertSame( '1', $this->status_of( $id ) );
		$rows = $this->decisions( $id );
		$this->assertCount( 2, $rows );
		$this->assertSame( Decision::CONTEXT_RECHECK, $rows[1]['context'] );
		$this->assertSame( 'approve', $rows[1]['applied_action'] );
		$this->assertSame( 0, $this->mirror( $id )['pending'] );
		$this->assertSame( (int) $rows[1]['id'], $this->mirror( $id )['decision_id'] );
	}

	public function test_a_failed_recheck_is_retried_later(): void {
		$id = $this->post_comment( self::SPAM );
		$this->run_queue( 'comments', $id );

		$this->assertSame( '0', $this->status_of( $id ) );
		$this->assertSame( 1, (int) get_comment_meta( $id, MetaMirror::ATTEMPTS, true ) );
		$next = as_next_scheduled_action( Scheduler::CLASSIFY_HOOK, array( 'comments', $id ), Plugin::ACTION_GROUP );
		$this->assertIsInt( $next );
		$this->assertGreaterThanOrEqual( time() + 55, $next );
	}

	public function test_an_open_breaker_sends_nothing_and_waits_for_it(): void {
		update_option( CircuitBreaker::OPTION, time() + 120, false );

		$id = $this->post_comment( self::SPAM );

		$this->assertSame( '0', $this->status_of( $id ) );
		$this->assertCount( 0, $this->http->requests );
		$this->assertSame( 'circuit_open', $this->decisions( $id )[0]['error_code'] );
		$next = as_next_scheduled_action( Scheduler::CLASSIFY_HOOK, array( 'comments', $id ), Plugin::ACTION_GROUP );
		$this->assertIsInt( $next );
		$this->assertGreaterThanOrEqual( time() + 100, $next );
	}

	public function test_an_invalid_key_holds_comments_until_it_is_fixed(): void {
		$this->http->respond( 401, '{"error":{"code":401,"message":"User not found."}}' );

		$id = $this->post_comment( self::SPAM );

		$this->assertSame( '0', $this->status_of( $id ) );
		$this->assertSame( 'authentication', $this->decisions( $id )[0]['error_code'] );

		// Until the key is fixed, the next visitors do not wait for a refused request.
		$second = $this->post_comment( self::HAM );
		$this->assertSame( '0', $this->status_of( $second ) );
		$this->assertSame( 'circuit_open', $this->decisions( $second )[0]['error_code'] );
		$this->assertCount( 1, $this->http->requests );

		$this->container_get( ApiKeyStore::class )->save( ProviderId::OpenRouter, 'sk-or-v1-the-fixed-key-000000000000000' );
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.98 ) );
		$this->run_queue( 'comments', $id );

		$this->assertSame( 'spam', $this->status_of( $id ) );
	}

	public function test_content_the_provider_declines_waits_for_a_person_without_new_attempts(): void {
		$this->http->respond( 403, '{"error":{"code":403,"message":"Input flagged","metadata":{"reasons":["harassment"],"flagged_input":"…","provider_name":"Google"}}}' );

		$id = $this->post_comment( self::SPAM );

		$this->assertSame( '0', $this->status_of( $id ), 'Held for moderation.' );
		$this->assertCount( 1, $this->http->requests, 'No retry: the same request would be refused again.' );
		$row = $this->decisions( $id )[0];
		$this->assertSame( Decision::PENDING_REVIEW, $row['status'] );
		$this->assertSame( 'blocked', $row['error_code'] );
		$this->assertSame( 0, $this->mirror( $id )['pending'] );
		$this->assertFalse( $this->is_queued( 'comments', $id ), 'Never sent again in the background.' );
		$this->assertFalse( get_option( CircuitBreaker::OPTION, false ), 'The other comments are still checked.' );
	}

	public function test_a_moderator_decision_is_never_overwritten_by_a_recheck(): void {
		$id = $this->post_comment( self::HAM );
		wp_set_comment_status( $id, 'approve' );

		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.99 ) );
		$this->run_queue( 'comments', $id );

		$this->assertSame( '1', $this->status_of( $id ) );
		$rows = $this->decisions( $id );
		$this->assertNull( end( $rows )['applied_action'] );
	}

	public function test_moderators_and_the_post_author_are_never_classified(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$admin = $this->post_comment( self::SPAM );

		wp_set_current_user( (int) get_post( $this->post_id )->post_author );
		$author = $this->post_comment( 'Thanks everyone, delivery to Norway starts next month.' );

		$this->assertSame( '1', $this->status_of( $admin ) );
		$this->assertSame( '1', $this->status_of( $author ) );
		$this->assertCount( 0, $this->http->requests );
		$this->assertSame( array(), $this->decisions( $admin ) );
	}

	public function test_a_logged_in_subscriber_is_classified(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.96 ) );

		$id = $this->post_comment( self::SPAM );

		$this->assertSame( 'spam', $this->status_of( $id ) );
	}

	public function test_nothing_happens_while_the_source_is_disabled_or_without_a_key(): void {
		$this->enable( 'comments', array( 'enabled' => false ) );
		$disabled = $this->post_comment( self::SPAM );

		$this->enable( 'comments' );
		$this->container_get( ApiKeyStore::class )->delete( ProviderId::OpenRouter );
		$no_key = $this->post_comment( 'Another spam http://spam.example' );

		$this->assertCount( 0, $this->http->requests );
		$this->assertSame( '0', $this->status_of( $disabled ), 'WordPress decides alone.' );
		$this->assertSame( '0', $this->status_of( $no_key ) );
		$this->assertSame( array(), $this->decisions( $no_key ) );
	}

	public function test_a_comment_already_marked_spam_by_another_filter_is_left_alone(): void {
		$akismet = static fn () => 'spam';
		add_filter( 'pre_comment_approved', $akismet, 10 );

		$id = $this->post_comment( self::SPAM );

		remove_filter( 'pre_comment_approved', $akismet, 10 );
		$this->assertSame( 'spam', $this->status_of( $id ) );
		$this->assertCount( 0, $this->http->requests );
	}

	public function test_pingbacks_and_programmatic_inserts_are_ignored(): void {
		$pingback = $this->post_comment( 'Pingback from another blog', array( 'comment_type' => 'pingback' ) );
		$inserted = wp_insert_comment(
			array(
				'comment_post_ID' => $this->post_id,
				'comment_content' => 'Imported comment',
			)
		);

		$this->assertCount( 0, $this->http->requests );
		$this->assertSame( array(), $this->decisions( (int) $pingback ) );
		$this->assertSame( array(), $this->decisions( (int) $inserted ) );
	}

	public function test_the_sweep_requeues_lost_attempts_and_gives_up_after_fifteen_days(): void {
		$lost    = $this->post_comment( self::HAM );
		$expired = $this->post_comment( self::SPAM );
		as_unschedule_all_actions( Scheduler::CLASSIFY_HOOK, null, Plugin::ACTION_GROUP );
		update_comment_meta( $lost, MetaMirror::PENDING, time() - 3600 );
		update_comment_meta( $expired, MetaMirror::PENDING, time() - 16 * DAY_IN_SECONDS );

		$this->container_get( Reclassifier::class )->sweep();
		$this->assertTrue( $this->is_queued( 'comments', $lost ) );

		$requests = count( $this->http->requests );
		$this->run_queue( 'comments', $expired );
		$this->assertCount( $requests, $this->http->requests, 'No request for an expired item.' );
		$this->assertSame( '0', $this->status_of( $expired ), 'Left on hold for a human.' );
		$this->assertSame( 0, $this->mirror( $expired )['pending'] );
	}

	public function test_moderation_by_a_human_is_recorded_as_feedback(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'toxic', 0.9 ) );
		$held = $this->post_comment( 'This is the worst shop ever, you are all useless.' );
		$this->http->respond( 200, FakeHttp::choice_body( 'ham', 0.95 ) );
		$approved = $this->post_comment( self::HAM );

		$moderator = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $moderator );
		wp_set_comment_status( $held, 'approve' );
		wp_spam_comment( $approved );

		$feedback = $this->container_get( FeedbackRepository::class );
		$rows     = $feedback->for_decision( $this->mirror( $held )['decision_id'] );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'toxic', $rows[0]['predicted'] );
		$this->assertSame( 'ham', $rows[0]['label'] );
		$this->assertSame( '0', (string) $rows[0]['is_correct'] );
		$this->assertSame( FeedbackRepository::IMPLICIT_STATUS_CHANGE, $rows[0]['feedback_type'] );
		$this->assertSame( (string) $moderator, (string) $rows[0]['user_id'] );

		$rows = $feedback->for_decision( $this->mirror( $approved )['decision_id'] );
		$this->assertSame( 'spam', $rows[0]['label'] );
		$this->assertSame( '0', (string) $rows[0]['is_correct'] );
	}

	public function test_sortcapy_own_status_changes_are_not_feedback(): void {
		$moderator = self::factory()->user->create( array( 'role' => 'editor' ) );
		$id        = $this->post_comment( self::SPAM );
		wp_set_current_user( $moderator );
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.99 ) );
		$this->run_queue( 'comments', $id );

		$this->assertSame( 'spam', $this->status_of( $id ) );
		$rows = $this->container_get( DecisionRepository::class )->for_object( 'comment', $id );
		$this->assertSame( array(), $this->container_get( FeedbackRepository::class )->for_decision( (int) end( $rows )['id'] ) );
	}
}
