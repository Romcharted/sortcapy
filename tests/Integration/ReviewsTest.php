<?php
/**
 * WooCommerce product reviews, against the WooCommerce installed in wp-env.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Sources\Registry;
use SortCapy\Tests\Integration\Support\FakeHttp;
use SortCapy\Tests\Integration\Support\SourceTestCase;

require_once __DIR__ . '/Support/SourceTestCase.php';

/**
 * WC_Comments::update_comment_type (preprocess_comment, priority 1) turns a
 * comment on a product posted from the site into a `review`, before core
 * applies pre_comment_approved. The rating is stored later (comment_post).
 *
 * @covers \SortCapy\Sources\Comments\ReviewsSource
 * @covers \SortCapy\Sources\Comments\CommentsSource
 */
final class ReviewsTest extends SourceTestCase {

	private int $product_id = 0;

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not installed in this test site.' );
		}

		$this->product_id = self::factory()->post->create(
			array(
				'post_type'   => 'product',
				'post_title'  => 'Organic cotton T-shirt',
				'post_status' => 'publish',
			)
		);
		$term             = wp_insert_term( 'Clothing', 'product_cat' );
		wp_set_object_terms( $this->product_id, (int) $term['term_id'], 'product_cat' );
	}

	public function tear_down(): void {
		unset( $_POST['comment_post_ID'], $_POST['rating'] );
		parent::tear_down();
	}

	private function review( string $content, int $rating ): int {
		// What the product page's review form posts.
		$_POST['comment_post_ID'] = (string) $this->product_id;
		$_POST['rating']          = (string) $rating;

		$id = $this->post_comment( $content, array( 'comment_post_ID' => $this->product_id ) );
		$this->assertIsInt( $id );
		$this->assertSame( 'review', get_comment( $id )->comment_type );
		return $id;
	}

	public function test_the_reviews_source_is_available_with_woocommerce(): void {
		$registry = $this->container_get( Registry::class );
		$this->assertTrue( $registry->is_available( $registry->get( 'woocommerce_reviews' ) ) );
	}

	public function test_a_negative_but_genuine_review_is_approved_with_its_rating_sent(): void {
		$this->enable( 'woocommerce_reviews' );
		$this->http->respond( 200, FakeHttp::choice_body( 'ham', 0.91 ) );

		$id = $this->review( 'Shrank after the first wash. Disappointed.', 1 );

		$this->assertSame( '1', $this->status_of( $id ) );
		$state = $this->sent_state();
		$this->assertSame( 'product review', $state['type'] );
		$this->assertSame( 1, $state['rating'] );
		$this->assertSame( 'product', $state['post_type'] );
		$this->assertSame( 'Organic cotton T-shirt', $state['post_title'] );
		$this->assertSame( array( 'Clothing' ), $state['categories'] );
		$this->assertSame( 'Classify this product review posted on an online shop.', $this->http->sent_body()['questions']['category']['instructions'] );
		$this->assertSame( 'woocommerce_reviews', $this->decisions( $id )[0]['source'] );
	}

	public function test_review_spam_goes_to_spam_and_reclassification_reads_the_stored_rating(): void {
		$this->enable( 'woocommerce_reviews' );
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.98 ) );
		$spam = $this->review( 'Cheap replica watches at http://replica.example', 5 );
		$this->assertSame( 'spam', $this->status_of( $spam ) );

		// Outage, then recheck: the rating now comes from the comment meta.
		$held = $this->review( 'Great fit, true to size.', 4 );
		$this->assertSame( '0', $this->status_of( $held ) );
		unset( $_POST['rating'] );
		$this->http->respond( 200, FakeHttp::choice_body( 'ham', 0.96 ) );
		$this->run_queue( 'woocommerce_reviews', $held );

		$this->assertSame( '1', $this->status_of( $held ) );
		$last = count( $this->http->requests ) - 1;
		$this->assertSame( 4, $this->sent_state( $last )['rating'] );
	}

	public function test_reviews_are_not_classified_by_the_comments_source(): void {
		$this->enable( 'comments' );

		$id = $this->review( 'Lovely colour.', 5 );

		$this->assertCount( 0, $this->http->requests );
		$this->assertSame( array(), $this->decisions( $id ) );
	}
}
