<?php
/**
 * Comments Source.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\Comments;

use SortCapy\Pipeline\Decision;
use SortCapy\Sources\Applied;
use SortCapy\Sources\BulkSelection;
use SortCapy\Sources\Category;
use SortCapy\Sources\Field;
use SortCapy\Sources\Hook;
use SortCapy\Sources\Item;
use SortCapy\Sources\Preview;
use SortCapy\Sources\Source;
use SortCapy\Sources\SourceSettings;
use SortCapy\Sources\SourceSettingsStore;
use WP_Comment;
use WP_Error;

/**
 * Sorts comments as they are posted, from the site's form and from the REST
 * API (block editor, mobile apps).
 *
 * - pre:  `pre_comment_approved`, applied by wp_check_comment_data() for both
 *         paths (wp_new_comment() and WP_REST_Comments_Controller::create_item()
 *         through wp_allow_comment()). Priority 20, so that a 'spam' set by
 *         another filter (Akismet uses 10) is seen and left alone.
 * - post: `wp_insert_comment`, which fires on both paths (comment_post does
 *         not fire for REST comments).
 *
 * Rules:
 * - Moderators and the post's author are never classified, as core already
 *   approves them before the filter.
 * - A comment WordPress already marked spam or trash, or rejected, is left
 *   alone. Notes (block editor), pingbacks, trackbacks, reviews and order
 *   notes are not comments for this Source.
 * - A legitimate comment at or above auto_threshold is approved when
 *   WordPress' own checks pass, except "the author must have a previously
 *   approved comment": judging a first-time commenter is SortCapy's job.
 *   "Comment must be manually approved", moderation keywords and the link
 *   limit still hold it.
 * - In the suggested band, spam and trash become "hold", and a legitimate
 *   comment keeps WordPress' verdict. Below review_floor, or when Jev could
 *   not be reached, the comment is held: never approved.
 */
class CommentsSource extends Source {

	/**
	 * Default length of the text sent, in characters (about 1,000 tokens).
	 */
	public const TEXT_MAX = 4000;

	/**
	 * Builds the Source.
	 *
	 * @param SourceSettingsStore|null $settings Source settings, for the text length (the default length without them).
	 */
	public function __construct( private ?SourceSettingsStore $settings = null ) {
	}

	/**
	 * "Maximum text length".
	 *
	 * @return list<Field>
	 */
	public function settings_fields(): array {
		return array( Field::text_length( self::TEXT_MAX ) );
	}

	/**
	 * Characters of the comment sent to Jev.
	 */
	protected function text_length(): int {
		return null === $this->settings ? self::TEXT_MAX : $this->settings->get( $this )->text_length( self::TEXT_MAX );
	}

