<?php
/**
 * SortCapy on the list of posts.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Review;

use SortCapy\Sources\Posts\PostsSource;
use WP_Query;

/**
 * The list of the post type the Posts Source classifies (edit.php, screen
 * edit-{post_type}). Hooks checked in WordPress 7.1.4:
 * - `manage_{$post_type}_posts_columns` (WP_Posts_List_Table::get_columns(),
 *   class-wp-posts-list-table.php l. 755) and
 *   `manage_{$post_type}_posts_custom_column` (column_default(), l. 1508,
 *   with the column name and the post ID);
 * - `restrict_manage_posts` (extra_tablenav(), l. 593, with the post type and
 *   "top" or "bottom"), printed before core's Filter button;
 * - `pre_get_posts` (WP_Query::get_posts(), class-wp-query.php l. 1916): the
 *   list's main query, built by wp_edit_posts_query() (post.php l. 1239);
 * - `bulk_actions-edit-{$post_type}` and `handle_bulk_actions-edit-{$post_type}`
 *   (edit.php l. 222, after check_admin_referer( 'bulk-posts' ) l. 76).
 */
final class PostsListTable extends ListTable {

	/**
	 * Meta type.
	 */
	public function object_type(): string {
		return 'post';
	}

	/**
	 * Post type classified by the Posts Source ('' when it is not registered).
	 */
	public function post_type(): string {
		$source = $this->registry->get( 'posts' );
		return $source instanceof PostsSource ? $this->settings->get( $source )->option_string( 'post_type' ) : '';
	}

	/**
	 * Screen identifier.
	 */
	public function screen_id(): string {
		return 'edit-' . $this->post_type();
	}

	/**
	 * Nonce of the posts list table form.
	 */
	protected function bulk_nonce_action(): string {
		return 'bulk-posts';
	}

	/**
	 * Column, cell, filters and query.
	 */
	protected function register_table_hooks(): void {
		$type = $this->post_type();
		add_filter( "manage_{$type}_posts_columns", fn ( $columns ) => $this->add_column( $columns, 'date' ) );
		add_action(
			"manage_{$type}_posts_custom_column",
			function ( $column, $post_id ): void {
				if ( self::COLUMN === $column && $this->visible() ) {
					echo $this->cell( (int) $post_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in cell().
				}
			},
			10,
			2
		);
		add_action(
			'restrict_manage_posts',
			function ( $post_type = '', $which = 'top' ) use ( $type ): void {
				if ( $post_type === $type && 'top' === $which ) {
					$this->filters();
				}
			},
			10,
			2
		);
		add_action( 'pre_get_posts', array( $this, 'query' ) );
	}

	/**
	 * A term offered when the post was classified but not any more: its
	 * current name, or "Deleted term".
	 *
	 * @param string $label Label stored with the decision (t{term_id}).
	 */
	protected function missing_label( string $label ): string {
		$source = $this->registry->get( 'posts' );
		$term   = $source instanceof PostsSource ? $source->term_of( $label ) : null;
		return null === $term ? __( 'Deleted term', 'sortcapy' ) : $term->name;
	}

	/**
	 * Whether this request is the list of the classified post type.
	 *
	 * @param string $typenow Post type of the screen.
	 */
	public function handles( string $typenow ): bool {
		return '' !== $typenow && $typenow === $this->post_type();
	}

	/**
	 * Adds the SortCapy filters to the list's main query.
	 *
	 * @param mixed $query Query.
	 */
	public function query( mixed $query ): void {
		if ( ! $query instanceof WP_Query || ! $query->is_main_query() || ! is_admin() ) {
			return;
		}
		$clauses = $this->meta_query();
		if ( array() === $clauses ) {
			return;
		}
		$existing = $query->get( 'meta_query' );
		$query->set( 'meta_query', array_merge( array( 'relation' => 'AND' ), is_array( $existing ) && array() !== $existing ? array( $existing ) : array(), $clauses ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Filter chosen by the reviewer, on the mirror meta.
	}
}
