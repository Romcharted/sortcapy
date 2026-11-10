<?php
/**
 * The example Source plugin (examples/example-source-for-sortcapy) runs
 * through the real pipeline.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use ExampleSourceForSortCapy\Guestbook;
use ExampleSourceForSortCapy\Guestbook_Source;
use SortCapy\Pipeline\Pipeline;
use SortCapy\Sources\SourceSettingsStore;
use SortCapy\Tests\Integration\Support\FakeHttp;
use SortCapy\Tests\Integration\Support\SourceTestCase;

require_once __DIR__ . '/Support/SourceTestCase.php';

/**
 * @coversNothing The example lives outside src/: this checks it keeps working with the core.
 */
final class ExampleSourceTest extends SourceTestCase {

	private Guestbook_Source $source;

	public function set_up(): void {
		parent::set_up();
		require_once WP_PLUGIN_DIR . '/example-source-for-sortcapy/includes/class-guestbook.php';
		require_once WP_PLUGIN_DIR . '/example-source-for-sortcapy/includes/class-guestbook-source.php';
		if ( ! post_type_exists( Guestbook::POST_TYPE ) ) {
			Guestbook::register();
		}
		$this->source = new Guestbook_Source();
		$this->container_get( SourceSettingsStore::class )->update( $this->source, array( 'enabled' => true ) );
	}

	/**
	 * Runs the pre stage, saves the entry with the status it returned, then
	 * runs the post stage, as the guestbook does.
	 *
	 * @return array{0: string, 1: int}
	 */
	private function submit( string $message, string $name = 'Ann Example' ): array {
		$pipeline = $this->container_get( Pipeline::class );
		$entry    = array(
			'name'    => $name,
			'message' => $message,
		);
		$status   = (string) $pipeline->pre( $this->source, array( 'pending', $entry ) );
		$post_id  = self::factory()->post->create(
			array(
				'post_type'    => Guestbook::POST_TYPE,
				'post_status'  => 'publish' === $status ? 'publish' : 'pending',
				'post_content' => $message,
			)
		);
		$pipeline->post( $this->source, array( $post_id, $entry ) );
		return array( $status, $post_id );
	}

	public function test_a_friendly_entry_is_published_and_the_name_is_never_sent(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'friendly', 0.95 ) );

		[ $status, $post_id ] = $this->submit( 'Lovely site, thank you for the recipes!' );

		$this->assertSame( 'publish', $status );
		$body = (string) wp_json_encode( $this->http->sent_body() );
		$this->assertStringContainsString( 'Lovely site', $body );
		$this->assertStringNotContainsString( 'Ann Example', $body );
		$this->assertSame( 'friendly', get_post_meta( $post_id, '_sortcapy_label', true ) );
	}

	public function test_spam_waits_for_a_moderator(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.97 ) );

		[ $status, $post_id ] = $this->submit( 'Cheap watches at example.com' );

		$this->assertSame( 'pending', $status );
		$this->assertSame( 'spam', get_post_meta( $post_id, '_sortcapy_label', true ) );
	}

	public function test_an_unsure_answer_never_publishes(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'friendly', 0.7 ) );

		[ $status ] = $this->submit( 'Hello there.' );

		$this->assertSame( 'pending', $status );
	}

	public function test_an_outage_holds_the_entry_for_a_new_attempt(): void {
		$this->http->fail( 'cURL error 28: timed out' );

		[ $status, $post_id ] = $this->submit( 'We loved our stay, see you next summer.' );

		$this->assertSame( 'pending', $status );
		$this->assertNotEmpty( get_post_meta( $post_id, '_sortcapy_pending', true ), 'Marked for a new attempt.' );

		$item = $this->source->load( $post_id );
		$this->assertNotNull( $item );
		$this->assertSame( 'We loved our stay, see you next summer.', $item->state['text'] );
	}

	public function test_a_reviewer_publishes_or_holds_an_entry(): void {
		$post_id = self::factory()->post->create(
			array(
				'post_type'    => Guestbook::POST_TYPE,
				'post_status'  => 'pending',
				'post_content' => 'A message.',
			)
		);

		$this->assertSame( 'publish', $this->source->apply_review( 'publish', $post_id ) );
		$this->assertSame( 'publish', get_post_status( $post_id ) );
		$this->assertSame( 'hold', $this->source->apply_review( 'hold', $post_id ) );
		$this->assertSame( 'pending', get_post_status( $post_id ) );
		$this->assertNull( $this->source->apply_review( 'publish', $this->post_id ), 'Another post type is left alone.' );
	}
}