	/**
	 * Identifier.
	 */
	public function id(): string {
		return 'comments';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return __( 'Comments', 'sortcapy' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Sorts comments on posts and pages as they are posted: legitimate comments are approved, spam goes to the spam folder, aggressive comments wait for moderation.', 'sortcapy' );
	}

	/**
	 * Hooks.
	 *
	 * @return list<Hook>
	 */
	public function hooks(): array {
		return array(
			new Hook( 'pre_comment_approved', Hook::PRE, 20, 2 ),
			new Hook( 'wp_insert_comment', Hook::POST, 10, 2 ),
		);
	}

	/**
	 * Actions.
	 *
	 * @return array<string, string>
	 */
	public function outcomes(): array {
		return array(
			'approve' => __( 'Approve', 'sortcapy' ),
			'hold'    => __( 'Hold for moderation', 'sortcapy' ),
			'spam'    => __( 'Mark as spam', 'sortcapy' ),
			'trash'   => __( 'Move to trash', 'sortcapy' ),
		);
	}

	/**
	 * Defaults: disabled until the site owner turns the Source on.
	 */
	public function default_settings(): SourceSettings {
		return new SourceSettings(
			false,
			SourceSettings::DEFAULT_AUTO_THRESHOLD,
			SourceSettings::DEFAULT_REVIEW_FLOOR,
			$this->default_categories()
		);
	}

	/**
	 * Instructions of the Choice question.
	 */
	public function instructions(): string {
		return 'Classify this comment posted on a website.';
	}

	/**
	 * Default categories. Identifiers match the labels of the demo content
	 * (tools/seed.php), so that results can be measured against it.
	 *
	 * @return list<Category>
	 */
	protected function default_categories(): array {
		return array(
			new Category( 'ham', __( 'Legitimate', 'sortcapy' ), 'A genuine comment from a reader: a question, an opinion, praise or criticism, even if negative, short or off topic.', 'approve' ),
			new Category( 'spam', __( 'Spam', 'sortcapy' ), 'Unsolicited advertising, links to unrelated sites, scams, SEO or crypto offers, gibberish or automatically generated text.', 'spam' ),
			new Category( 'toxic', __( 'Aggressive', 'sortcapy' ), 'Insults, harassment, hate speech or threats aimed at a person or a group.', 'hold' ),
		);
	}

	/**
	 * Comment types this Source classifies.
	 *
	 * @param string $type Comment type ('' is a comment).
	 */
	protected function handles_type( string $type ): bool {
		return in_array( $type, $this->comment_types(), true );
	}

	/**
	 * The comment types handles_type() accepts, for bulk queries.
	 *
	 * @return list<string>
	 */
	protected function comment_types(): array {
		return array( 'comment', '' );
	}

	/**
	 * Bulk: comments waiting for moderation (the only ones a job changes),
	 * approved ones (their label is recorded), or both. Spam and trash are
	 * never selected.
	 *
	 * @return array<string, string>
	 */
	public function bulk_statuses(): array {
		return array(
			'pending'  => __( 'Waiting for moderation', 'sortcapy' ),
			'approved' => __( 'Approved (label only)', 'sortcapy' ),
			'all'      => __( 'Waiting and approved', 'sortcapy' ),
		);
	}

	/**
	 * Bulk: selected comment identifiers after $after_id.
	 *
	 * @param BulkSelection $selection Selection.
	 * @param int           $after_id  Last identifier handled.
	 * @param int           $limit     Most identifiers returned.
	 * @return list<int>
	 */
	public function bulk_ids( BulkSelection $selection, int $after_id, int $limit ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Keyset pagination; bulk_where() is built with prepare().
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT c.comment_ID FROM {$wpdb->comments} c WHERE c.comment_ID > %d", $after_id ) . $this->bulk_where( $selection ) . $wpdb->prepare( ' ORDER BY c.comment_ID ASC LIMIT %d', max( 1, $limit ) ) );
		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Bulk: number of selected comments.
	 *
	 * @param BulkSelection $selection Selection.
	 */
	public function bulk_count( BulkSelection $selection ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- bulk_where() is built with prepare().
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->comments} c WHERE 1 = 1" . $this->bulk_where( $selection ) );
	}

	/**
	 * Bulk: a comment still waiting for moderation gets the same treatment
	 * as an asynchronous decision; any other comment keeps its status and
	 * only its label is recorded.
	 *
	 * @param Decision $decision Decision.
	 * @param Item     $item     Item from load().
	 */
	public function apply_bulk( Decision $decision, Item $item ): ?string {
		return $this->apply_later( $decision, $item );
	}

	/**
	 * Privacy: the comments written with this e-mail address, whatever their
	 * status.
	 *
	 * @param string $email    E-mail address.
	 * @param int    $page     Page, from 1.
	 * @param int    $per_page Most identifiers returned.
	 * @return list<int>
	 */
	public function personal_objects( string $email, int $page, int $per_page ): array {
		global $wpdb;
		$types        = $this->comment_types();
		$placeholders = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One placeholder per comment type, values passed as an array.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_author_email = %s AND comment_type IN ( {$placeholders} ) ORDER BY comment_ID ASC LIMIT %d OFFSET %d", array_merge( array( $email ), $types, array( max( 1, $per_page ), max( 0, $page - 1 ) * max( 1, $per_page ) ) ) ) );
		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Conditions shared by bulk_ids() and bulk_count().
	 *
	 * @param BulkSelection $selection Selection.
	 */
	private function bulk_where( BulkSelection $selection ): string {
		global $wpdb;
		$types    = $this->comment_types();
		$statuses = match ( $selection->status ) {
			'approved' => array( '1' ),
			'all'      => array( '0', '1' ),
			default    => array( '0' ),
		};
		$sql  = $wpdb->prepare( ' AND c.comment_type IN ( ' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ' )', ...$types );
		$sql .= $wpdb->prepare( ' AND c.comment_approved IN ( ' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ' )', ...$statuses );
		return $sql . $selection->date_sql( 'c.comment_date' ) . $selection->unclassified_sql( $this->id(), 'comment', 'c.comment_ID' );
	}

	/**
	 * What the state calls the item.
	 */
	protected function content_type(): string {
		return 'comment';
	}

	/**
	 * Taxonomy whose terms describe the post.
	 */
	protected function taxonomy(): string {
		return 'category';
	}

	/**
	 * Extra state fields (reviews add the rating).
	 *
	 * @param string          $stage   Hook::PRE or 'load'.
	 * @param WP_Comment|null $comment Stored comment ('load' only).
	 * @return array<string, mixed>
	 */
	protected function extra_state( string $stage, ?WP_Comment $comment ): array {
		return array();
	}

	/**
	 * Builds the item.
	 *
	 * @param string       $stage Stage.
	 * @param array<mixed> $args  Hook arguments.
	 */
	public function extract( string $stage, array $args ): ?Item {
		if ( Hook::POST === $stage ) {
			$comment = $args[1] ?? null;
			if ( ! $comment instanceof WP_Comment || ! $this->handles_type( $comment->comment_type ) ) {
				return null;
			}
			return new Item( array(), self::correlation( (int) $comment->comment_post_ID, (int) $comment->comment_parent, $comment->comment_type ), (int) $comment->comment_ID );
		}

		$approved = $args[0] ?? null;
		$data     = $args[1] ?? null;
		if ( ! is_array( $data ) || $approved instanceof WP_Error || 'spam' === $approved || 'trash' === $approved ) {
			return null;
		}

		$type = isset( $data['comment_type'] ) && is_string( $data['comment_type'] ) ? $data['comment_type'] : 'comment';
		if ( ! $this->handles_type( $type ) ) {
			return null;
		}

		$post_id = (int) ( $data['comment_post_ID'] ?? 0 );
		$parent  = (int) ( $data['comment_parent'] ?? 0 );
		$user_id = (int) ( $data['user_id'] ?? 0 );
		$field   = static fn ( string $key ): string => isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) ? (string) $data[ $key ] : '';

		$content = $field( 'comment_content' );
		if ( ! self::is_rest_path() ) {
			$content = wp_unslash( $content );
		}

		return new Item(
			$this->state( $content, $post_id, $parent, $this->extra_state( Hook::PRE, null ) ),
			self::correlation( $post_id, $parent, $type ),
			0,
			self::is_trusted( $user_id, $post_id ),
			array(
				'wp_verdict' => 1 === (int) $approved ? 1 : 0,
				'wp_allows'  => self::wp_allows( $field( 'comment_author' ), $field( 'comment_author_email' ), $field( 'comment_author_url' ), $content, $field( 'comment_author_IP' ), $field( 'comment_agent' ), $type ),
			)
		);
	}

	/**
	 * Rebuilds the item of a stored comment.
	 *
	 * @param int $object_id Comment identifier.
	 */
	public function load( int $object_id ): ?Item {
		$comment = get_comment( $object_id );
		if ( ! $comment instanceof WP_Comment || ! $this->handles_type( $comment->comment_type ) ) {
			return null;
		}

		$post_id = (int) $comment->comment_post_ID;
		$parent  = (int) $comment->comment_parent;
		$args    = array( $comment->comment_author, $comment->comment_author_email, $comment->comment_author_url, $comment->comment_content, $comment->comment_author_IP, $comment->comment_agent, $comment->comment_type );

		return new Item(
			$this->state( $comment->comment_content, $post_id, $parent, $this->extra_state( 'load', $comment ) ),
			self::correlation( $post_id, $parent, $comment->comment_type ),
			(int) $comment->comment_ID,
			false,
			array(
				'wp_verdict' => check_comment( ...$args ) ? 1 : 0,
				'wp_allows'  => self::wp_allows( ...$args ),
			)
		);
	}

	/**
	 * Pre stage: the comment_approved value.
	 *
	 * @param Decision     $decision Decision.
	 * @param Item         $item     Item.
	 * @param array<mixed> $args     Hook arguments.
	 */
	public function apply( Decision $decision, Item $item, array $args ): Applied {
		$target = $this->target( $decision, $item );
		$value  = match ( $target ) {
			'approve' => 1,
			'spam'    => 'spam',
			'trash'   => 'trash',
			default   => 0,
		};
		return new Applied( $value, $target );
	}

	/**
	 * Applies an asynchronous decision, only if the comment is still waiting
	 * for moderation (a moderator may have handled it meanwhile).
	 *
	 * @param Decision $decision Decision.
	 * @param Item     $item     Item from load().
	 */
	public function apply_later( Decision $decision, Item $item ): ?string {
		if ( 'unapproved' !== wp_get_comment_status( $item->object_id ) ) {
			return null;
		}

		$target = $this->target( $decision, $item );
		match ( $target ) {
			'approve' => wp_set_comment_status( $item->object_id, 'approve' ),
			'spam'    => wp_spam_comment( $item->object_id ),
			'trash'   => wp_trash_comment( $item->object_id ),
			default   => null,
		};
		return $target;
	}

	/**
	 * Review: applies the action of the category a moderator chose. The
	 * comment's status changes only if it differs, so confirming an approved
	 * comment does nothing.
	 *
	 * @param string $action    approve, hold, spam or trash.
	 * @param int    $object_id Comment identifier.
	 */
	public function apply_review( string $action, int $object_id ): ?string {
		$current = wp_get_comment_status( $object_id );
		$target  = match ( $action ) {
			'approve' => 'approved',
			'hold'    => 'unapproved',
			'spam'    => 'spam',
			'trash'   => 'trash',
			default   => null,
		};
		if ( false === $current || null === $target ) {
			return null;
		}
		if ( $current !== $target ) {
			match ( $action ) {
				'spam'  => wp_spam_comment( $object_id ),
				'trash' => wp_trash_comment( $object_id ),
				default => wp_set_comment_status( $object_id, $action ),
			};
		}
		return $action;
	}

	/**
	 * Review: the moderator must be allowed to edit this comment, as on the
	 * Comments screen.
	 *
	 * @param int $object_id Comment identifier.
	 */
	public function can_review( int $object_id ): bool {
		return parent::can_review( $object_id ) && current_user_can( 'edit_comment', $object_id );
	}

	/**
	 * Review: the post, the start of the text, the author and the status.
	 *
	 * @param int $object_id Comment identifier.
	 */
	public function preview( int $object_id ): ?Preview {
		$comment = get_comment( $object_id );
		if ( ! $comment instanceof WP_Comment ) {
			return null;
		}
		$post   = get_post( (int) $comment->comment_post_ID );
		$states = array(
			'approved'   => __( 'Approved', 'sortcapy' ),
			'unapproved' => __( 'Pending', 'sortcapy' ),
			'spam'       => __( 'Spam', 'sortcapy' ),
			'trash'      => __( 'Trash', 'sortcapy' ),
		);
		$status = wp_get_comment_status( $comment );

		return new Preview(
			null === $post ? '' : self::normalize( $post->post_title ),
			Preview::excerpt( self::normalize( $comment->comment_content ) ),
			self::normalize( $comment->comment_author ),
			(string) get_edit_comment_link( $comment ),
			false === $status ? '' : ( $states[ $status ] ?? $status )
		);
	}

	/**
	 * What to do with the comment: approve, hold, spam or trash.
	 *
	 * @param Decision $decision Decision.
	 * @param Item     $item     Item, with wp_verdict and wp_allows in its context.
	 */
	public function target( Decision $decision, Item $item ): string {
		$auto      = Decision::AUTO === $decision->status;
		$suggested = Decision::SUGGESTED === $decision->status;
		if ( ! $auto && ! $suggested ) {
			return 'hold';
		}

		$wp_approves = 1 === ( $item->context['wp_verdict'] ?? 0 );
		$wp_allows   = true === ( $item->context['wp_allows'] ?? false );

		return match ( $decision->action ) {
			'approve'       => $wp_approves || ( $auto && $wp_allows ) ? 'approve' : 'hold',
			'spam', 'trash' => $auto ? (string) $decision->action : 'hold',
			default         => 'hold',
		};
	}

	/**
	 * The state sent to Jev: the text and its context, nothing about the
	 * author (no name, e-mail, URL, IP address or user agent).
	 *
	 * @param string               $content  Comment text.
	 * @param int                  $post_id  Post identifier.
	 * @param int                  $reply_to Parent comment identifier.
	 * @param array<string, mixed> $extra    Source-specific fields.
	 * @return array<string, mixed>
	 */
	protected function state( string $content, int $post_id, int $reply_to, array $extra ): array {
		$post  = get_post( $post_id );
		$terms = array();
		if ( null !== $post && taxonomy_exists( $this->taxonomy() ) ) {
			$names = wp_get_post_terms( $post->ID, $this->taxonomy(), array( 'fields' => 'names' ) );
			if ( is_array( $names ) ) {
				$terms = array_slice( array_map( static fn ( $name ): string => self::normalize( (string) $name ), $names ), 0, 5 );
			}
		}

		$state = array(
			'type'          => $this->content_type(),
			'is_reply'      => $reply_to > 0,
			'site_language' => str_replace( '_', '-', get_locale() ),
			'post_type'     => null === $post ? null : $post->post_type,
			'post_title'    => null === $post ? null : self::normalize( $post->post_title ),
			'categories'    => array() === $terms ? null : $terms,
			'link_count'    => (int) preg_match_all( '#https?://|www\.#i', $content ),
		) + $extra + array(
			'text' => mb_substr( self::normalize( $content ), 0, $this->text_length() ),
		);

		return array_filter( $state, static fn ( $value ): bool => null !== $value && '' !== $value );
	}

	/**
	 * Plain text: no markup, no entities, single spaces.
	 *
	 * @param string $text Text.
	 */
	public static function normalize( string $text ): string {
		$text = wp_strip_all_tags( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	/**
	 * Whether the comment comes from a REST controller, which passes unslashed
	 * data to wp_allow_comment() (wp_new_comment() passes slashed data). The
	 * core controller applies rest_preprocess_comment first.
	 */
	protected static function is_rest_path(): bool {
		return wp_is_serving_rest_request() || did_filter( 'rest_preprocess_comment' ) > 0;
	}

	/**
	 * Matching key between the pre and post stages.
	 *
	 * @param int    $post_id  Post identifier.
	 * @param int    $reply_to Parent comment.
	 * @param string $type     Comment type.
	 */
	public static function correlation( int $post_id, int $reply_to, string $type ): string {
		return $post_id . ':' . $reply_to . ':' . ( '' === $type ? 'comment' : $type );
	}

	/**
	 * The same rule as core (wp_check_comment_data()): the post's author and
	 * users who can moderate comments are always approved.
	 *
	 * @param int $user_id User identifier.
	 * @param int $post_id Post identifier.
	 */
	public static function is_trusted( int $user_id, int $post_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		$post = get_post( $post_id );
		return ( null !== $post && (int) $post->post_author === $user_id ) || user_can( $user_id, 'moderate_comments' );
	}

	/**
	 * WordPress' own checks (check_comment(): manual approval, moderation
	 * keywords, link limit), without "the author must have a previously
	 * approved comment".
	 *
	 * @param string $author     Author name.
	 * @param string $email      Author e-mail.
	 * @param string $url        Author URL.
	 * @param string $content    Text.
	 * @param string $ip         Author IP address.
	 * @param string $user_agent User agent.
	 * @param string $type       Comment type.
	 */
	public static function wp_allows( string $author, string $email, string $url, string $content, string $ip, string $user_agent, string $type ): bool {
		$no_history = static fn (): string => '0';
		add_filter( 'pre_option_comment_previously_approved', $no_history );
		try {
			return check_comment( $author, $email, $url, $content, $ip, $user_agent, $type );
		} finally {
			remove_filter( 'pre_option_comment_previously_approved', $no_history );
		}
	}
}
