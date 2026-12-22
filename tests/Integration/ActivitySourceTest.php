<?php
/**
 * Activity Source: BuddyPress activity updates and replies.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use BP_Activity_Activity;
use SortCapy\Db\DecisionRepository;
use SortCapy\Db\FeedbackRepository;
use SortCapy\Db\MetaMirror;
use SortCapy\Pipeline\Decision;
use SortCapy\Sources\BulkSelection;
use SortCapy\Sources\Community\ActivitySource;
use SortCapy\Sources\Registry;
use SortCapy\Tests\Integration\Support\FakeHttp;
use SortCapy\Tests\Integration\Support\SourceTestCase;

require_once __DIR__ . '/Support/SourceTestCase.php';

/**
 * @covers \SortCapy\Sources\Community\ActivitySource
 * @covers \SortCapy\Sources\Community\ActivityFeedback
 * @covers \SortCapy\Db\MetaMirror
 */
final class ActivitySourceTest extends SourceTestCase {

	private int $member;

	private int $friend;

	/**
	 * BuddyPress e-mails prepared, by type.
	 *
	 * @var array<string, int>
	 */
	private array $emails = array();

	public function set_up(): void {
		parent::set_up();
		$this->assertTrue( function_exists( 'bp_activity_post_update' ), 'BuddyPress and its Activity component are loaded.' );
		$this->enable( 'activity' );
		// BuddyPress' e-mails are posts, which the test suite deletes
		// between test classes: create them in this test's transaction.
		bp_core_install_emails();
		// Through wp_mail(), which the test suite replaces with a mock.
		add_filter( 'bp_email_use_wp_mail', '__return_true' );
		// wordpress@localhost, the test site's default sender, is not a valid address.
		add_filter( 'wp_mail_from', static fn (): string => 'community@example.org' );

		$this->member = self::factory()->user->create(
			array(
				'display_name' => 'Jane Gardener',
				'user_login'   => 'janegardener',
			)
		);
		$this->friend = self::factory()->user->create(
			array(
				'user_login'    => 'gardenfriend',
				'user_nicename' => 'gardenfriend',
			)
		);
		wp_set_current_user( $this->member );

		add_action(
			'bp_send_email',
			function ( $email, $type ): void {
				$this->emails[ (string) $type ] = ( $this->emails[ (string) $type ] ?? 0 ) + 1;
			},
			10,
			2
		);
	}

	private function source(): ActivitySource {
		$source = $this->container_get( Registry::class )->get( 'activity' );
		$this->assertInstanceOf( ActivitySource::class, $source );
		return $source;
	}

	private function post_update( string $content, ?int $user_id = null ): int {
		$id = bp_activity_post_update(
			array(
				'content' => $content,
				'user_id' => $user_id ?? $this->member,
			)
		);
		$this->assertIsInt( $id );
		return $id;
	}

	private function activity( int $id ): BP_Activity_Activity {
		wp_cache_delete( $id, 'bp_activity' );
		return new BP_Activity_Activity( $id );
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function rows( int $id ): array {
		return $this->container_get( DecisionRepository::class )->for_object( 'activity', $id );
	}

	public function test_a_legitimate_update_is_published_and_mirrored(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'ham', 0.95 ) );

		$id = $this->post_update( 'Our community garden opens on Saturday, thanks @gardenfriend!' );

