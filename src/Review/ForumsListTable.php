<?php
/**
 * SortCapy in bbPress' Topics and Replies screens.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Review;

use SortCapy\Sources\Community\ForumsSource;
use WP_Query;

/**
 * The review tools on `edit.php?post_type=topic` and `edit.php?post_type=reply`
 * (bbPress 2.6.21 keeps core's posts list table and adds its columns with
 * `manage_{$post_type}_posts_columns`): the SortCapy column before "Created",
 * the label and status filters and the bulk actions, with the categories of
 * the Forums Source only. Same core hooks as PostsListTable.
 */
final class ForumsListTable extends ListTable {

	/**
	 * Post type of the screen handles() accepted.
	 *
	 * @var string
	 */
	private string $current = '';

	/**
	 * Meta type.
	 */
	public function object_type(): string {
		return 'post';
	}

	/**
	 * Only the Forums Source.
	 *
	 * @return list<string>
	 */
	protected function source_ids(): array {
		return array( 'forums' );
	}

	/**
	 * Screen identifier.
	 */
	public function screen_id(): string {
		return 'edit-' . $this->current;
	}

	/**
	 * Nonce of the posts list table form.
	 */
	protected function bulk_nonce_action(): string {
		return 'bulk-posts';
	}

	/**
	 * Whether this request is the list of topics or replies, with the Forums
	 * Source available.
	 *
	 * @param string $typenow Post type of the screen.
	 */
	public function handles( string $typenow ): bool {
		$source = $this->registry->get( 'forums' );
		if ( ! $source instanceof ForumsSource || ! $this->registry->is_available( $source ) ) {
			return false;
		}
		if ( ! in_array( $typenow, array( ForumsSource::topic_type(), ForumsSource::reply_type() ), true ) ) {
			return false;
		}
		$this->current = $typenow;
		return true;
	}

	/**
	 * Column, cell, filters and query.
	 */
	protected function register_table_hooks(): void {
		$type   = $this->current;
		$before = ForumsSource::topic_type() === $type ? 'bbp_topic_created' : 'bbp_reply_created';
		add_filter( "manage_{$type}_posts_columns", fn ( $columns ) => $this->add_column( $columns, $before ), 20 );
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
