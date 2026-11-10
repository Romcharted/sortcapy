<?php
/**
 * Forums Source (bbPress).
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\Community;

use SortCapy\Pipeline\Decision;
use SortCapy\Sources\Applied;
use SortCapy\Sources\BulkSelection;
use SortCapy\Sources\Category;
use SortCapy\Sources\Comments\CommentsSource;
use SortCapy\Sources\Field;
use SortCapy\Sources\Hook;
use SortCapy\Sources\Item;
use SortCapy\Sources\Preview;
use SortCapy\Sources\Requirement;
use SortCapy\Sources\Source;
use SortCapy\Sources\SourceSettings;
use SortCapy\Sources\SourceSettingsStore;
use WP_Post;

/**
 * Sorts new forum topics and replies posted with bbPress' forms (the forums
 * of BuddyPress groups use them too). Checked in bbPress 2.6.21.
 *
 * - pre:  `bbp_new_topic_pre_insert` (includes/topics/functions.php l. 353)
 *         and `bbp_new_reply_pre_insert` (includes/replies/functions.php
 *         l. 411), priority 20: after bbPress' Akismet extension (priority 1)
 *         and its own moderation (`bbp_check_for_moderation()`, which sets
 *         `pending`). The Source sets `post_status` as that extension does:
 *         bbPress' handler then spams or trashes the new message itself.
 * - post: `bbp_new_topic` (l. 408) and `bbp_new_reply` (l. 503), before
 *         bbPress notifies the subscribers (priority 11), which it does only
 *         for a public message; it defers the e-mail of a pending or spam one
 *         to its first publication (bbPress 2.6.20).
 * - later, review and bulk: bbPress' own functions (`bbp_spam_topic()`,
 *   `bbp_approve_topic()`… and their `_reply` twins).
 *
 * The rules are the Comments Source's: a legitimate message keeps the status
 * bbPress gave it (published, or pending when its moderation asked for it),
 * spam and trash need the automatic threshold, everything else is held as
 * pending and an outage holds too. Messages edited later, or created in
 * wp-admin, are not classified; forum moderators and keymasters are trusted.
 */
class ForumsSource extends Source {

	/**
	 * Default length of the text sent, in characters.
	 */
	public const TEXT_MAX = 4000;

	/**
	 * Setting: what to classify (topics, replies).
	 */
	public const KINDS = 'kinds';

	public const KIND_TOPIC = 'topic';
	public const KIND_REPLY = 'reply';

	/**
	 * Builds the Source.
	 *
	 * @param SourceSettingsStore|null $settings Source settings (topics and replies, text length).
	 */
	public function __construct( private ?SourceSettingsStore $settings = null ) {
	}

