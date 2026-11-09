<?php
/**
 * The group a Source is listed under in the admin.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources;

use SortCapy\Sources\Custom\CustomSource;
use SortCapy\Sources\Forms\FormSource;

/**
 * SortCapy > Sources lists the Sources in four groups (lot 17), anti-spam
 * first: contact forms, comments and reviews, registrations and
 * communities, then everything else under "More sources". A Source of
 * another plugin that extends FormSource joins the forms; any other one
 * goes to "More sources". Custom Sources, created in the admin (lot 18
 * bis), have a group of their own, last. Not part of the Source contract:
 * the core decides.
 */
final class SourceGroup {

	public const FORMS     = 'forms';
	public const COMMENTS  = 'comments';
	public const COMMUNITY = 'community';
	public const MORE      = 'more';
	public const CUSTOM    = 'custom';

	/**
	 * The core Sources of each group but the forms (found by their class).
	 */
	private const IDS = array(
		'comments'            => self::COMMENTS,
		'woocommerce_reviews' => self::COMMENTS,
		'registrations'       => self::COMMUNITY,
		'forums'              => self::COMMUNITY,
		'activity'            => self::COMMUNITY,
		'bp_signups'          => self::COMMUNITY,
	);

	/**
	 * The group of a Source.
	 *
	 * @param Source $source Source.
	 */
	public static function of( Source $source ): string {
		if ( $source instanceof FormSource ) {
			return self::FORMS;
		}
		if ( $source instanceof CustomSource ) {
			return self::CUSTOM;
		}
		return self::IDS[ $source->id() ] ?? self::MORE;
	}
}