		$this->assertSame( 0, (int) $this->activity( $id )->is_spam );
		$row = $this->rows( $id )[0];
		$this->assertSame( 'activity', $row['source'] );
		$this->assertSame( 'approve', $row['applied_action'] );
		$mirror = $this->container_get( MetaMirror::class )->read( 'activity', $id );
		$this->assertSame( 'ham', $mirror['label'], 'Source API 1.9: the activity meta table holds the mirror.' );
		$this->assertSame( 1, $this->emails['activity-at-message'] ?? 0, 'BuddyPress e-mails the mentioned member.' );
	}

	public function test_the_state_hides_the_author_and_the_mentions(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'ham', 0.95 ) );

		$this->post_update( 'Thanks @gardenfriend for the seeds, see https://example.org.' );

		$state = $this->sent_state();
		$this->assertSame( 'activity update', $state['type'] );
		$this->assertSame( 'activity', $state['component'] );
		$this->assertSame( 1, $state['link_count'] );
		$this->assertStringContainsString( '@member', $state['text'] );
		$body = (string) wp_json_encode( $this->http->sent_body() );
		$this->assertStringNotContainsString( 'gardenfriend', $body );
		$this->assertStringNotContainsString( 'Jane Gardener', $body );
	}

	public function test_spam_is_marked_spam_without_mention_email_nor_latest_update(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.97 ) );

		$id = $this->post_update( 'Cheap replica watches @gardenfriend https://spam.example/' );

		$activity = $this->activity( $id );
		$this->assertSame( 1, (int) $activity->is_spam );
		$this->assertFalse( ActivitySource::is_held( $id ) );
		$this->assertSame( 'Spam', ActivitySource::state_label( $activity ) );
		$this->assertSame( 0, $this->emails['activity-at-message'] ?? 0, 'No mention e-mail.' );
		$this->assertSame( '', bp_get_user_meta( $this->member, 'bp_latest_update', true ), 'Not the member\'s latest update.' );
	}

	public function test_an_aggressive_update_is_held_for_review(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'toxic', 0.93 ) );

		$id = $this->post_update( 'You are all idiots and I hope your gardens die.' );

		$activity = $this->activity( $id );
		$this->assertSame( 1, (int) $activity->is_spam );
		$this->assertTrue( ActivitySource::is_held( $id ) );
		$this->assertSame( 'Held for review', ActivitySource::state_label( $activity ) );
		$this->assertSame( 'review', $this->rows( $id )[0]['applied_action'], 'Listed on SortCapy > To review (Source API 1.7).' );
	}

	public function test_a_hidden_reply_sends_no_notification(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'ham', 0.95 ) );
		$update       = $this->post_update( 'Which tomatoes grow best on a balcony?', $this->friend );
		$this->emails = array();

		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.97 ) );
		$reply = bp_activity_new_comment(
			array(
				'activity_id' => $update,
				'content'     => 'Buy seeds at https://spam.example/',
				'user_id'     => $this->member,
			)
		);
		$this->assertIsInt( $reply );
		$this->assertSame( 1, (int) $this->activity( $reply )->is_spam );
		$this->assertSame( 'reply to an activity update', $this->sent_state( 1 )['type'] );
		$this->assertSame( 0, $this->emails['activity-comment'] ?? 0, 'No e-mail to the author of the update.' );

		// The listeners are back: a legitimate reply notifies.
		$this->http->respond( 200, FakeHttp::choice_body( 'ham', 0.95 ) );
		bp_activity_new_comment(
			array(
				'activity_id' => $update,
				'content'     => 'Cherry tomatoes do well in pots.',
				'user_id'     => $this->member,
			)
		);
		$this->assertSame( 1, $this->emails['activity-comment'] ?? 0 );
	}

	public function test_an_outage_publishes_then_the_recheck_hides(): void {
		$this->http->fail( 'cURL error 28: timed out' );

		$id = $this->post_update( 'Visit my shop https://spam.example/' );

		$this->assertSame( 0, (int) $this->activity( $id )->is_spam, 'Published as without SortCapy.' );
		$this->assertSame( Decision::ERROR, $this->rows( $id )[0]['status'] );
		$this->assertTrue( $this->is_queued( 'activity', $id ) );
		$this->assertContains( $id, $this->container_get( MetaMirror::class )->pending_ids( 'activity', time() + 1, 10 ), 'Source API 1.9: retries for the activity meta table.' );

		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.97 ) );
		$this->run_queue( 'activity', $id );

		$this->assertSame( 1, (int) $this->activity( $id )->is_spam );
		$this->assertSame( array(), $this->container_get( MetaMirror::class )->pending_ids( 'activity', time() + 1, 10 ) );
	}

	public function test_review_publishes_a_held_activity_again(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'toxic', 0.93 ) );
		$id           = $this->post_update( 'This is a heated but fair critique of the new rules.' );
		$this->emails = array();

		$this->assertSame( 'approve', $this->source()->apply_review( 'approve', $id ) );

		$this->assertSame( 0, (int) $this->activity( $id )->is_spam );
		$this->assertFalse( ActivitySource::is_held( $id ) );
		$this->assertSame( array(), $this->emails, 'Publishing again sends nothing, as BuddyPress\' own "Not spam".' );
	}

	public function test_a_moderator_marking_spam_is_feedback_and_ends_the_hold(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'toxic', 0.93 ) );
		$id    = $this->post_update( 'Borderline message.' );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );

		$activity = $this->activity( $id );
		bp_activity_mark_as_ham( $activity );
		$activity->save();

		$this->assertFalse( ActivitySource::is_held( $id ) );
		$feedback = $this->container_get( FeedbackRepository::class )->for_decision( (int) $this->rows( $id )[0]['id'] );
		$this->assertCount( 1, $feedback );
		$this->assertSame( 'ham', $feedback[0]['label'] );
	}

	public function test_only_a_public_group_name_is_sent(): void {
		$public  = (int) groups_create_group(
			array(
				'creator_id' => $this->member,
				'name'       => 'Rose growers',
				'slug'       => 'rose-growers',
				'status'     => 'public',
			)
		);
		$private = (int) groups_create_group(
			array(
				'creator_id' => $this->member,
				'name'       => 'Secret allotment',
				'slug'       => 'secret-allotment',
				'status'     => 'private',
			)
		);
		$this->http->respond( 200, FakeHttp::choice_body( 'ham', 0.95 ) );
		$this->http->respond( 200, FakeHttp::choice_body( 'ham', 0.95 ) );

		groups_post_update(
			array(
				'content'  => 'Pruning workshop on Sunday.',
				'group_id' => $public,
				'user_id'  => $this->member,
			)
		);
		groups_post_update(
			array(
				'content'  => 'Our plot number is 12.',
				'group_id' => $private,
				'user_id'  => $this->member,
			)
		);

		$this->assertSame( 'Rose growers', $this->sent_state( 0 )['group'] );
		$this->assertSame( 'groups', $this->sent_state( 1 )['component'] );
		$this->assertArrayNotHasKey( 'group', $this->sent_state( 1 ) );
		$this->assertStringNotContainsString( 'Secret allotment', (string) wp_json_encode( $this->http->sent_body( 1 ) ) );
	}

	public function test_community_moderators_are_trusted(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );

		$this->post_update( 'Welcome to our new members!', $admin );

		$this->assertCount( 0, $this->http->requests );
	}

	public function test_bulk_selects_published_activities(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'ham', 0.95 ) );
		$published = $this->post_update( 'Seed swap next week.' );
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.97 ) );
		$this->post_update( 'Replica watches https://spam.example/' );

		$this->assertSame( array( $published ), $this->source()->bulk_ids( new BulkSelection( 'published', '', '', false ), 0, 10 ) );
	}
}
