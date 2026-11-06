<?php
/**
 * SortCapy on the Comments screen.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Review;

/**
 * Comments screen (edit-comments.php). Hooks checked in WordPress 7.1.4:
 * - `manage_edit-comments_columns` (screen.php, get_column_headers()) and
 *   `manage_comments_custom_column` (class-wp-comments-list-table.php,
 *   column_default(), with the column name and the comment ID);
 * - `restrict_manage_comments` (extra_tablenav(), top only, printed with the
 *   Filter button when the list has items);
 * - `comments_list_table_query_args` (prepare_items(), since 5.1): the
 *   get_comments() arguments, where the meta_query is added;
 * - `bulk_actions-edit-comments` and `handle_bulk_actions-edit-comments`
 *   (edit-comments.php, after check_admin_referer( 'bulk-comments' ) and only
 *   for actions core does not know).
 */
final class CommentsListTable extends ListTable {

	/**
	 * Meta type.
	 */
	public function object_type(): string {
		return 'comment';
	}

	/**
	 * Screen identifier.
	 */
	public function screen_id(): string {
		return 'edit-comments';
	}

	/**
	 * Nonce of the Comments list table form.
	 */
	protected function bulk_nonce_action(): string {
		return 'bulk-comments';
	}

	/**
	 * Column, cell, filters and query.
	 */
	protected function register_table_hooks(): void {
		add_filter( 'manage_edit-comments_columns', fn ( $columns ) => $this->add_column( $columns, 'response' ) );
		add_action(
			'manage_comments_custom_column',
			function ( $column, $comment_id ): void {
				if ( self::COLUMN === $column && $this->visible() ) {
					echo $this->cell( (int) $comment_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in cell().
				}
			},
			10,
			2
		);
		add_action( 'restrict_manage_comments', array( $this, 'filters' ) );
		add_filter( 'comments_list_table_query_args', array( $this, 'query_args' ) );
	}

	/**
	 * Adds the SortCapy filters to the comment query.
	 *
	 * @param mixed $args get_comments() arguments.
	 * @return mixed
	 */
	public function query_args( mixed $args ): mixed {
		$clauses = $this->meta_query();
		if ( ! is_array( $args ) || array() === $clauses ) {
			return $args;
		}
		$existing           = isset( $args['meta_query'] ) && is_array( $args['meta_query'] ) ? array( $args['meta_query'] ) : array();
		$args['meta_query'] = array_merge( array( 'relation' => 'AND' ), $existing, $clauses ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Filter chosen by the moderator, on the mirror meta.
		return $args;
	}
}
