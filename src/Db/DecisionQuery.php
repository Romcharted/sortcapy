<?php
/**
 * Filter for decision rows.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Db;

/**
 * What DecisionRepository::search() returns. Empty strings and zeros mean
 * "no filter".
 */
final class DecisionQuery {

	public const NEWEST_FIRST = 'desc';
	public const OLDEST_FIRST = 'asc';

	/**
	 * Lowest confidence first; the failed attempts, which have none, lead.
	 */
	public const LEAST_SURE = 'least_sure';

	/**
	 * Pseudo-status of the review queue: pending_review or error.
	 */
	public const QUEUE = 'queue';

	/**
	 * Pseudo-status: blocked as spam with confidence (status auto, action
	 * spam), so that a reviewer can check what never reached anyone
	 * (kept spam of the form plugins without a spam folder).
	 */
	public const BLOCKED = 'blocked';

	/**
	 * Pseudo-status: sorted by SortCapy alone, nobody looked at it and
	 * nothing is expected from anyone.
	 */
	public const AUTOMATIC = 'automatic';

	/**
	 * Pseudo-status: a person confirmed or corrected it.
	 */
	public const REVIEWED = 'reviewed';

	public const MAX_PER_PAGE = 100;

	/**
	 * Builds a filter.
	 *
	 * @param string $source      Source identifier.
	 * @param string $status      Decision status, or one of the pseudo-statuses above.
	 * @param string $label       Category chosen by Jev.
	 * @param string $object_type Meta type.
	 * @param int    $object_id   Object identifier.
	 * @param bool   $latest      Only the newest row of each object.
	 * @param bool   $unreviewed  Only rows nobody reviewed.
	 * @param int    $page        Page, from 1.
	 * @param int    $per_page    Rows per page, 1 to MAX_PER_PAGE.
	 * @param string $order       NEWEST_FIRST, OLDEST_FIRST or LEAST_SURE.
	 * @param string $since       Decided from this UTC datetime (Y-m-d H:i:s).
	 * @param string $until       Decided before this UTC datetime (Y-m-d H:i:s).
	 */
	public function __construct(
		public readonly string $source = '',
		public readonly string $status = '',
		public readonly string $label = '',
		public readonly string $object_type = '',
		public readonly int $object_id = 0,
		public readonly bool $latest = false,
		public readonly bool $unreviewed = false,
		public readonly int $page = 1,
		public readonly int $per_page = 20,
		public readonly string $order = self::NEWEST_FIRST,
		public readonly string $since = '',
		public readonly string $until = '',
	) {
	}

	/**
	 * The review queue: the latest decision of each object, waiting for a
	 * human (pending_review or error) and not reviewed yet, oldest first unless asked otherwise.
	 *
	 * @param string $source   Source identifier, '' for every Source.
	 * @param string $status   pending_review, error, '' for both, or BLOCKED (spam blocked with confidence).
	 * @param int    $page     Page.
	 * @param int    $per_page Rows per page.
	 * @param string $label    Category chosen by Jev, '' for every category.
	 * @param string $order    OLDEST_FIRST, NEWEST_FIRST or LEAST_SURE.
	 */
	public static function queue( string $source = '', string $status = '', int $page = 1, int $per_page = 20, string $label = '', string $order = self::OLDEST_FIRST ): self {
		return new self(
			source: $source,
			status: '' === $status ? self::QUEUE : $status,
			label: $label,
			latest: true,
			unreviewed: true,
			page: max( 1, $page ),
			per_page: max( 1, min( self::MAX_PER_PAGE, $per_page ) ),
			order: $order,
		);
	}

	/**
	 * The history: the latest decision of each object, newest first, whether
	 * a person looked at it or not.
	 *
	 * @param string $source   Source identifier, '' for every Source.
	 * @param string $status   AUTOMATIC, REVIEWED, QUEUE (still waiting) or '' for all.
	 * @param string $label    Category chosen by Jev, '' for every category.
	 * @param string $since    From this UTC datetime, '' for no limit.
	 * @param string $until    Before this UTC datetime, '' for no limit.
	 * @param int    $page     Page.
	 * @param int    $per_page Rows per page.
	 */
	public static function history( string $source = '', string $status = '', string $label = '', string $since = '', string $until = '', int $page = 1, int $per_page = 20 ): self {
		return new self(
			source: $source,
			status: $status,
			label: $label,
			latest: true,
			unreviewed: self::QUEUE === $status,
			page: max( 1, $page ),
			per_page: max( 1, min( self::MAX_PER_PAGE, $per_page ) ),
			since: $since,
			until: $until,
		);
	}
}
