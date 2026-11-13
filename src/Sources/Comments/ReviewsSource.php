<?php
/**
 * WooCommerce product reviews Source.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\Comments;

use SortCapy\Sources\Category;
use SortCapy\Sources\Hook;
use SortCapy\Sources\Images\ImageRef;
use SortCapy\Sources\Item;
use SortCapy\Sources\Requirement;
use WP_Comment;

/**
 * Product reviews are comments of type `review`: WooCommerce sets that type
 * on `preprocess_comment` at priority 1 (WC_Comments::update_comment_type),
 * before core applies `pre_comment_approved`, and its REST route for reviews
 * goes through wp_allow_comment() too. So the hooks, rules and fallbacks are
 * those of the Comments Source; only the type, the criteria and one field
 * (the star rating) differ.
 *
 * The rating is sent because a one-star review is criticism, not abuse: it
 * gives Jev the context to tell the two apart. WooCommerce stores it on
 * comment_post (after the filter), so the pre stage reads the submitted
 * value, with the same checks as WC_Comments::add_comment_rating().
 */
final class ReviewsSource extends CommentsSource {

	/**
	 * Identifier.
	 */
	public function id(): string {
		return 'woocommerce_reviews';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return __( 'WooCommerce product reviews', 'sortcapy' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Sorts product reviews as they are posted: genuine reviews, even negative ones, are approved; spam and abuse are kept out of your shop.', 'sortcapy' );
	}

	/**
	 * Requires WooCommerce.
	 *
	 * @return list<Requirement>
	 */
	public function requires(): array {
		return array( new Requirement( 'class', 'WooCommerce', 'WooCommerce' ) );
	}

	/**
	 * Instructions of the Choice question.
	 */
	public function instructions(): string {
		return 'Classify this product review posted on an online shop.';
	}

	/**
	 * Comment meta where Customer Reviews for WooCommerce keeps the
	 * attachment ID of each photo uploaded with a review, one row per photo
	 * (CR_Reviews::REVIEWS_META_LCL_IMG, version 5.128.0). Its other meta,
	 * `ivole_review_image`, holds photos hosted elsewhere (URLs): never read.
	 */
	public const CUSREV_PHOTO_META = 'ivole_review_image2';

	/**
	 * Reviews can carry photos (Source API 1.10).
	 */
	public function supports_images(): bool {
		return true;
	}

	/**
	 * The review's photos: those Customer Reviews for WooCommerce stored in
	 * the Media Library, in upload order. Other photo plugins add theirs with
	 * the `sortcapy_item_images` filter.
	 *
	 * @param Item $item Item from load().
	 * @return list<ImageRef>
	 */
	public function images( Item $item ): array {
		if ( $item->object_id <= 0 ) {
			return array();
		}
		$refs = array();
		foreach ( (array) get_comment_meta( $item->object_id, self::CUSREV_PHOTO_META, false ) as $id ) {
			$ref = is_numeric( $id ) ? ImageRef::from_attachment( (int) $id ) : null;
			if ( null !== $ref ) {
				$refs[] = $ref;
			}
		}
		return $refs;
	}

	/**
	 * Default categories.
	 *
	 * @return list<Category>
	 */
	protected function default_categories(): array {
		return array(
			new Category( 'ham', __( 'Genuine review', 'sortcapy' ), 'A genuine review of the product, the delivery or the purchase, positive or negative, even short or badly written.', 'approve' ),
			new Category( 'spam', __( 'Spam', 'sortcapy' ), 'Advertising, links to other shops, scams, SEO or crypto offers, or text unrelated to the product.', 'spam' ),
			new Category( 'toxic', __( 'Abusive', 'sortcapy' ), 'Insults, harassment, hate speech or threats aimed at people (staff, other customers), rather than criticism of the product.', 'hold' ),
		);
	}

	/**
	 * Only reviews.
	 *
	 * @param string $type Comment type.
	 */
	protected function handles_type( string $type ): bool {
		return 'review' === $type;
	}

	/**
	 * Comment type of product reviews, for bulk queries.
	 *
	 * @return list<string>
	 */
	protected function comment_types(): array {
		return array( 'review' );
	}

	/**
	 * What the state calls the item.
	 */
	protected function content_type(): string {
		return 'product review';
	}

	/**
	 * Product categories.
	 */
	protected function taxonomy(): string {
		return 'product_cat';
	}

	/**
	 * The star rating, 1 to 5, when there is one.
	 *
	 * @param string          $stage   Hook::PRE or 'load'.
	 * @param WP_Comment|null $comment Stored comment ('load' only).
	 * @return array<string, mixed>
	 */
	protected function extra_state( string $stage, ?WP_Comment $comment ): array {
		$rating = null;
		if ( Hook::PRE === $stage && ! self::is_rest_path() ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Product reviews are posted through the core comment form, which carries no nonce (as in WC_Comments); the value is range checked and cast below.
			$raw    = isset( $_POST['rating'] ) && is_scalar( $_POST['rating'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['rating'] ) ) : '';
			$rating = is_numeric( $raw ) ? (int) $raw : null;
		} elseif ( null !== $comment ) {
			$stored = get_comment_meta( (int) $comment->comment_ID, 'rating', true );
			$rating = is_numeric( $stored ) ? (int) $stored : null;
		}

		return null !== $rating && $rating >= 1 && $rating <= 5 ? array( 'rating' => $rating ) : array();
	}
}