	/**
	 * Identifier.
	 */
	public function id(): string {
		return 'forums';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return __( 'Forums (bbPress)', 'sortcapy' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Sorts new bbPress topics and replies as they are posted: legitimate messages are published, spam goes to the spam folder, aggressive messages wait for moderation. When the model cannot be reached, the message waits for moderation and is classified again in the background.', 'sortcapy' );
	}

	/**
	 * Source API 1.5: settings, bulk and personal data.
	 */
	public function min_core_version(): string {
		return '1.5';
	}

	/**
	 * Topics and replies are posts.
	 */
	public function object_type(): string {
		return 'post';
	}

	/**
	 * The bbPress plugin.
	 *
	 * @return list<Requirement>
	 */
	public function requires(): array {
		return array( new Requirement( 'function', 'bbp_get_topic_post_type', 'bbPress' ) );
	}

	/**
	 * Hooks.
	 *
	 * @return list<Hook>
	 */
	public function hooks(): array {
		return array(
			new Hook( 'bbp_new_topic_pre_insert', Hook::PRE, 20, 1 ),
			new Hook( 'bbp_new_reply_pre_insert', Hook::PRE, 20, 1 ),
			new Hook( 'bbp_new_topic', Hook::POST, 10, 1 ),
			new Hook( 'bbp_new_reply', Hook::POST, 10, 1 ),
		);
	}

	/**
	 * Actions.
	 *
	 * @return array<string, string>
	 */
	public function outcomes(): array {
		return array(
			'approve' => __( 'Publish', 'sortcapy' ),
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
			array(
				new Category( 'ham', __( 'Legitimate', 'sortcapy' ), 'A genuine forum message from a member: a question, an answer, an opinion, a thank you, even if short, negative or off topic.', 'approve' ),
				new Category( 'spam', __( 'Spam', 'sortcapy' ), 'Unsolicited advertising, links to unrelated sites, scams, SEO or crypto offers, gibberish or automatically generated text.', 'spam' ),
				new Category( 'toxic', __( 'Aggressive', 'sortcapy' ), 'Insults, harassment, hate speech or threats aimed at a person or a group.', 'hold' ),
			)
		);
	}

	/**
	 * "What to classify" and "Maximum text length".
	 *
	 * @return list<Field>
	 */
	public function settings_fields(): array {
		return array(
			new Field(
				self::KINDS,
				Field::MULTISELECT,
				__( 'What to check', 'sortcapy' ),
				__( 'New topics, new replies, or both.', 'sortcapy' ),
				array( self::KIND_TOPIC, self::KIND_REPLY ),
				array(
					array(
						'value' => self::KIND_TOPIC,
						'label' => __( 'Topics', 'sortcapy' ),
					),
					array(
						'value' => self::KIND_REPLY,
						'label' => __( 'Replies', 'sortcapy' ),
					),
				)
			),
			Field::text_length( self::TEXT_MAX ),
		);
	}

	/**
	 * Instructions of the Choice question.
	 */
	public function instructions(): string {
		return 'Classify this message posted in a discussion forum.';
	}

	/**
	 * Post types classified now: topic, reply or both.
	 *
	 * @return list<string>
	 */
	public function post_types(): array {
		$kinds = null === $this->settings ? array( self::KIND_TOPIC, self::KIND_REPLY ) : $this->settings->get( $this )->option_list( self::KINDS );
		$types = array();
		if ( in_array( self::KIND_TOPIC, $kinds, true ) ) {
			$types[] = self::topic_type();
		}
		if ( in_array( self::KIND_REPLY, $kinds, true ) ) {
			$types[] = self::reply_type();
		}
		return $types;
	}

	/**
	 * The topic post type of bbPress.
	 */
	public static function topic_type(): string {
		return function_exists( 'bbp_get_topic_post_type' ) ? (string) bbp_get_topic_post_type() : 'topic';
	}

	/**
	 * The reply post type of bbPress.
	 */
	public static function reply_type(): string {
		return function_exists( 'bbp_get_reply_post_type' ) ? (string) bbp_get_reply_post_type() : 'reply';
	}

	/**
	 * Characters of the message sent to the model.
	 */
	protected function text_length(): int {
		return null === $this->settings ? self::TEXT_MAX : $this->settings->get( $this )->text_length( self::TEXT_MAX );
	}

	/**
	 * Builds the item.
	 *
	 * @param string       $stage Stage.
	 * @param array<mixed> $args  Hook arguments.
	 */
	public function extract( string $stage, array $args ): ?Item {
		if ( Hook::POST === $stage ) {
			$post = get_post( (int) ( $args[0] ?? 0 ) );
			if ( ! $post instanceof WP_Post || ! in_array( $post->post_type, $this->post_types(), true ) ) {
				return null;
			}
			return new Item( array(), self::correlation( $post->post_type, (int) $post->post_parent, (int) $post->post_author ), (int) $post->ID );
		}

		$data = $args[0] ?? null;
		if ( ! is_array( $data ) ) {
			return null;
		}
		$type   = is_string( $data['post_type'] ?? null ) ? $data['post_type'] : '';
		$status = is_string( $data['post_status'] ?? null ) ? $data['post_status'] : '';
		if ( ! in_array( $type, $this->post_types(), true ) || ! in_array( $status, array( 'publish', 'pending' ), true ) ) {
			// Spam (Akismet), trash, or a status a moderator chose: left alone.
			return null;
		}

		$parent_id = (int) ( $data['post_parent'] ?? 0 );
		$author    = (int) ( $data['post_author'] ?? 0 );
		$title     = is_scalar( $data['post_title'] ?? null ) ? wp_unslash( (string) $data['post_title'] ) : '';
		$content   = is_scalar( $data['post_content'] ?? null ) ? wp_unslash( (string) $data['post_content'] ) : '';
		$tags      = self::tags_from_input( $data['tax_input'] ?? null );

		return new Item(
			$this->state( $type, $parent_id, $title, $content, $tags ),
			self::correlation( $type, $parent_id, $author ),
			0,
			self::is_trusted( $author, $type, $parent_id ),
			array( 'wp_verdict' => 'publish' === $status ? 1 : 0 )
		);
	}

	/**
	 * Rebuilds the item of a stored topic or reply.
	 *
	 * @param int $object_id Post identifier.
	 */
	public function load( int $object_id ): ?Item {
		$post = get_post( $object_id );
		if ( ! $post instanceof WP_Post || ! in_array( $post->post_type, array( self::topic_type(), self::reply_type() ), true ) ) {
			return null;
		}
		$tags = array();
		if ( self::topic_type() === $post->post_type && function_exists( 'bbp_get_topic_tag_tax_id' ) ) {
			$names = wp_get_post_terms( $post->ID, (string) bbp_get_topic_tag_tax_id(), array( 'fields' => 'names' ) );
			$tags  = is_array( $names ) ? array_map( 'strval', $names ) : array();
		}

		return new Item(
			$this->state( $post->post_type, (int) $post->post_parent, $post->post_title, $post->post_content, $tags ),
			self::correlation( $post->post_type, (int) $post->post_parent, (int) $post->post_author ),
			$object_id,
			false,
			array( 'wp_verdict' => self::bbpress_allows( $post ) ? 1 : 0 )
		);
	}

	/**
	 * Pre stage: the data to insert, with the status SortCapy chose.
	 *
	 * @param Decision     $decision Decision.
	 * @param Item         $item     Item.
	 * @param array<mixed> $args     Hook arguments.
	 */
	public function apply( Decision $decision, Item $item, array $args ): Applied {
		$data   = $args[0] ?? array();
		$target = $this->target( $decision, $item );
		if ( is_array( $data ) ) {
			$data['post_status'] = match ( $target ) {
				'approve' => 'publish',
				'spam'    => self::spam_status(),
				'trash'   => 'trash',
				default   => self::pending_status(),
			};
		}
		return new Applied( $data, $target );
	}

	/**
	 * Applies an asynchronous decision, only to a message still pending (a
	 * moderator may have handled it meanwhile).
	 *
	 * @param Decision $decision Decision.
	 * @param Item     $item     Item from load().
	 */
	public function apply_later( Decision $decision, Item $item ): ?string {
		if ( self::pending_status() !== get_post_status( $item->object_id ) ) {
			return null;
		}
		$target = $this->target( $decision, $item );
		$this->move( $item->object_id, $target );
		return $target;
	}

	/**
	 * Bulk: a pending message gets the same treatment as an asynchronous
	 * decision; a published one keeps its status and only its label is
	 * recorded.
	 *
	 * @param Decision $decision Decision.
	 * @param Item     $item     Item from load().
	 */
	public function apply_bulk( Decision $decision, Item $item ): ?string {
		return $this->apply_later( $decision, $item );
	}

	/**
	 * Review: applies the action of the category a moderator chose, with
	 * bbPress' functions. Nothing changes when the status already matches.
	 *
	 * @param string $action    approve, hold, spam or trash.
	 * @param int    $object_id Post identifier.
	 */
	public function apply_review( string $action, int $object_id ): ?string {
		$post = get_post( $object_id );
		if ( ! $post instanceof WP_Post || ! isset( $this->outcomes()[ $action ] ) ) {
			return null;
		}
		$is_topic = self::topic_type() === $post->post_type;

		// Out of the spam folder or the trash first, for approve and hold.
		if ( in_array( $action, array( 'approve', 'hold' ), true ) ) {
			if ( self::spam_status() === $post->post_status ) {
				$is_topic ? bbp_unspam_topic( $object_id ) : bbp_unspam_reply( $object_id );
			} elseif ( 'trash' === $post->post_status ) {
				wp_untrash_post( $object_id );
			}
		}

		$status = (string) get_post_status( $object_id );
		match ( $action ) {
			'approve' => self::pending_status() === $status || 'draft' === $status ? ( $is_topic ? bbp_approve_topic( $object_id ) : bbp_approve_reply( $object_id ) ) : null,
			'hold'    => 'publish' === $status ? ( $is_topic ? bbp_unapprove_topic( $object_id ) : bbp_unapprove_reply( $object_id ) ) : null,
			default   => $this->move( $object_id, $action ),
		};
		return $action;
	}

	/**
	 * Moves a message to spam, trash or publishes it, with bbPress' functions.
	 *
	 * @param int    $object_id Post identifier.
	 * @param string $target    approve, hold, spam or trash.
	 */
	private function move( int $object_id, string $target ): void {
		$post = get_post( $object_id );
		if ( ! $post instanceof WP_Post ) {
			return;
		}
		$is_topic = self::topic_type() === $post->post_type;
		match ( $target ) {
			'approve' => $is_topic ? bbp_approve_topic( $object_id ) : bbp_approve_reply( $object_id ),
			'spam'    => $is_topic ? bbp_spam_topic( $object_id ) : bbp_spam_reply( $object_id ),
			'trash'   => 'trash' === $post->post_status ? null : wp_trash_post( $object_id ),
			default   => null,
		};
	}

	/**
	 * Review: the moderator must be allowed to edit this message.
	 *
	 * @param int $object_id Post identifier.
	 */
	public function can_review( int $object_id ): bool {
		return parent::can_review( $object_id ) && current_user_can( 'edit_post', $object_id );
	}

	/**
	 * Review: forum and topic, the start of the text, the author and the
	 * status.
	 *
	 * @param int $object_id Post identifier.
	 */
	public function preview( int $object_id ): ?Preview {
		$post = get_post( $object_id );
		if ( ! $post instanceof WP_Post ) {
			return null;
		}
		$topic_id = self::topic_type() === $post->post_type ? $post->ID : (int) $post->post_parent;
		$forum    = get_post( self::forum_of( $post->post_type, (int) $post->post_parent ) );
		$title    = (string) get_the_title( $topic_id );
		$author   = (int) $post->post_author > 0
			? (string) get_the_author_meta( 'display_name', (int) $post->post_author )
			: (string) get_post_meta( $post->ID, '_bbp_anonymous_name', true );
		$states   = array(
			'publish'              => _x( 'Published', 'state of one message', 'sortcapy' ),
			self::pending_status() => __( 'Pending', 'sortcapy' ),
			self::spam_status()    => __( 'Spam', 'sortcapy' ),
			'trash'                => __( 'Trash', 'sortcapy' ),
			'closed'               => __( 'Closed', 'sortcapy' ),
		);

		return new Preview(
			CommentsSource::normalize( ( $forum instanceof WP_Post ? $forum->post_title . ' › ' : '' ) . $title ),
			Preview::excerpt( CommentsSource::normalize( $post->post_content ) ),
			CommentsSource::normalize( $author ),
			(string) get_edit_post_link( $post, 'raw' ),
			$states[ $post->post_status ] ?? $post->post_status
		);
	}

	/**
	 * What to do with the message: approve, hold, spam or trash. bbPress'
	 * verdict (published, or pending when its moderation keys or link limit
	 * asked for it) is never overridden by an approval.
	 *
	 * @param Decision $decision Decision.
	 * @param Item     $item     Item, with wp_verdict in its context.
	 */
	public function target( Decision $decision, Item $item ): string {
		$auto      = Decision::AUTO === $decision->status;
		$suggested = Decision::SUGGESTED === $decision->status;
		if ( ! $auto && ! $suggested ) {
			return 'hold';
		}
		$bbpress_publishes = 1 === ( $item->context['wp_verdict'] ?? 0 );
		return match ( $decision->action ) {
			'approve'       => $bbpress_publishes ? 'approve' : 'hold',
			'spam', 'trash' => $auto ? (string) $decision->action : 'hold',
			default         => 'hold',
		};
	}

	/**
	 * Bulk: pending messages (the only ones a job changes), published ones
	 * (label only), or both. Spam and trash are never selected.
	 *
	 * @return array<string, string>
	 */
	public function bulk_statuses(): array {
		return array(
			'pending'   => __( 'Waiting for moderation', 'sortcapy' ),
			'published' => __( 'Published (label only)', 'sortcapy' ),
			'all'       => __( 'Waiting and published', 'sortcapy' ),
		);
	}

	/**
	 * Bulk: selected identifiers after $after_id.
	 *
	 * @param BulkSelection $selection Selection.
	 * @param int           $after_id  Last identifier handled.
	 * @param int           $limit     Most identifiers returned.
	 * @return list<int>
	 */
	public function bulk_ids( BulkSelection $selection, int $after_id, int $limit ): array {
		global $wpdb;
		$where = $this->bulk_where( $selection );
		if ( null === $where ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Keyset pagination; bulk_where() is built with prepare().
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p WHERE p.ID > %d", $after_id ) . $where . $wpdb->prepare( ' ORDER BY p.ID ASC LIMIT %d', max( 1, $limit ) ) );
		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Bulk: number of selected messages.
	 *
	 * @param BulkSelection $selection Selection.
	 */
	public function bulk_count( BulkSelection $selection ): int {
		global $wpdb;
		$where = $this->bulk_where( $selection );
		if ( null === $where ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- bulk_where() is built with prepare().
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} p WHERE 1 = 1" . $where );
	}

	/**
	 * Conditions shared by bulk_ids() and bulk_count(); null when neither
	 * topics nor replies are classified.
	 *
	 * @param BulkSelection $selection Selection.
	 */
	private function bulk_where( BulkSelection $selection ): ?string {
		global $wpdb;
		$types = $this->post_types();
		if ( array() === $types ) {
			return null;
		}
		$statuses = match ( $selection->status ) {
			'published' => array( 'publish', 'closed' ),
			'all'       => array( self::pending_status(), 'publish', 'closed' ),
			default     => array( self::pending_status() ),
		};
		$sql  = $wpdb->prepare( ' AND p.post_type IN ( ' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ' )', ...$types );
		$sql .= $wpdb->prepare( ' AND p.post_status IN ( ' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ' )', ...$statuses );
		return $sql . $selection->date_sql( 'p.post_date' ) . $selection->unclassified_sql( $this->id(), 'post', 'p.ID' );
	}

	/**
	 * Privacy: the topics and replies of the member with this e-mail
	 * address, and the anonymous ones signed with it.
	 *
	 * @param string $email    E-mail address.
	 * @param int    $page     Page, from 1.
	 * @param int    $per_page Most identifiers returned.
	 * @return list<int>
	 */
	public function personal_objects( string $email, int $page, int $per_page ): array {
		global $wpdb;
		$user    = get_user_by( 'email', $email );
		$user_id = $user instanceof \WP_User ? (int) $user->ID : -1;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Paged privacy request.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_bbp_anonymous_email' WHERE p.post_type IN ( %s, %s ) AND ( p.post_author = %d OR m.meta_value = %s ) ORDER BY p.ID ASC LIMIT %d OFFSET %d", self::topic_type(), self::reply_type(), $user_id, $email, max( 1, $per_page ), max( 0, $page - 1 ) * max( 1, $per_page ) ) );
		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * The state sent to the model: the message and where it was posted,
	 * never its author (no name, e-mail, website or IP address, even for
	 * anonymous posting).
	 *
	 * @param string             $type    Post type (topic or reply).
	 * @param int                $parent_id  Forum (topic) or topic (reply) identifier.
	 * @param string             $title   Topic title ('' for a reply).
	 * @param string             $content Text.
	 * @param array<int, string> $tags  Topic tags.
	 * @return array<string, mixed>
	 */
	protected function state( string $type, int $parent_id, string $title, string $content, array $tags ): array {
		$is_reply = self::reply_type() === $type;
		$forum    = get_post( self::forum_of( $type, $parent_id ) );
		$topic    = $is_reply ? get_post( $parent_id ) : null;
		$tags     = array_slice( array_values( array_filter( array_map( array( CommentsSource::class, 'normalize' ), $tags ) ) ), 0, 5 );

		$state = array(
			'type'          => $is_reply ? 'forum reply' : 'forum topic',
			'site_language' => str_replace( '_', '-', get_locale() ),
			'forum'         => $forum instanceof WP_Post ? CommentsSource::normalize( $forum->post_title ) : null,
			'topic_title'   => $topic instanceof WP_Post ? CommentsSource::normalize( $topic->post_title ) : null,
			'title'         => $is_reply ? null : CommentsSource::normalize( $title ),
			'tags'          => array() === $tags ? null : $tags,
			'link_count'    => (int) preg_match_all( '#https?://|www\.#i', $content ),
			'text'          => mb_substr( CommentsSource::normalize( $content ), 0, $this->text_length() ),
		);
		return array_filter( $state, static fn ( $value ): bool => null !== $value && '' !== $value );
	}

	/**
	 * Forum of a topic (its parent) or of a reply (its topic's parent).
	 *
	 * @param string $type   Post type.
	 * @param int    $parent_id Parent identifier.
	 */
	private static function forum_of( string $type, int $parent_id ): int {
		if ( self::reply_type() !== $type ) {
			return $parent_id;
		}
		return $parent_id > 0 ? (int) wp_get_post_parent_id( $parent_id ) : 0;
	}

	/**
	 * Topic tags from the handler's tax_input (a list or a comma-separated
	 * string).
	 *
	 * @param mixed $input tax_input.
	 * @return list<string>
	 */
	private static function tags_from_input( mixed $input ): array {
		if ( ! is_array( $input ) || ! function_exists( 'bbp_get_topic_tag_tax_id' ) ) {
			return array();
		}
		$terms = $input[ (string) bbp_get_topic_tag_tax_id() ] ?? array();
		if ( is_string( $terms ) ) {
			$terms = explode( ',', $terms );
		}
		return is_array( $terms ) ? array_values( array_map( static fn ( $term ): string => is_scalar( $term ) ? (string) $term : '', $terms ) ) : array();
	}

	/**
	 * Whether bbPress' moderation would publish this stored message (its
	 * moderation keys and link limit, `bbp_check_for_moderation()`).
	 *
	 * @param WP_Post $post Topic or reply.
	 */
	private static function bbpress_allows( WP_Post $post ): bool {
		if ( ! function_exists( 'bbp_check_for_moderation' ) ) {
			return false;
		}
		$anonymous = array();
		if ( 0 === (int) $post->post_author ) {
			$anonymous = array(
				'bbp_anonymous_name'    => (string) get_post_meta( $post->ID, '_bbp_anonymous_name', true ),
				'bbp_anonymous_email'   => (string) get_post_meta( $post->ID, '_bbp_anonymous_email', true ),
				'bbp_anonymous_website' => (string) get_post_meta( $post->ID, '_bbp_anonymous_website', true ),
			);
		}
		return (bool) bbp_check_for_moderation( $anonymous, (int) $post->post_author, $post->post_title, $post->post_content );
	}

	/**
	 * The rule of bbPress: keymasters and the moderators of the forum are never
	 * moderated.
	 *
	 * @param int    $user_id User identifier (0: anonymous).
	 * @param string $type    Post type.
	 * @param int    $parent_id  Forum (topic) or topic (reply) identifier.
	 */
	public static function is_trusted( int $user_id, string $type, int $parent_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		$forum = self::forum_of( $type, $parent_id );
		return user_can( $user_id, 'keep_gate' ) || ( $forum > 0 ? user_can( $user_id, 'moderate', $forum ) : user_can( $user_id, 'moderate' ) );
	}

	/**
	 * Matching key between the pre and post stages.
	 *
	 * @param string $type   Post type.
	 * @param int    $parent_id Forum or topic identifier.
	 * @param int    $author Author identifier (0: anonymous).
	 */
	public static function correlation( string $type, int $parent_id, int $author ): string {
		return $type . ':' . $parent_id . ':' . $author;
	}

	/**
	 * The spam status of bbPress.
	 */
	public static function spam_status(): string {
		return function_exists( 'bbp_get_spam_status_id' ) ? (string) bbp_get_spam_status_id() : 'spam';
	}

	/**
	 * The pending status of bbPress.
	 */
	public static function pending_status(): string {
		return function_exists( 'bbp_get_pending_status_id' ) ? (string) bbp_get_pending_status_id() : 'pending';
	}
}
