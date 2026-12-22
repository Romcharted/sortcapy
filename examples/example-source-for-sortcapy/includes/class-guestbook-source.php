<?php
/**
 * The SortCapy Source of the guestbook.
 *
 * @package ExampleSourceForSortCapy
 */

declare(strict_types=1);

namespace ExampleSourceForSortCapy;

use SortCapy\Pipeline\Decision;
use SortCapy\Sources\Applied;
use SortCapy\Sources\Category;
use SortCapy\Sources\Hook;
use SortCapy\Sources\Item;
use SortCapy\Sources\Preview;
use SortCapy\Sources\Source;
use SortCapy\Sources\SourceSettings;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Sorts guestbook entries (Source API 1.1). SortCapy calls the model, applies
 * the thresholds, stores the decision, retries after an outage and offers
 * the entry for review; this class only says what to send and what to do
 * with the answer. Guide: docs/sources.md of the SortCapy repository.
 */
final class Guestbook_Source extends Source {

	/**
	 * Identifier stored with every decision: never change it once published.
	 */
	public function id(): string {
		return 'example_guestbook';
	}

	/**
	 * Name on SortCapy > Integrations.
	 */
	public function label(): string {
		return __( 'Guestbook (example)', 'example-source-for-sortcapy' );
	}

	/**
	 * Description on SortCapy > Integrations.
	 */
	public function description(): string {
		return __( 'Publishes friendly guestbook entries at once and holds the others for a moderator.', 'example-source-for-sortcapy' );
	}

	/**
	 * Version 1.1 added apply_review(), can_review() and preview().
	 */
	public function min_core_version(): string {
		return '1.1';
	}

	/**
	 * Entries are posts: SortCapy mirrors the decision in their post meta.
	 */
	public function object_type(): string {
		return 'post';
	}

	/**
	 * Nothing: the guestbook is part of this plugin. A Source for another
	 * plugin lists it here, for example
	 * `new Requirement( 'class', 'Acme_Forms', 'Acme Forms' )`: SortCapy then
	 * greys the Source out while that plugin is missing.
	 */
	public function requires(): array {
		return array();
	}

	/**
	 * The two hooks of the guestbook.
	 */
	public function hooks(): array {
		return array(
			new Hook( Guestbook::STATUS_FILTER, Hook::PRE, 10, 2 ),
			new Hook( Guestbook::SAVED_ACTION, Hook::POST, 10, 2 ),
		);
	}

	/**
	 * What a category can do.
	 */
	public function outcomes(): array {
		return array(
			'publish' => __( 'Publish', 'example-source-for-sortcapy' ),
			'hold'    => __( 'Hold for a moderator', 'example-source-for-sortcapy' ),
		);
	}

	/**
	 * Off by default, like every Source: the site owner turns it on.
	 */
	public function default_settings(): SourceSettings {
		return new SourceSettings(
			false,
			0.85,
			0.6,
			array(
				new Category( 'friendly', __( 'Friendly message', 'example-source-for-sortcapy' ), 'A message for the site owner or the other visitors: thanks, a memory, a greeting.', 'publish' ),
				new Category( 'spam', __( 'Spam', 'example-source-for-sortcapy' ), 'Advertising, links to other sites, scams or text that makes no sense.', 'hold' ),
				new Category( 'abusive', __( 'Abusive', 'example-source-for-sortcapy' ), 'Insults, harassment or hateful content.', 'hold' ),
			)
		);
	}

	/**
	 * The instruction the model reads, in English.
	 */
	public function instructions(): string {
		return 'Classify this message left in the guestbook of a website.';
	}

	/**
	 * Builds the item from the hook arguments.
	 *
	 * Pre stage: ( $status, $entry ) of the filter. Post stage: ( $post_id,
	 * $entry ) of the action. Only the message is sent, never the name.
	 *
	 * @param string            $stage Hook::PRE or Hook::POST.
	 * @param array<int, mixed> $args  Hook arguments.
	 */
	public function extract( string $stage, array $args ): ?Item {
		$entry   = $args[1] ?? null;
		$message = is_array( $entry ) && isset( $entry['message'] ) && is_string( $entry['message'] ) ? $entry['message'] : '';
		if ( '' === $message ) {
			return null;
		}

		if ( Hook::POST === $stage ) {
			$post_id = is_numeric( $args[0] ?? null ) ? (int) $args[0] : 0;
			return $post_id > 0 ? new Item( array(), self::correlation( $message ), $post_id ) : null;
		}

		// A moderator is never held back, and costs no request.
		$trusted = current_user_can( 'edit_others_posts' );
		return new Item( self::state( $message ), self::correlation( $message ), 0, $trusted );
	}

