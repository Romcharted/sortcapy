<?php
/**
 * WordPress personal data eraser.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Privacy;

use SortCapy\Db\MetaMirror;
use SortCapy\Db\PrivacyRepository;
use SortCapy\Db\ShadowRepository;
use SortCapy\Stats\ModelHistory;

/**
 * Erases, from Tools > Erase Personal Data, what SortCapy stored about a
 * person: the decisions about their objects and the copy of the latest one
 * in the object's meta. For an account, the reviews and bulk jobs it made
 * are kept but no longer point to it. Feedback rows tied to an erased
 * decision are kept, detached: they hold no text and no person.
 *
 * The objects themselves (comments, messages, accounts) belong to WordPress
 * and the form plugins, which erase them with their own erasers.
 */
final class Eraser {

	public const ID = 'sortcapy';

	/**
	 * Builds the eraser.
	 *
	 * @param PersonalObjects   $objects Decisions by e-mail address.
	 * @param PrivacyRepository $repo    Tables.
	 * @param MetaMirror        $meta    Meta mirror.
	 * @param ModelHistory      $history Who changed the model.
	 * @param ShadowRepository  $shadow  Answers of the shadow model.
	 */
	public function __construct( private PersonalObjects $objects, private PrivacyRepository $repo, private MetaMirror $meta, private ModelHistory $history, private ShadowRepository $shadow ) {
	}

	/**
	 * Adds the eraser (filter `wp_privacy_personal_data_erasers`), before
	 * every other one: WordPress runs them in this order, and those of the
	 * comments, forms and orders remove the address that tells whose
	 * decisions these are.
	 *
	 * @param mixed $erasers Registered erasers.
	 * @return array<mixed>
	 */
	public function register( mixed $erasers ): array {
		$own = array(
			self::ID => array(
				'eraser_friendly_name' => __( 'SortCapy', 'sortcapy' ),
				'callback'             => array( $this, 'erase' ),
			),
		);
		return $own + ( is_array( $erasers ) ? $erasers : array() );
	}

	/**
	 * One page of the erasure. Deleting decisions does not change which
	 * objects belong to the person, so the pages stay stable.
	 *
	 * @param string $email E-mail address.
	 * @param int    $page  Page, from 1.
	 * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
	 */
	public function erase( string $email, int $page = 1 ): array {
		$email   = sanitize_email( $email );
		$page    = max( 1, $page );
		$removed = 0;
		if ( '' === $email ) {
			return array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			);
		}

		$result = $this->objects->page( $email, $page );
		foreach ( $result['groups'] as $group ) {
			$ids      = array_map( static fn ( array $row ): int => is_numeric( $row['id'] ?? null ) ? (int) $row['id'] : 0, $group['decisions'] );
			$removed += $this->shadow->delete_for_decisions( $ids );
			$removed += $this->shadow->delete_for_objects( $group['source']->object_type(), $group['object_ids'] );
			$removed += $this->repo->delete_decisions( $ids );
			foreach ( $group['object_ids'] as $object_id ) {
				$removed += $this->meta->forget( $group['source']->object_type(), $object_id );
			}
		}

		$messages = array();
		$user     = get_user_by( 'email', $email );
		if ( 1 === $page && $user instanceof \WP_User ) {
			$anonymised = $this->repo->forget_user( (int) $user->ID ) + $this->history->forget_user( (int) $user->ID );
			if ( $anonymised > 0 ) {
				$removed   += $anonymised;
				$messages[] = __( 'SortCapy kept the reviews and bulk jobs of this account without its name: they help calibrate the thresholds and hold no text.', 'sortcapy' );
			}
		}

		return array(
			'items_removed'  => $removed > 0,
			'items_retained' => false,
			'messages'       => $messages,
			'done'           => $result['done'],
		);
	}
}
