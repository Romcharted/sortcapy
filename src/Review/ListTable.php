<?php
/**
 * SortCapy in a core list table.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Review;

use SortCapy\Capabilities;
use SortCapy\Db\MetaMirror;
use SortCapy\Pipeline\Decision;
use SortCapy\Sources\Registry;
use SortCapy\Sources\SourceSettingsStore;

/**
 * The review tools added to a core list table, for one meta type: a column
 * (label, confidence, status, Confirm / Correct), filters on the meta mirror,
 * and bulk actions. CommentsListTable, PostsListTable and UsersListTable add
 * their screens' hook names.
 *
 * Hooks shared by every core list table (wp-admin/includes/class-wp-list-table.php,
 * WordPress 7.1.4):
 * - `bulk_actions-{$screen_id}`: an array value is rendered as an optgroup
 *   (since 5.6), used for "Change SortCapy label to";
 * - `handle_bulk_actions-{$screen_id}`: called after core's
 *   check_admin_referer( 'bulk-{plural}' ) for actions core does not know;
 *   returns the redirect URL.
 *
 * Everything is shown to, and accepted from, users with review_sortcapy only.
 */
abstract class ListTable {

	public const COLUMN = 'sortcapy';

	public const FILTER_LABEL  = 'sortcapy_label';
	public const FILTER_STATUS = 'sortcapy_status';

	public const BULK_CONFIRM    = 'sortcapy_confirm';
	public const BULK_RECLASSIFY = 'sortcapy_reclassify';
	public const BULK_LABEL      = 'sortcapy_label__';

	/**
	 * Builds the integration.
	 *
	 * @param Registry            $registry Sources.
	 * @param SourceSettingsStore $settings Source settings.
	 * @param MetaMirror          $meta     Meta mirror.
	 * @param Reviewer            $reviewer Review actions.
	 * @param ReviewLinks         $links    Row action links and notices.
	 */
	public function __construct(
		protected Registry $registry,
		protected SourceSettingsStore $settings,
		protected MetaMirror $meta,
		protected Reviewer $reviewer,
		protected ReviewLinks $links,
	) {
	}

	/**
	 * Meta type of the listed objects: comment, post or user.
	 */
	abstract public function object_type(): string;

	/**
	 * Screen identifier of the list table (edit-comments, edit-post, users).
	 */
	abstract public function screen_id(): string;

	/**
	 * Nonce action core checks before handle_bulk_actions (bulk-comments…).
	 */
	abstract protected function bulk_nonce_action(): string;

	/**
	 * Adds the hooks specific to this list table (columns, cell, filters, query).
	 */
	abstract protected function register_table_hooks(): void;

