<?php
/**
 * SortCapy in BuddyPress' Activity screen.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Review;

use SortCapy\Sources\Community\ActivitySource;

/**
 * The review tools on `admin.php?page=bp-activity` (BuddyPress 14.5.4,
 * BP_Activity_List_Table, which is not a core screen):
 *
 * - the SortCapy column: `bp_activity_list_table_get_columns` (l. 436) and
 *   `bp_activity_admin_get_custom_column` (l. 863, with the row as an array).
 *   Under the label, an activity SortCapy hid for a review says "Held for
 *   review", not "Spam", although BuddyPress lists it under Spam: an admin
 *   emptying the spam must not delete it by mistake.
 * - filters: the screen has no hook next to its Filter button, so the labels,
 *   "Waiting for review" and "Held for review" are links in its views row
 *   (`bp_activity_list_table_get_views`, l. 388); the list query gets the
 *   condition through `bp_activity_get_where_conditions`
 *   (class-bp-activity-activity.php), on the meta mirror.
 * - no SortCapy bulk actions: BuddyPress' screen only runs its own.
 */
final class ActivityListTable extends ListTable {

	public const FILTER_HELD = 'sortcapy_held';

	/**
	 * Meta type.
	 */
	public function object_type(): string {
		return 'activity';
	}

	/**
	 * Screen identifier.
	 */
	public function screen_id(): string {
		return 'toplevel_page_bp-activity';
	}

	/**
	 * Not used: no bulk actions on this screen.
	 */
	protected function bulk_nonce_action(): string {
		return 'bulk-activities';
	}

	/**
	 * Column, cell, views and query (no bulk actions).
	 */
	public function register(): void {
		$this->register_table_hooks();
	}

	/**
	 * Column, cell, views and query.
	 */
	protected function register_table_hooks(): void {
		add_filter( 'bp_activity_list_table_get_columns', fn ( $columns ) => $this->add_column( $columns, 'response' ) );
		add_filter(
			'bp_activity_admin_get_custom_column',
			function ( $value = '', $column = '', $item = array() ) {
				if ( self::COLUMN !== $column || ! is_array( $item ) || ! $this->visible() ) {
					return $value;
				}
				return $this->cell( (int) ( $item['id'] ?? 0 ) );
			},
			10,
			3
		);
		add_action(
			'bp_activity_list_table_get_views',
			function ( $url_base = '' ): void {
				$this->views( is_string( $url_base ) ? $url_base : '' );
			}
		);
		add_filter(
			'bp_activity_get_where_conditions',
			fn ( $where = array() ) => $this->where( $where )
		);
	}

	/**
	 * Under the label: "Held for review" or "Spam" for a hidden activity.
	 *
	 * @param int $object_id Activity identifier.
	 */
	protected function extra( int $object_id ): string {
		$activity = ActivitySource::activity( $object_id );
		if ( null === $activity || empty( $activity->is_spam ) ) {
			return '';
		}
		$held = ActivitySource::is_held( $object_id );
		return '<br /><span class="sortcapy-state' . ( $held ? ' sortcapy-held' : '' ) . '">' . esc_html( ActivitySource::state_label( $activity ) ) . '</span>';
	}

	/**
	 * The filter links, after BuddyPress' views.
	 *
	 * @param string $url_base URL of the screen.
	 */
	public function views( string $url_base ): void {
		if ( ! $this->visible() || '' === $url_base ) {
			return;
		}
		$links = array();
		foreach ( $this->categories() as $id => $name ) {
			$links[] = array(
				add_query_arg( self::FILTER_LABEL, $id, $url_base ),
				/* translators: %s: category name, e.g. Spam. */
				sprintf( __( 'SortCapy: %s', 'sortcapy' ), $name ),
				self::requested( self::FILTER_LABEL ) === $id,
			);
		}
		$links[] = array(
			add_query_arg( self::FILTER_STATUS, 'pending_review', $url_base ),
			__( 'Waiting for review', 'sortcapy' ),
			'pending_review' === self::requested( self::FILTER_STATUS ),
		);
		$links[] = array(
			add_query_arg(
				array(
					'activity_status' => 'spam',
					self::FILTER_HELD => '1',
				),
				$url_base
			),
			__( 'Held for review', 'sortcapy' ),
			'1' === self::requested( self::FILTER_HELD ),
		);
		foreach ( $links as $link ) {
			printf(
				'<li class="sortcapy-view">| <a href="%s"%s>%s</a></li>',
				esc_url( $link[0] ),
				$link[2] ? ' class="current" aria-current="page"' : '',
				esc_html( $link[1] )
			);
		}
	}

	/**
	 * Adds the requested filters to BuddyPress' activity query.
	 *
	 * @param mixed $where Where conditions (filter value).
	 * @return mixed
	 */
	public function where( mixed $where ): mixed {
		global $wpdb;
		$table = _get_meta_table( 'activity' );
		if ( ! is_array( $where ) || false === $table || ! is_admin() ) {
			return $where;
		}
		$clauses = $this->meta_query();
		if ( '1' === self::requested( self::FILTER_HELD ) && $this->visible() ) {
			$clauses[] = array(
				'key'   => ActivitySource::HELD,
				'value' => '1',
			);
		}
		foreach ( $clauses as $index => $clause ) {
			$key = 'sortcapy_' . $index;
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The meta table name comes from the meta API.
			$where[ $key ] = $wpdb->prepare( "a.id IN ( SELECT activity_id FROM {$table} WHERE meta_key = %s AND meta_value = %s )", $clause['key'], $clause['value'] );
		}
		return $where;
	}
}
