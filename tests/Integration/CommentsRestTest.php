<?php
/**
 * Comments posted through the REST API (block editor, mobile apps).
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Tests\Integration\Support\FakeHttp;
use SortCapy\Tests\Integration\Support\SourceTestCase;
use WP_REST_Request;

require_once __DIR__ . '/Support/SourceTestCase.php';

/**
 * WP_REST_Comments_Controller::create_item() calls wp_allow_comment() (so
 * pre_comment_approved runs) then wp_insert_comment() directly: comment_post
 * never fires on this path.
 *
 * @covers \SortCapy\Sources\Comments\CommentsSource
 * @covers \SortCapy\Pipeline\Pipeline
 */
final class CommentsRestTest extends SourceTestCase {

	public function set_up(): void {
		parent::set_up();
		$this->enable( 'comments' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
	}

	private function create( string $content ): int {
		$request = new WP_REST_Request( 'POST', '/wp/v2/comments' );
		$request->set_param( 'post', $this->post_id );
		$request->set_param( 'content', $content );
		$response = rest_do_request( $request );
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		return (int) $response->get_data()['id'];
	}

	public function test_spam_posted_through_rest_goes_to_spam(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.97 ) );

		$id = $this->create( 'Double your bitcoin in 24h, send 0.1 BTC to our wallet http://crypto-double.example' );

		$this->assertSame( 'spam', $this->status_of( $id ) );
		$this->assertCount( 1, $this->http->requests );
		$this->assertSame( 'spam', $this->decisions( $id )[0]['applied_action'] );
	}

	public function test_a_legitimate_rest_comment_is_approved_and_its_text_is_not_unslashed(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'ham', 0.93 ) );

		$id = $this->create( 'Where is C:\\Users\\shop\\invoice.pdf saved after checkout?' );

		$this->assertSame( '1', $this->status_of( $id ) );
		$this->assertStringContainsString( 'C:\\Users\\shop', $this->sent_state()['text'] );
	}

	public function test_an_outage_on_the_rest_path_holds_and_queues(): void {
		$id = $this->create( 'Is delivery to Lyon included?' );

		$this->assertSame( '0', $this->status_of( $id ) );
		$this->assertTrue( $this->is_queued( 'comments', $id ) );
	}
}