	/**
	 * Adds every hook. Called on admin_init.
	 */
	public function register(): void {
		$this->register_table_hooks();
		add_filter( 'bulk_actions-' . $this->screen_id(), array( $this, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-' . $this->screen_id(), array( $this, 'handle_bulk_actions' ), 10, 3 );
	}

	/**
	 * Whether the current user sees the SortCapy tools.
	 */
	public function visible(): bool {
		return current_user_can( Capabilities::REVIEW ) && array() !== $this->categories();
	}

	/**
	 * Adds the SortCapy column before the given one, or at the end.
	 *
	 * @param mixed  $columns Columns (filter value).
	 * @param string $before  Column the SortCapy one goes before.
	 * @return mixed
	 */
	public function add_column( mixed $columns, string $before ): mixed {
		if ( ! is_array( $columns ) || ! $this->visible() ) {
			return $columns;
		}
		$result = array();
		foreach ( $columns as $key => $label ) {
			if ( $key === $before ) {
				$result[ self::COLUMN ] = __( 'SortCapy', 'sortcapy' );
			}
			$result[ $key ] = $label;
		}
		if ( ! isset( $result[ self::COLUMN ] ) ) {
			$result[ self::COLUMN ] = __( 'SortCapy', 'sortcapy' );
		}
		return $result;
	}

	/**
	 * The cell of one object: label, confidence, status and links.
	 *
	 * @param int $object_id Object identifier.
	 */
	public function cell( int $object_id ): string {
		$mirror = $this->meta->read( $this->object_type(), $object_id );
		if ( $mirror['decision_id'] <= 0 ) {
			return '<span class="sortcapy-none" aria-hidden="true">—</span><span class="screen-reader-text">' . esc_html__( 'Not classified', 'sortcapy' ) . '</span>';
		}

		$categories = $this->categories();
		$label      = '' === $mirror['label'] ? null : $mirror['label'];
		$reviewed   = in_array( $mirror['status'], array( Reviewer::STATUS_CONFIRMED, Reviewer::STATUS_CORRECTED ), true );

		$html = '<div class="sortcapy-cell" data-sortcapy-status="' . esc_attr( $mirror['status'] ) . '">';
		if ( null !== $label ) {
			$html .= '<strong class="sortcapy-label">' . esc_html( $categories[ $label ] ?? $this->missing_label( $label ) ) . '</strong> ';
		}
		if ( null !== $mirror['confidence'] && ! $reviewed ) {
			$html .= self::pill( $mirror['confidence'] );
		}
		$html .= '<br /><span class="sortcapy-status">' . esc_html( self::status_label( $mirror['status'] ) ) . '</span>';
		$html .= $this->extra( $object_id );

		$links = array();
		if ( null !== $label && ! $reviewed ) {
			$links[] = sprintf(
				'<a href="%s" class="sortcapy-confirm">%s</a>',
				esc_url( $this->links->url( $mirror['decision_id'], Reviewer::CONFIRM ) ),
				esc_html__( 'Confirm', 'sortcapy' )
			);
		}
		$choices = array();
		foreach ( $categories as $id => $name ) {
			if ( $id === $label ) {
				continue;
			}
			$choices[] = sprintf(
				'<li><a href="%s" data-sortcapy-label="%s">%s</a></li>',
				esc_url( $this->links->url( $mirror['decision_id'], Reviewer::CORRECT, $id ) ),
				esc_attr( $id ),
				esc_html( $name )
			);
		}
		$choices[] = sprintf(
			'<li><a href="%s" class="sortcapy-reclassify">%s</a></li>',
			esc_url( $this->links->url( $mirror['decision_id'], Reviewer::RECLASSIFY ) ),
			esc_html__( 'Reclassify', 'sortcapy' )
		);
		$links[]   = '<details class="sortcapy-correct"><summary>' . esc_html__( 'Correct', 'sortcapy' ) . '</summary><ul>' . implode( '', $choices ) . '</ul></details>';

		$html .= '<div class="sortcapy-actions">' . implode( ' ', $links ) . '</div></div>';
		return $html;
	}

	/**
	 * Name shown for a label that is no longer a category (a category removed
	 * since): the identifier by default.
	 *
	 * @param string $label Label stored with the decision.
	 */
	protected function missing_label( string $label ): string {
		return $label;
	}

	/**
	 * More about the object under the status (escaped HTML, '' by default):
	 * the Users screen shows whether the account waits for approval.
	 *
	 * @param int $object_id Object identifier.
	 */
	protected function extra( int $object_id ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Default: nothing more.
		return '';
	}

	/**
	 * Prints the label and status filters (inside the list table form, so the
	 * core Filter button submits them).
	 */
	public function filters(): void {
		if ( ! $this->visible() ) {
			return;
		}
		$label  = self::requested( self::FILTER_LABEL );
		$status = self::requested( self::FILTER_STATUS );

		printf( '<label class="screen-reader-text" for="%1$s">%2$s</label><select name="%1$s" id="%1$s">', esc_attr( self::FILTER_LABEL ), esc_html__( 'Filter by SortCapy label', 'sortcapy' ) );
		printf( '<option value="">%s</option>', esc_html__( 'All SortCapy labels', 'sortcapy' ) );
		foreach ( $this->categories() as $id => $name ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $id ), selected( $label, $id, false ), esc_html( $name ) );
		}
		echo '</select>';

		printf( '<label class="screen-reader-text" for="%1$s">%2$s</label><select name="%1$s" id="%1$s">', esc_attr( self::FILTER_STATUS ), esc_html__( 'Filter by SortCapy status', 'sortcapy' ) );
		printf( '<option value="">%s</option>', esc_html__( 'All SortCapy statuses', 'sortcapy' ) );
		foreach ( self::statuses() as $id ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $id ), selected( $status, $id, false ), esc_html( self::status_label( $id ) ) );
		}
		echo '</select>';
	}

	/**
	 * Meta query clauses for the requested filters (empty when none).
	 *
	 * @return array<int, array{key: string, value: string}>
	 */
	public function meta_query(): array {
		if ( ! $this->visible() ) {
			return array();
		}
		$clauses = array();
		$label   = self::requested( self::FILTER_LABEL );
		if ( '' !== $label && isset( $this->categories()[ $label ] ) ) {
			$clauses[] = array(
				'key'   => MetaMirror::LABEL,
				'value' => $label,
			);
		}
		$status = self::requested( self::FILTER_STATUS );
		if ( in_array( $status, self::statuses(), true ) ) {
			$clauses[] = array(
				'key'   => MetaMirror::STATUS,
				'value' => $status,
			);
		}
		return $clauses;
	}

	/**
	 * Adds the SortCapy bulk actions.
	 *
	 * @param mixed $actions Actions (filter value).
	 * @return mixed
	 */
	public function bulk_actions( mixed $actions ): mixed {
		if ( ! is_array( $actions ) || ! $this->visible() ) {
			return $actions;
		}
		$actions[ self::BULK_CONFIRM ]    = __( 'Confirm SortCapy label', 'sortcapy' );
		$actions[ self::BULK_RECLASSIFY ] = __( 'Reclassify with SortCapy', 'sortcapy' );

		$labels = array();
		foreach ( $this->categories() as $id => $name ) {
			$labels[ self::BULK_LABEL . $id ] = $name;
		}
		$actions[ __( 'Change SortCapy label to', 'sortcapy' ) ] = $labels;
		return $actions;
	}

	/**
	 * Runs a SortCapy bulk action. Core has already checked the list table's
	 * nonce; it is checked again here, with review_sortcapy, because a
	 * nonce is never an authorisation.
	 *
	 * @param mixed $sendback Redirect URL.
	 * @param mixed $doaction Action.
	 * @param mixed $ids      Selected object identifiers.
	 * @return mixed
	 */
	public function handle_bulk_actions( mixed $sendback, mixed $doaction, mixed $ids ): mixed {
		if ( ! is_string( $sendback ) || ! is_string( $doaction ) || ! is_array( $ids ) ) {
			return $sendback;
		}

		$action = null;
		$label  = null;
		if ( self::BULK_CONFIRM === $doaction ) {
			$action = Reviewer::CONFIRM;
		} elseif ( self::BULK_RECLASSIFY === $doaction ) {
			$action = Reviewer::RECLASSIFY;
		} elseif ( str_starts_with( $doaction, self::BULK_LABEL ) ) {
			$action = Reviewer::CORRECT;
			$label  = substr( $doaction, strlen( self::BULK_LABEL ) );
		}
		if ( null === $action ) {
			return $sendback;
		}

		$nonce = isset( $_REQUEST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ) : '';
		if ( ! current_user_can( Capabilities::REVIEW ) || false === wp_verify_nonce( $nonce, $this->bulk_nonce_action() ) ) {
			return $this->links->result_url( $sendback, $action, 0, count( $ids ), 'sortcapy_review_forbidden' );
		}

		$done   = 0;
		$failed = 0;
		$error  = '';
		foreach ( $ids as $id ) {
			$decision_id = $this->meta->read( $this->object_type(), (int) $id )['decision_id'];
			if ( $decision_id <= 0 ) {
				++$failed;
				$error = 'sortcapy_not_classified';
				continue;
			}
			$outcome = $this->reviewer->review( $decision_id, $action, $label, get_current_user_id() );
			if ( is_wp_error( $outcome ) ) {
				++$failed;
				$error = (string) $outcome->get_error_code();
				continue;
			}
			++$done;
		}

		return $this->links->result_url( $sendback, $action, $done, $failed, $error );
	}

	/**
	 * Sources whose categories this list offers (null: every Source of the
	 * meta type). The forum screens list posts too, but only the Forums
	 * Source classifies them.
	 *
	 * @return list<string>|null
	 */
	protected function source_ids(): ?array {
		return null;
	}

	/**
	 * Categories of every available Source of this meta type (or of
	 * source_ids()): id => name. When two Sources share an identifier, the
	 * first name wins.
	 *
	 * @return array<string, string>
	 */
	public function categories(): array {
		$categories = array();
		$only       = $this->source_ids();
		foreach ( $this->registry->all() as $source ) {
			if ( $source->object_type() !== $this->object_type() || ! $this->registry->is_available( $source ) || ( null !== $only && ! in_array( $source->id(), $only, true ) ) ) {
				continue;
			}
			foreach ( $this->settings->get( $source )->categories as $category ) {
				$categories[ $category->id ] ??= $category->label;
			}
		}
		return $categories;
	}

	/**
	 * Statuses offered by the filter.
	 *
	 * @return list<string>
	 */
	public static function statuses(): array {
		return array( Decision::AUTO, Decision::SUGGESTED, Decision::PENDING_REVIEW, Decision::ERROR, Reviewer::STATUS_CONFIRMED, Reviewer::STATUS_CORRECTED );
	}

	/**
	 * Readable status.
	 *
	 * @param string $status Mirrored status.
	 */
	public static function status_label( string $status ): string {
		return match ( $status ) {
			Decision::AUTO               => __( 'Applied automatically', 'sortcapy' ),
			Decision::SUGGESTED          => __( 'Suggested', 'sortcapy' ),
			Decision::PENDING_REVIEW     => __( 'Needs review', 'sortcapy' ),
			Decision::ERROR              => __( 'Not classified (error)', 'sortcapy' ),
			Reviewer::STATUS_CONFIRMED   => __( 'Confirmed', 'sortcapy' ),
			Reviewer::STATUS_CORRECTED   => __( 'Corrected', 'sortcapy' ),
			default                      => $status,
		};
	}

	/**
	 * Confidence pill: high (≥ 85 %), medium (≥ 60 %) or low.
	 *
	 * @param float $confidence Confidence between 0 and 1.
	 */
	public static function pill( float $confidence ): string {
		$level = $confidence >= 0.85 ? 'high' : ( $confidence >= 0.6 ? 'medium' : 'low' );
		return sprintf(
			'<span class="sortcapy-pill sortcapy-pill--%1$s" title="%2$s">%3$s</span>',
			esc_attr( $level ),
			esc_attr__( 'Confidence', 'sortcapy' ),
			esc_html( number_format_i18n( $confidence * 100 ) . ' %' )
		);
	}

	/**
	 * A filter value from the request (read-only list filter, no nonce).
	 *
	 * @param string $name Parameter.
	 */
	protected static function requested( string $name ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list filter.
		return isset( $_GET[ $name ] ) ? sanitize_key( wp_unslash( $_GET[ $name ] ) ) : '';
	}
}
