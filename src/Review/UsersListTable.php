<?php
/**
 * SortCapy on the Users screen.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Review;

use SortCapy\Sources\Registrations\RegistrationsSource;
use WP_User;

/**
 * Users screen (users.php). Hooks checked in WordPress 7.1.4:
 * - `manage_users_columns` (get_column_headers(), screen.php l. 37, for the
 *   screen "users") and `manage_users_custom_column`, a **filter** that
 *   returns the cell (WP_Users_List_Table::single_row(),
 *   class-wp-users-list-table.php l. 632, with the output, the column name and
 *   the user ID);
 * - `restrict_manage_users` (extra_tablenav(), l. 330, top and bottom): the
 *   filters are printed at the top only, with their own Filter button since
 *   the screen has none;
 * - `users_list_table_query_args` (prepare_items(), l. 137): the WP_User_Query
 *   arguments, where the meta_query is added;
 * - `user_row_actions` (single_row(), l. 520): "Approve" for an account that
 *   waits for approval;
 * - `bulk_actions-users` and `handle_bulk_actions-users` (users.php l. 622,
 *   for actions core does not know; the nonce is bulk-users).
 */
final class UsersListTable extends ListTable {

	/**
	 * Meta type.
	 */
	public function object_type(): string {
		return 'user';
	}

	/**
	 * Screen identifier.
	 */
	public function screen_id(): string {
		return 'users';
	}

	/**
	 * Nonce of the Users list table form.
	 */
	protected function bulk_nonce_action(): string {
		return 'bulk-users';
	}

	/**
	 * Column, cell, filters, query and row action.
	 */
	protected function register_table_hooks(): void {
		add_filter( 'manage_users_columns', fn ( $columns ) => $this->add_column( $columns, 'posts' ) );
		add_filter(
			'manage_users_custom_column',
			function ( $output, $column, $user_id ) {
				if ( self::COLUMN === $column && $this->visible() ) {
					return $this->cell( (int) $user_id );
				}
				return $output;
			},
			10,
			3
		);
		add_action(
			'restrict_manage_users',
			function ( $which = 'top' ): void {
				if ( 'top' !== $which || ! $this->visible() ) {
					return;
				}
				echo '<div class="alignleft actions sortcapy-filters">';
				$this->filters();
				submit_button( __( 'Filter', 'sortcapy' ), '', 'sortcapy_filter', false );
				echo '</div>';
			}
		);
		add_filter( 'users_list_table_query_args', array( $this, 'query_args' ) );
		add_filter( 'user_row_actions', array( $this, 'row_actions' ), 10, 2 );
	}

	/**
	 * Adds the SortCapy filters to the user query.
	 *
	 * @param mixed $args WP_User_Query arguments.
	 * @return mixed
	 */
	public function query_args( mixed $args ): mixed {
		$clauses = $this->meta_query();
		if ( ! is_array( $args ) || array() === $clauses ) {
			return $args;
		}
		$existing           = isset( $args['meta_query'] ) && is_array( $args['meta_query'] ) ? array( $args['meta_query'] ) : array();
		$args['meta_query'] = array_merge( array( 'relation' => 'AND' ), $existing, $clauses ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Filter chosen by the reviewer, on the mirror meta.
		return $args;
	}

	/**
	 * "Approve" for an account that waits for approval or was blocked: the
	 * same link as correcting its label to the category whose action is
	 * "allow".
	 *
	 * @param mixed $actions Row actions.
	 * @param mixed $user    User.
	 * @return mixed
	 */
	public function row_actions( mixed $actions, mixed $user ): mixed {
		if ( ! is_array( $actions ) || ! $user instanceof WP_User || ! $this->visible() || RegistrationsSource::can_log_in( (int) $user->ID ) ) {
			return $actions;
		}
		$decision_id = $this->meta->read( 'user', (int) $user->ID )['decision_id'];
		$source      = $this->registry->get( 'registrations' );
		$category    = null === $source ? null : $this->settings->get( $source )->category_for_action( 'allow' );
		if ( $decision_id <= 0 || null === $category || null === $source || ! $source->can_review( (int) $user->ID ) ) {
			return $actions;
		}
		$actions['sortcapy_approve'] = sprintf(
			'<a href="%s" class="sortcapy-approve">%s</a>',
			esc_url( $this->links->url( $decision_id, Reviewer::CORRECT, $category->id ) ),
			esc_html__( 'Approve', 'sortcapy' )
		);
		return $actions;
	}

	/**
	 * The account's state, when SortCapy changed it.
	 *
	 * @param int $object_id User identifier.
	 */
	protected function extra( int $object_id ): string {
		$state = (string) get_user_meta( $object_id, RegistrationsSource::ACCOUNT, true );
		if ( '' === $state ) {
			return '';
		}
		return '<br /><span class="sortcapy-account sortcapy-account--' . esc_attr( $state ) . '">' . esc_html( RegistrationsSource::state_label( $state ) ) . '</span>';
	}
}