	/**
	 * Rebuilds the item of a stored entry (new attempts after an outage,
	 * "Reclassify" on SortCapy > To review).
	 *
	 * @param int $object_id Entry.
	 */
	public function load( int $object_id ): ?Item {
		$post = self::entry( $object_id );
		return null === $post ? null : new Item( self::state( $post->post_content ), self::correlation( $post->post_content ), $object_id );
	}

	/**
	 * Pre stage: the status the filter returns. Only a sure "publish"
	 * publishes; anything else (suggested, to review, an outage) keeps the
	 * guestbook's own default, "pending".
	 *
	 * @param Decision          $decision Decision.
	 * @param Item              $item     Item.
	 * @param array<int, mixed> $args     Hook arguments.
	 */
	public function apply( Decision $decision, Item $item, array $args ): Applied {
		$publish = Decision::AUTO === $decision->status && 'publish' === $decision->action;
		return new Applied( $publish ? 'publish' : 'pending', $publish ? 'publish' : 'hold' );
	}

	/**
	 * After an outage: acts only if the entry still waits, so a moderator's
	 * choice is never overridden.
	 *
	 * @param Decision $decision Decision.
	 * @param Item     $item     Item.
	 */
	public function apply_later( Decision $decision, Item $item ): ?string {
		$post = self::entry( $item->object_id );
		if ( null === $post || 'pending' !== $post->post_status ) {
			return null;
		}
		$applied = $this->apply( $decision, $item, array() );
		if ( 'publish' === $applied->value ) {
			wp_update_post(
				array(
					'ID'          => $post->ID,
					'post_status' => 'publish',
				)
			);
		}
		return $applied->action;
	}

	/**
	 * A moderator confirmed or corrected the decision: apply their choice.
	 *
	 * @param string $action    Action of the chosen category.
	 * @param int    $object_id Entry.
	 */
	public function apply_review( string $action, int $object_id ): ?string {
		$post = self::entry( $object_id );
		if ( null === $post ) {
			return null;
		}
		wp_update_post(
			array(
				'ID'          => $post->ID,
				'post_status' => 'publish' === $action ? 'publish' : 'pending',
			)
		);
		return $action;
	}

	/**
	 * SortCapy already checked review_sortcapy; the entry's own capability too.
	 *
	 * @param int $object_id Entry.
	 */
	public function can_review( int $object_id ): bool {
		return parent::can_review( $object_id ) && current_user_can( 'edit_post', $object_id );
	}

	/**
	 * What SortCapy > To review shows (wp-admin only, never sent to the model).
	 *
	 * @param int $object_id Entry.
	 */
	public function preview( int $object_id ): ?Preview {
		$post = self::entry( $object_id );
		if ( null === $post ) {
			return null;
		}
		return new Preview(
			__( 'Guestbook entry', 'example-source-for-sortcapy' ),
			Preview::excerpt( $post->post_content ),
			Guestbook::author( $post ),
			(string) get_edit_post_link( $post, 'raw' ),
			$post->post_status
		);
	}

	/**
	 * What the model reads: the message and nothing personal.
	 *
	 * @param string $message Message.
	 * @return array<string, string>
	 */
	private static function state( string $message ): array {
		return array(
			'type' => 'guestbook entry',
			'text' => wp_strip_all_tags( $message ),
		);
	}

	/**
	 * The same key in both stages, so SortCapy ties the decision of the pre
	 * stage to the entry saved afterwards.
	 *
	 * @param string $message Message.
	 */
	private static function correlation( string $message ): string {
		return 'guestbook:' . md5( trim( $message ) );
	}

	/**
	 * A guestbook entry, or null.
	 *
	 * @param int $object_id Post ID.
	 */
	private static function entry( int $object_id ): ?WP_Post {
		$post = $object_id > 0 ? get_post( $object_id ) : null;
		return $post instanceof WP_Post && Guestbook::POST_TYPE === $post->post_type ? $post : null;
	}
}
