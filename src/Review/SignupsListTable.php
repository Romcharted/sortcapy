<?php
/**
 * SortCapy in BuddyPress' Pending accounts screen.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Review;

use SortCapy\Sources\Community\SignupsSource;

/**
 * The SortCapy column on `users.php?page=bp-signups` (BuddyPress 14.5.4,
 * BP_Members_List_Table): `bp_members_signup_columns` (l. 169) and
 * `bp_members_signup_custom_column` (l. 504, with the sign-up object). The
 * sign-ups have no meta table: the cell reads the latest decision row, and
 * says whether SortCapy held the activation e-mail. The screen runs only
 * its own bulk actions and has no filter hook: column only.
 */
final class SignupsListTable extends ListTable {

	/**
	 * Object type.
	 */
	public function object_type(): string {
		return 'bp_signup';
	}

	/**
	 * Screen identifier.
	 */
	public function screen_id(): string {
		return 'users_page_bp-signups';
	}

	/**
	 * Not used: no bulk actions on this screen.
	 */
	protected function bulk_nonce_action(): string {
		return 'bulk-signups';
	}

	/**
	 * Column and cell only.
	 */
	public function register(): void {
		$this->register_table_hooks();
	}

	/**
	 * Column and cell.
	 */
	protected function register_table_hooks(): void {
		add_filter( 'bp_members_signup_columns', fn ( $columns ) => $this->add_column( $columns, 'registered' ) );
		add_filter(
			'bp_members_signup_custom_column',
			function ( $value = '', $column = '', $signup = null ) {
				if ( self::COLUMN !== $column || ! is_object( $signup ) || ! isset( $signup->signup_id ) || ! $this->visible() ) {
					return $value;
				}
				return $this->cell( (int) $signup->signup_id );
			},
			10,
			3
		);
	}

	/**
	 * Under the label: whether the activation e-mail was held.
	 *
	 * @param int $object_id Sign-up identifier.
	 */
	protected function extra( int $object_id ): string {
		$held = SignupsSource::is_held( $object_id );
		return '<br /><span class="sortcapy-state' . ( $held ? ' sortcapy-held' : '' ) . '">' . esc_html( SignupsSource::state_label( $object_id ) ) . '</span>';
	}
}
