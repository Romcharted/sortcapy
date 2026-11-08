<?php
/**
 * Forums Source: bbPress topics and replies, through bbPress' own handlers.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use RuntimeException;
use SortCapy\Capabilities;
use SortCapy\Db\DecisionRepository;
use SortCapy\Db\FeedbackRepository;
use SortCapy\Db\MetaMirror;
use SortCapy\Pipeline\Decision;
use SortCapy\Sources\Community\ForumsSource;
use SortCapy\Sources\Posts\PostsSource;
use SortCapy\Sources\Registry;
use SortCapy\Tests\Integration\Support\FakeHttp;
use SortCapy\Tests\Integration\Support\SourceTestCase;

require_once __DIR__ . '/Support/SourceTestCase.php';

/**
 * @covers \SortCapy\Sources\Community\ForumsSource
 * @covers \SortCapy\Sources\Community\ForumFeedback
 * @covers \SortCapy\Review\ForumsListTable
 */
final class ForumsSourceTest extends SourceTestCase {

	private int $forum;

	private int $member;

	/**
	 * Calls to bbPress' subscriber notifications (forum, topic).
	 *
	 * @var array{forum: int, topic: int}
	 */
	private array $notified = array(
		'forum' => 0,
		'topic' => 0,
	);

	public function set_up(): void {
		parent::set_up();
		$this->assertTrue( function_exists( 'bbp_new_topic_handler' ), 'bbPress is loaded (wp-env installs it).' );
		$this->enable( 'forums' );

		$this->forum  = (int) bbp_insert_forum( array( 'post_title' => 'Gardening help' ) );
		$this->member = self::factory()->user->create(
			array(
				'display_name' => 'Jane Gardener',
				'user_email'   => 'jane.gardener@example.org',
			)
		);
		bbp_set_user_role( $this->member, bbp_get_participant_role() );

		// A subscriber of the forum, so that bbPress has someone to notify.
		$subscriber = self::factory()->user->create();
		bbp_set_user_role( $subscriber, bbp_get_participant_role() );
		bbp_add_user_forum_subscription( $subscriber, $this->forum );

		add_filter( 'bbp_bypass_check_for_flood', '__return_true' );
		add_filter( 'bbp_verify_nonce_request_url', static fn (): string => home_url( '/' ) );
		add_filter(
			'bbp_forum_subscription_user_ids',
			function ( $ids ) {
				++$this->notified['forum'];
				return $ids;
			}
		);
		add_filter(
			'bbp_topic_subscription_user_ids',
			function ( $ids ) {
				++$this->notified['topic'];
				return $ids;
			}
		);
	}

	public function tear_down(): void {
		$_POST    = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	private function source(): ForumsSource {
		$source = $this->container_get( Registry::class )->get( 'forums' );
		$this->assertInstanceOf( ForumsSource::class, $source );
		return $source;
	}

	/**
	 * Posts a topic with bbPress' form handler, as a logged-in member.
	 */
	private function post_topic( string $title, string $content, ?int $author = null ): int {
		wp_set_current_user( $author ?? $this->member );
		$this->submit(
			'bbp-new-topic',
			array(
				'bbp_topic_title'   => $title,
				'bbp_topic_content' => $content,
				'bbp_forum_id'      => (string) $this->forum,
			),
			'bbp_new_topic_redirect_to',
			static fn () => bbp_new_topic_handler( 'bbp-new-topic' )
		);
		return $this->latest( bbp_get_topic_post_type() );
	}

	/**
	 * Posts a reply with bbPress' form handler.
	 */
	private function post_reply( int $topic_id, string $content ): int {
		wp_set_current_user( $this->member );
		$this->submit(
			'bbp-new-reply',
			array(
				'bbp_reply_content' => $content,
				'bbp_topic_id'      => (string) $topic_id,
			),
			'bbp_new_reply_redirect_to',
			static fn () => bbp_new_reply_handler( 'bbp-new-reply' )
		);
		return $this->latest( bbp_get_reply_post_type() );
	}

	/**
	 * Runs a bbPress handler. A successful save redirects and exits: the
	 * redirect filter stops it with an exception instead.
	 *
	 * @param array<string, string> $fields Posted fields.
	 */
	private function submit( string $action, array $fields, string $redirect_filter, callable $handler ): void {
		bbpress()->errors  = new \WP_Error();
		$_POST             = wp_slash( $fields + array( 'action' => $action ) );
		$_POST['_wpnonce'] = wp_create_nonce( $action );
		$_REQUEST          = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The test builds the request.
		$stop              = static function (): void {
			throw new RuntimeException( 'redirected' );
		};
		add_filter( $redirect_filter, $stop );
		try {
			$handler();
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'redirected', $e->getMessage() );
		} finally {
			remove_filter( $redirect_filter, $stop );
		}
		$this->assertSame( array(), array_diff( bbpress()->errors->get_error_codes(), array( 'bbp_topic_moderated', 'bbp_reply_moderated' ) ), 'bbPress accepted the message.' );
	}

