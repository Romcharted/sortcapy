<?php
/**
 * Moderation e-mails during an outage.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\Comments;

use SortCapy\Db\MetaMirror;
use SortCapy\Sources\Registry;

/**
 * Akismet's approach (akismet_delay_moderation_email): while a comment waits
 * for a classification because Jev could not be reached, WordPress' "please
 * moderate" e-mail is held back. Once the comment is classified, the e-mail
 * is sent only if it still waits for moderation: a spam caught by the
 * recheck sends nothing. After 15 days without an answer, the comment stays
 * on hold and the e-mail is sent.
 *
 * Only e-mails actually held back are sent later (comment meta
 * `_sortcapy_notify_held`): reclassifying a held comment from the review
 * tools does not e-mail the moderators again.
 *
 * Hooks (WordPress 7.1.4): `notify_moderator` is applied by
 * wp_new_comment_notify_moderator() (on `comment_post`, after
 * `wp_insert_comment`, where the comment was marked pending) and again by
 * wp_notify_moderator() itself, which also honours the moderation_notify
 * option.
 */
final class CommentNotifications {

	public const HELD = '_sortcapy_notify_held';

	/**
	 * Builds the listener.
	 *
	 * @param MetaMirror $meta     Meta mirror.
	 * @param Registry   $registry Sources.
	 */
	public function __construct( private MetaMirror $meta, private Registry $registry ) {
	}

	/**
	 * Filter of notify_moderator.
	 *
	 * @param mixed $maybe_notify Whether to notify.
	 * @param mixed $comment_id   Comment identifier.
	 * @return mixed
	 */
	public function hold_back( mixed $maybe_notify, mixed $comment_id ): mixed {
		if ( ! $maybe_notify || ! is_numeric( $comment_id ) ) {
			return $maybe_notify;
		}
		$comment_id = (int) $comment_id;
		if ( 0 === $this->meta->pending_since( 'comment', $comment_id ) ) {
			return $maybe_notify;
		}
		update_comment_meta( $comment_id, self::HELD, 1 );
		return false;
	}

	/**
	 * Sends the held e-mail once the comment no longer waits for SortCapy.
	 *
	 * @param mixed $source_id Source identifier.
	 * @param mixed $object_id Comment identifier.
	 */
	public function release( mixed $source_id, mixed $object_id ): void {
		$source = is_string( $source_id ) ? $this->registry->get( $source_id ) : null;
		if ( null === $source || 'comment' !== $source->object_type() || ! is_numeric( $object_id ) ) {
			return;
		}
		$comment_id = (int) $object_id;
		if ( ! get_comment_meta( $comment_id, self::HELD, true ) ) {
			return;
		}
		delete_comment_meta( $comment_id, self::HELD );
		if ( 'unapproved' === wp_get_comment_status( $comment_id ) ) {
			wp_notify_moderator( $comment_id );
		}
	}
}
