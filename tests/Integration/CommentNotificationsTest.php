<?php
/**
 * Moderation e-mails during an outage.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Tests\Integration\Support\FakeHttp;
use SortCapy\Tests\Integration\Support\SourceTestCase;

require_once __DIR__ . '/Support/SourceTestCase.php';

/**
 * wp_notify_moderator() sends one e-mail per recipient (the site admin and the
 * post's author here), so the tests compare with a normal notification.
 *
 * @covers \SortCapy\Sources\Comments\CommentNotifications
 * @covers \SortCapy\Pipeline\Reclassifier
 */
final class CommentNotificationsTest extends SourceTestCase {

	/**
	 * Recipients of the e-mails sent.
	 *
	 * @var list<string>
	 */
	private array $mails = array();

	public function set_up(): void {
		parent::set_up();
		$this->enable( 'comments' );
		update_option( 'moderation_notify', '1' );
		$this->mails = array();
		add_filter( 'pre_wp_mail', array( $this, 'catch_mail' ), 10, 2 );
	}

	public function tear_down(): void {
		remove_filter( 'pre_wp_mail', array( $this, 'catch_mail' ), 10 );
		parent::tear_down();
	}

	/**
	 * Records an e-mail instead of sending it.
	 *
	 * @param mixed               $result Short-circuit value.
	 * @param array<string,mixed> $atts   Mail arguments.
	 */
	public function catch_mail( $result, array $atts ): bool {
		$this->mails[] = is_array( $atts['to'] ) ? implode( ',', $atts['to'] ) : (string) $atts['to'];
		return true;
	}

	/**
	 * Number of e-mails WordPress sends for one held comment.
	 */
	private function one_notification(): int {
		$recipients = array( get_option( 'admin_email' ) );
		$author     = get_userdata( (int) get_post( $this->post_id )->post_author );
		if ( $author && user_can( $author, 'edit_post', $this->post_id ) ) {
			$recipients[] = $author->user_email;
		}
		return count( array_unique( $recipients ) );
	}

	public function test_a_comment_held_by_low_confidence_is_announced_at_once(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.4 ) );

		$this->post_comment( 'Is this a real offer? http://example.org' );

		$this->assertCount( $this->one_notification(), $this->mails, 'Not an outage: WordPress notifies as usual.' );
		$this->assertGreaterThan( 0, count( $this->mails ) );
	}

	public function test_the_email_waits_for_the_recheck_and_is_sent_if_the_comment_stays_on_hold(): void {
		$id = $this->post_comment( 'A question for the author about delivery times.' ); // Outage.
		$this->assertSame( array(), $this->mails, 'Held back while SortCapy cannot decide.' );

		$this->http->respond( 200, FakeHttp::choice_body( 'toxic', 0.9 ) );
		$this->run_queue( 'comments', $id );

		$this->assertSame( '0', $this->status_of( $id ) );
		$this->assertCount( $this->one_notification(), $this->mails );
	}

	public function test_no_email_when_the_recheck_finds_spam(): void {
		$id = $this->post_comment( 'Buy cheap backlinks now!!! http://cheap-seo-links.example' ); // Outage.

		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.98 ) );
		$this->run_queue( 'comments', $id );

		$this->assertSame( 'spam', $this->status_of( $id ) );
		$this->assertSame( array(), $this->mails );
	}

	public function test_reclassifying_a_held_comment_does_not_email_again(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.4 ) );
		$id   = $this->post_comment( 'Is this a real offer? http://example.org' );
		$sent = count( $this->mails );

		update_comment_meta( $id, '_sortcapy_pending', time() );
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.5 ) );
		$this->run_queue( 'comments', $id );

		$this->assertCount( $sent, $this->mails );
	}
}