	private function latest( string $type ): int {
		global $wpdb;
		// Every status: bbPress' spam status is left out of "any".
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test lookup.
		$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(ID) FROM {$wpdb->posts} WHERE post_type = %s", $type ) );
		$this->assertGreaterThan( 0, $id );
		return $id;
	}

	private function status( int $post_id ): string {
		clean_post_cache( $post_id );
		return (string) get_post_status( $post_id );
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function rows( int $post_id ): array {
		return $this->container_get( DecisionRepository::class )->for_object( 'post', $post_id );
	}

	public function test_a_legitimate_topic_is_published_and_announced(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'ham', 0.95 ) );

		$topic = $this->post_topic( 'Tomatoes keep splitting', 'My tomatoes split after rain. Should I water less often?' );

		$this->assertSame( 'publish', $this->status( $topic ) );
		$this->assertCount( 1, $this->http->requests );
		$row = $this->rows( $topic )[0];
		$this->assertSame( 'forums', $row['source'] );
		$this->assertSame( Decision::AUTO, $row['status'] );
		$this->assertSame( 'approve', $row['applied_action'] );
		$this->assertSame( 'ham', $this->container_get( MetaMirror::class )->read( 'post', $topic )['label'] );
		$this->assertSame( 1, $this->notified['forum'], 'bbPress notifies the forum subscribers.' );
	}

	public function test_the_state_describes_the_message_and_never_its_author(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'ham', 0.95 ) );

		$this->post_topic( 'Tomatoes keep splitting', 'My tomatoes split after rain, see https://example.org/photo.' );

		$state = $this->sent_state();
		$this->assertSame( 'forum topic', $state['type'] );
		$this->assertSame( 'Gardening help', $state['forum'] );
		$this->assertSame( 'Tomatoes keep splitting', $state['title'] );
		$this->assertSame( 1, $state['link_count'] );
		$this->assertStringContainsString( 'My tomatoes split after rain', $state['text'] );
		$body = (string) wp_json_encode( $this->http->sent_body() );
		$this->assertStringNotContainsString( 'Jane Gardener', $body );
		$this->assertStringNotContainsString( 'jane.gardener', $body );
	}

	public function test_spam_goes_to_bbpress_spam_folder_without_notification(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.97 ) );

		$topic = $this->post_topic( 'Cheap watches', 'Buy cheap replica watches at https://spam.example/ now' );

		$this->assertSame( bbp_get_spam_status_id(), $this->status( $topic ) );
		$this->assertSame( 'publish', get_post_meta( $topic, '_bbp_spam_meta_status', true ), 'bbPress spammed it officially.' );
		$this->assertSame( 0, $this->notified['forum'], 'No e-mail to the forum subscribers.' );
		$this->assertSame( 'spam', $this->rows( $topic )[0]['applied_action'] );
	}

	public function test_an_aggressive_reply_waits_for_moderation(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'ham', 0.95 ) );
		$topic = $this->post_topic( 'Best roses', 'Which roses grow well in shade?' );
		$this->http->respond( 200, FakeHttp::choice_body( 'toxic', 0.93 ) );

		$reply = $this->post_reply( $topic, 'Only an idiot would ask that, go away.' );

		$this->assertSame( bbp_get_pending_status_id(), $this->status( $reply ) );
		$this->assertSame( 'hold', $this->rows( $reply )[0]['applied_action'] );
		$this->assertSame( 'forum reply', $this->sent_state( 1 )['type'] );
		$this->assertSame( 'Best roses', $this->sent_state( 1 )['topic_title'] );
		$this->assertSame( 0, $this->notified['topic'], 'No e-mail to the topic subscribers.' );
	}

	public function test_a_suggested_spam_is_held_not_spammed(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.7 ) );

		$topic = $this->post_topic( 'Maybe spam', 'Visit my site for garden furniture deals.' );

		$this->assertSame( bbp_get_pending_status_id(), $this->status( $topic ) );
		$this->assertSame( Decision::SUGGESTED, $this->rows( $topic )[0]['status'] );
	}

	public function test_bbpress_moderation_is_never_overridden_by_an_approval(): void {
		update_option( 'moderation_keys', 'compost' );
		$this->http->respond( 200, FakeHttp::choice_body( 'ham', 0.97 ) );

		$topic = $this->post_topic( 'Compost question', 'How long does compost take?' );

		$this->assertSame( bbp_get_pending_status_id(), $this->status( $topic ) );
		$this->assertSame( 'hold', $this->rows( $topic )[0]['applied_action'] );
	}

	public function test_an_outage_holds_then_the_recheck_publishes_and_bbpress_announces_it(): void {
		$this->http->fail( 'cURL error 28: timed out' );

		$topic = $this->post_topic( 'Watering schedule', 'How often do you water seedlings?' );

		$this->assertSame( bbp_get_pending_status_id(), $this->status( $topic ) );
		$this->assertSame( Decision::ERROR, $this->rows( $topic )[0]['status'] );
		$this->assertTrue( $this->is_queued( 'forums', $topic ) );
		$this->assertSame( 0, $this->notified['forum'] );

		$this->http->respond( 200, FakeHttp::choice_body( 'ham', 0.95 ) );
		$this->run_queue( 'forums', $topic );

		$this->assertSame( 'publish', $this->status( $topic ) );
		$this->assertSame( 1, $this->notified['forum'], 'bbPress (2.6.20+) announces a held topic at its first publication.' );
	}

	public function test_moderators_are_trusted(): void {
		$moderator = self::factory()->user->create();
		bbp_set_user_role( $moderator, bbp_get_moderator_role() );

		$topic = $this->post_topic( 'Forum rules', 'Please be kind to each other.', $moderator );

		$this->assertSame( 'publish', $this->status( $topic ) );
		$this->assertCount( 0, $this->http->requests );
	}

	public function test_replies_only_leaves_topics_alone(): void {
		$this->enable( 'forums', array( 'options' => array( ForumsSource::KINDS => array( ForumsSource::KIND_REPLY ) ) ) );

		$this->post_topic( 'Not classified', 'Topics are not sent.' );

		$this->assertCount( 0, $this->http->requests );
	}

	public function test_review_and_moderation_use_bbpress_functions_and_record_feedback(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.97 ) );
		$topic  = $this->post_topic( 'Cheap watches', 'Buy replica watches https://spam.example/' );
		$source = $this->source();

		// A reviewer says it is legitimate: out of the spam folder, published.
		$this->assertSame( 'approve', $source->apply_review( 'approve', $topic ) );
		$this->assertSame( 'publish', $this->status( $topic ) );

		// A moderator spams it in bbPress: implicit feedback.
		$moderator = self::factory()->user->create();
		bbp_set_user_role( $moderator, bbp_get_keymaster_role() );
		wp_set_current_user( $moderator );
		bbp_spam_topic( $topic );

		$this->assertSame( bbp_get_spam_status_id(), $this->status( $topic ) );
		$feedback = $this->container_get( FeedbackRepository::class )->for_decision( (int) $this->rows( $topic )[0]['id'] );
		$this->assertCount( 1, $feedback );
		$this->assertSame( FeedbackRepository::IMPLICIT_STATUS_CHANGE, $feedback[0]['feedback_type'] );
		$this->assertSame( 'spam', $feedback[0]['label'] );
	}

	public function test_bulk_selects_pending_messages(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'toxic', 0.95 ) );
		$held = $this->post_topic( 'Held', 'You are all idiots.' );
		$this->http->respond( 200, FakeHttp::choice_body( 'ham', 0.95 ) );
		$this->post_topic( 'Published', 'Lovely weather for planting.' );

		$selection = new \SortCapy\Sources\BulkSelection( 'pending', '', '', false );
		$this->assertSame( array( $held ), $this->source()->bulk_ids( $selection, 0, 10 ) );
		$this->assertSame( 2, $this->source()->bulk_count( new \SortCapy\Sources\BulkSelection( 'all', '', '', false ) ) );
	}

	public function test_the_posts_source_no_longer_offers_bbpress_types(): void {
		get_role( 'administrator' )->add_cap( Capabilities::MANAGE );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$posts = $this->container_get( Registry::class )->get( 'posts' );
		$this->assertInstanceOf( PostsSource::class, $posts );

		$values = array();
		foreach ( $posts->settings_fields() as $field ) {
			foreach ( $field->choices as $choice ) {
				$values[] = $choice['value'];
			}
		}
		$this->assertNotContains( bbp_get_topic_post_type(), $values );
		$this->assertNotContains( bbp_get_reply_post_type(), $values );
		$this->assertNotContains( bbp_get_forum_post_type(), $values );
	}
}
