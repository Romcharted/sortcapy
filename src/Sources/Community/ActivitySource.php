<?php
/**
 * Activity Source (BuddyPress).
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\Community;

use BP_Activity_Activity;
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

/**
 * Sorts new BuddyPress activity updates and their replies as they are posted.
 * Checked in BuddyPress 14.5.4.
 *
 * - pre:  `bp_activity_before_save` (bp-activity/classes/class-bp-activity-activity.php
 *         l. 265, the activity passed by reference), priority 5: after
 *         BuddyPress' moderation and disallowed keys (priority 2, which refuse
 *         the activity) and Akismet (priority 4), before the @-mentions are
 *         turned into links and their e-mails queued (priority 10, skipped for
 *         an activity marked spam). New activities only, of the types
 *         BuddyPress moderates (`activity_update`, `activity_comment`).
 *         `bp_activity_is_spam_before_save` (l. 254) is not used: it runs
 *         before the moderation and Akismet.
 * - post: `bp_activity_after_save` (l. 336), with the new identifier.
 *
 * BuddyPress has no moderation queue for activities: an activity is public
 * or spam (hidden from every stream, listed under Activity > Spam). "Hold"
 * therefore marks it spam with `bp_activity_mark_as_spam( $activity,
 * 'sortcapy' )` and adds HELD, so that wp-admin shows "Held for review"; a
 * reviewer's "Legitimate" publishes it again (`bp_activity_mark_as_ham()`).
 * The source is not `by_a_person`, so BuddyPress reports nothing to Akismet.
 *
 * When the model cannot be reached, the activity is published, as without
 * SortCapy, and classified again in the background (Source API 1.9: the
 * activity meta table has the meta mirror and the retries).
 */
class ActivitySource extends Source {

	/**
	 * Default length of the text sent, in characters.
	 */
	public const TEXT_MAX = 4000;

	/**
	 * Activity meta: SortCapy hid the activity for a review (not as spam).
	 */
	public const HELD = '_sortcapy_held';

	/**
	 * Setting: what to classify.
	 */
	public const KINDS = 'kinds';

	public const KIND_UPDATE = 'activity_update';
	public const KIND_REPLY  = 'activity_comment';

	/**
	 * Activities SortCapy hid during this request, for ActivityNotifications.
	 *
	 * @var array<int, true>
	 */
	private array $hidden_now = array();

	/**
	 * Builds the Source.
	 *
	 * @param SourceSettingsStore|null $settings Source settings.
	 */
	public function __construct( private ?SourceSettingsStore $settings = null ) {
	}

	/**
	 * Identifier.
	 */
	public function id(): string {
		return 'activity';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return __( 'Activity (BuddyPress)', 'sortcapy' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Sorts new BuddyPress activity updates and replies as they are posted: legitimate ones are published, spam is marked as spam, aggressive ones are hidden until you review them on SortCapy > To review (BuddyPress has no moderation queue: Activity > Spam lists them as "Held for review"). When the model cannot be reached, the activity is published, as without SortCapy, and classified again in the background.', 'sortcapy' );
	}

	/**
	 * Source API 1.9: the activity meta table has the meta mirror and the
	 * retries.
	 */
	public function min_core_version(): string {
		return '1.9';
	}

	/**
	 * BuddyPress activities, with their meta table (`$wpdb->activitymeta`).
	 */
	public function object_type(): string {
		return 'activity';
	}

	/**
	 * BuddyPress with its Activity Streams component.
	 *
	 * @return list<Requirement>
	 */
	public function requires(): array {
		return array( new Requirement( 'function', 'bp_activity_add', 'BuddyPress Activity Streams' ) );
	}

	/**
	 * Hooks.
	 *
	 * @return list<Hook>
	 */
	public function hooks(): array {
		return array(
			new Hook( 'bp_activity_before_save', Hook::PRE, 5, 1 ),
			new Hook( 'bp_activity_after_save', Hook::POST, 5, 1 ),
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
			'hold'    => __( 'Hide until reviewed', 'sortcapy' ),
			'spam'    => __( 'Mark as spam', 'sortcapy' ),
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
				new Category( 'ham', __( 'Legitimate', 'sortcapy' ), 'A genuine update or reply from a member of the community: news, a question, an opinion, a thank you, even if short, negative or off topic.', 'approve' ),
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
				__( 'New activity updates, replies to them, or both.', 'sortcapy' ),
				array( self::KIND_UPDATE, self::KIND_REPLY ),
				array(
					array(
						'value' => self::KIND_UPDATE,
						'label' => __( 'Activity updates', 'sortcapy' ),
					),
					array(
						'value' => self::KIND_REPLY,
						'label' => __( 'Replies to updates', 'sortcapy' ),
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
		return 'Classify this message posted in the activity stream of an online community.';
	}

	/**
	 * Activity types classified now.
	 *
	 * @return list<string>
	 */
	public function types(): array {
		$kinds = null === $this->settings ? array( self::KIND_UPDATE, self::KIND_REPLY ) : $this->settings->get( $this )->option_list( self::KINDS );
		return array_values( array_intersect( array( self::KIND_UPDATE, self::KIND_REPLY ), $kinds ) );
	}

	/**
	 * Characters of the activity sent to the model.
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
		$activity = $args[0] ?? null;
		if ( ! $activity instanceof BP_Activity_Activity || ! in_array( (string) $activity->type, $this->types(), true ) ) {
			return null;
		}
		if ( Hook::POST === $stage ) {
			return (int) $activity->id > 0 ? new Item( array(), self::correlation( $activity ), (int) $activity->id ) : null;
		}

		$refused = $activity->errors instanceof \WP_Error && $activity->errors->has_errors();
		if ( ! empty( $activity->id ) || ! empty( $activity->is_spam ) || $refused || empty( $activity->component ) ) {
			// An edit, an activity Akismet already marked, or one BuddyPress' moderation refuses.
			return null;
		}

		$user_id = (int) $activity->user_id;
		return new Item(
			$this->state( $activity ),
			self::correlation( $activity ),
			0,
			$user_id > 0 && user_can( $user_id, 'bp_moderate' )
		);
	}

	/**
	 * Rebuilds the item of a stored activity.
	 *
	 * @param int $object_id Activity identifier.
	 */
	public function load( int $object_id ): ?Item {
		$activity = self::activity( $object_id );
		if ( null === $activity || ! in_array( (string) $activity->type, array( self::KIND_UPDATE, self::KIND_REPLY ), true ) ) {
			return null;
		}
		return new Item( $this->state( $activity ), self::correlation( $activity ), $object_id );
	}

	/**
	 * Pre stage: marks the activity spam (spam, or hidden for a review)
	 * before BuddyPress saves it. The hook is an action: the value returned
	 * is not used.
	 *
	 * @param Decision     $decision Decision.
	 * @param Item         $item     Item.
	 * @param array<mixed> $args     Hook arguments.
	 */
	public function apply( Decision $decision, Item $item, array $args ): Applied {
		$activity = $args[0] ?? null;
		$target   = $this->target( $decision );
		if ( 'approve' !== $target && $activity instanceof BP_Activity_Activity ) {
			// bp_activity_mark_as_spam() clears the cache of the activity's
			// ID, which a new activity does not have yet (null is not a valid
			// cache key); 0 keeps save() inserting it.
			$activity->id = (int) $activity->id;
			bp_activity_mark_as_spam( $activity, 'sortcapy' );
		}
		return new Applied( $activity, self::applied( $target ) );
	}

	/**
	 * The action recorded for a target: an activity hidden until a review is
	 * recorded as Source::REVIEW (Source API 1.7), so that it is listed on
	 * SortCapy > To review whatever the confidence; BuddyPress has no queue of
	 * its own where a moderator would look for it.
	 *
	 * @param string $target approve, hold or spam.
	 */
	private static function applied( string $target ): string {
		return 'hold' === $target ? self::REVIEW : $target;
	}

	/**
	 * Post stage: the activity exists. A hidden one gets HELD, and is noted so
	 * that its reply notification and the author's "latest update" are left
	 * out (boot()).
	 *
	 * @param Decision    $decision Decision.
	 * @param Item        $target   Post-stage item.
	 * @param string|null $action   Action apply() returned.
	 */
	public function after_store( Decision $decision, Item $target, ?string $action ): void {
		if ( self::REVIEW === $action || 'spam' === $action ) {
			$this->hidden_now[ $target->object_id ] = true;
		}
		if ( self::REVIEW === $action ) {
			bp_activity_update_meta( $target->object_id, self::HELD, '1' );
		}
	}

	/**
	 * What BuddyPress does after saving a hidden activity, which the spam
	 * status alone does not stop (checked in BuddyPress 14.5.4):
	 *
	 * - `bp_activity_comment_posted` (bp-activity-functions.php l. 2915)
	 *   fires for every new reply: its listeners e-mail and notify the
	 *   authors of the update and of the parent reply
	 *   (`bp_activity_new_comment_notification_helper`, l. 4055) and copy the
	 *   reply to the blog post's comments (`bp_blogs_sync_add_from_activity_comment`,
	 *   bp-blogs-activity.php l. 857). For a reply SortCapy hid, they are
	 *   removed for that call only.
	 * - `bp_activity_posted_update` (l. 2243) and `bp_groups_posted_update`
	 *   (bp-groups-activity.php l. 636) come after BuddyPress stored the
	 *   update as the member's "latest update" (shown on the profile): it is
	 *   removed, as BuddyPress' Akismet integration does for spam.
	 *
	 * @-mention e-mails need nothing: BuddyPress skips them for an activity
	 * marked spam before its priority 10 (`bp_activity_at_name_filter_updates`).
	 */
	public function boot(): void {
		add_action( 'bp_activity_comment_posted', array( $this, 'hold_back_reply_notifications' ), 1, 1 );
		add_action( 'bp_activity_posted_update', array( $this, 'forget_latest_update' ), 20, 3 );
		add_action( 'bp_groups_posted_update', array( $this, 'forget_group_latest_update' ), 20, 4 );
	}

	/**
	 * Listeners of `bp_activity_comment_posted` that announce or copy a reply.
	 *
	 * @return list<string>
	 */
	private static function reply_listeners(): array {
		return array( 'bp_activity_new_comment_notification_helper', 'bp_blogs_sync_add_from_activity_comment' );
	}

	/**
	 * A reply was posted: if SortCapy hid it, its notifications are removed
	 * for this call and added back once the hook has run.
	 *
	 * @param mixed $comment_id Reply (activity) identifier.
	 */
	public function hold_back_reply_notifications( mixed $comment_id ): void {
		if ( ! is_numeric( $comment_id ) || ! $this->hidden_now( (int) $comment_id ) ) {
			return;
		}
		$removed = array();
		foreach ( self::reply_listeners() as $listener ) {
			$priority = has_action( 'bp_activity_comment_posted', $listener );
			if ( false !== $priority && remove_action( 'bp_activity_comment_posted', $listener, $priority ) ) {
				$removed[ $listener ] = $priority;
			}
		}
		if ( array() === $removed ) {
			return;
		}
		$restore = static function () use ( &$restore, $removed ): void {
			remove_action( 'bp_activity_comment_posted', $restore, PHP_INT_MAX );
			foreach ( $removed as $listener => $priority ) {
				if ( is_callable( $listener ) ) {
					add_action( 'bp_activity_comment_posted', $listener, $priority, 3 );
				}
			}
		};
		add_action( 'bp_activity_comment_posted', $restore, PHP_INT_MAX, 0 );
	}

	/**
	 * A member posted an update: if SortCapy hid it, it is not their latest
	 * update.
	 *
	 * @param mixed $content     Content.
	 * @param mixed $user_id     Author.
	 * @param mixed $activity_id Activity identifier.
	 */
	public function forget_latest_update( mixed $content, mixed $user_id, mixed $activity_id ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Hook signature.
		if ( is_numeric( $activity_id ) && is_numeric( $user_id ) && $this->hidden_now( (int) $activity_id ) ) {
			$latest = bp_get_user_meta( (int) $user_id, 'bp_latest_update', true );
			if ( is_array( $latest ) && (int) ( $latest['id'] ?? 0 ) === (int) $activity_id ) {
				bp_delete_user_meta( (int) $user_id, 'bp_latest_update' );
			}
		}
	}

	/**
	 * A member posted an update in a group (same as forget_latest_update()).
	 *
	 * @param mixed $content     Content.
	 * @param mixed $user_id     Author.
	 * @param mixed $group_id    Group.
	 * @param mixed $activity_id Activity identifier.
	 */
	public function forget_group_latest_update( mixed $content, mixed $user_id, mixed $group_id, mixed $activity_id ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Hook signature.
		$this->forget_latest_update( $content, $user_id, $activity_id );
	}

	/**
	 * Whether SortCapy hid this activity during this request.
	 *
	 * @param int $activity_id Activity identifier.
	 */
	public function hidden_now( int $activity_id ): bool {
		return isset( $this->hidden_now[ $activity_id ] );
	}

	/**
	 * Asynchronous decision (after an outage, or "Reclassify"): the activity
	 * was published by the fallback; it is hidden now if it should be, unless
	 * someone already marked it spam.
	 *
	 * @param Decision $decision Decision.
	 * @param Item     $item     Item from load().
	 */
	public function apply_later( Decision $decision, Item $item ): ?string {
		$activity = self::activity( $item->object_id );
		if ( null === $activity || ! empty( $activity->is_spam ) ) {
			return null;
		}
		$target = $this->target( $decision );
		$this->set( $activity, $target );
		return self::applied( $target );
	}

	/**
	 * Review: applies the action of the category a moderator chose.
	 *
	 * @param string $action    approve, hold or spam.
	 * @param int    $object_id Activity identifier.
	 */
	public function apply_review( string $action, int $object_id ): ?string {
		$activity = self::activity( $object_id );
		if ( null === $activity || ! isset( $this->outcomes()[ $action ] ) ) {
			return null;
		}
		$this->set( $activity, $action );
		return $action;
	}

	/**
	 * Publishes, hides or spams a stored activity, as BuddyPress' Activity
	 * screen does (mark, then save), without its moderation keys (which could
	 * refuse the save of an existing activity) and without Akismet.
	 *
	 * @param BP_Activity_Activity $activity Activity.
	 * @param string               $target   approve, hold or spam.
	 */
	private function set( BP_Activity_Activity $activity, string $target ): void {
		$id = (int) $activity->id;
		if ( 'hold' === $target ) {
			bp_activity_update_meta( $id, self::HELD, '1' );
		} else {
			bp_activity_delete_meta( $id, self::HELD );
		}

		$spam = 'approve' !== $target;
		if ( (bool) $activity->is_spam === $spam ) {
			return;
		}
		if ( $spam ) {
			bp_activity_mark_as_spam( $activity, 'sortcapy' );
		} else {
			bp_activity_mark_as_ham( $activity, 'sortcapy' );
		}
		self::save_quietly( $activity );
	}

	/**
	 * Saves an existing activity without BuddyPress' moderation keys and
	 * Akismet's check.
	 *
	 * @param BP_Activity_Activity $activity Activity.
	 */
	private static function save_quietly( BP_Activity_Activity $activity ): void {
		$akismet = function_exists( 'buddypress' ) && isset( buddypress()->activity->akismet ) ? buddypress()->activity->akismet : null;
		$checks  = array(
			array( 'bp_activity_check_moderation_keys', 2 ),
			array( 'bp_activity_check_disallowed_keys', 2 ),
		);
		if ( is_object( $akismet ) ) {
			$checks[] = array( array( $akismet, 'check_activity' ), 4 );
		}
		$removed = array();
		foreach ( $checks as $check ) {
			if ( remove_action( 'bp_activity_before_save', $check[0], $check[1] ) ) {
				$removed[] = $check;
			}
		}
		try {
			$activity->save();
		} finally {
			foreach ( $removed as $check ) {
				if ( is_callable( $check[0] ) ) {
					add_action( 'bp_activity_before_save', $check[0], $check[1], 1 );
				}
			}
		}
	}

	/**
	 * What to do with the activity. The fallback of an outage is to publish
	 * (decided before this method: an error never reaches apply() as a hold).
	 *
	 * @param Decision $decision Decision.
	 */
	public function target( Decision $decision ): string {
		if ( Decision::ERROR === $decision->status ) {
			return 'approve';
		}
		$auto      = Decision::AUTO === $decision->status;
		$suggested = Decision::SUGGESTED === $decision->status;
		if ( ! $auto && ! $suggested ) {
			return 'hold';
		}
		return match ( $decision->action ) {
			'approve' => 'approve',
			'spam'    => $auto ? 'spam' : 'hold',
			default   => 'hold',
		};
	}

	/**
	 * Review: users who moderate the community (`bp_moderate`).
	 *
	 * @param int $object_id Activity identifier.
	 */
	public function can_review( int $object_id ): bool {
		return parent::can_review( $object_id ) && current_user_can( 'bp_moderate' );
	}

	/**
	 * Review: where it was posted, the start of the text, the author and the
	 * state.
	 *
	 * @param int $object_id Activity identifier.
	 */
	public function preview( int $object_id ): ?Preview {
		$activity = self::activity( $object_id );
		if ( null === $activity ) {
			return null;
		}
		$group = self::group_name( $activity, false );
		$title = self::KIND_REPLY === $activity->type ? __( 'Reply to an activity update', 'sortcapy' ) : __( 'Activity update', 'sortcapy' );
		if ( null !== $group ) {
			/* translators: 1: "Activity update" or "Reply to an activity update", 2: group name. */
			$title = sprintf( __( '%1$s in %2$s', 'sortcapy' ), $title, $group );
		}

		return new Preview(
			CommentsSource::normalize( $title ),
			Preview::excerpt( CommentsSource::normalize( (string) $activity->content ) ),
			CommentsSource::normalize( (string) get_the_author_meta( 'display_name', (int) $activity->user_id ) ),
			add_query_arg(
				array(
					'page'   => 'bp-activity',
					'aid'    => $object_id,
					'action' => 'edit',
				),
				admin_url( 'admin.php' )
			),
			self::state_label( $activity )
		);
	}

	/**
	 * Readable state: Published, Spam or Held for review.
	 *
	 * @param BP_Activity_Activity $activity Activity.
	 */
	public static function state_label( BP_Activity_Activity $activity ): string {
		if ( empty( $activity->is_spam ) ) {
			return _x( 'Published', 'state of one message', 'sortcapy' );
		}
		return self::is_held( (int) $activity->id ) ? __( 'Held for review', 'sortcapy' ) : __( 'Spam', 'sortcapy' );
	}

	/**
	 * Whether SortCapy hid this activity for a review (rather than as spam).
	 *
	 * @param int $activity_id Activity identifier.
	 */
	public static function is_held( int $activity_id ): bool {
		return function_exists( 'bp_activity_get_meta' ) && '1' === (string) bp_activity_get_meta( $activity_id, self::HELD, true );
	}

	/**
	 * Bulk: published activities; a job only records their label (it never
	 * hides anything: the review queue lists those it should).
	 *
	 * @return array<string, string>
	 */
	public function bulk_statuses(): array {
		return array(
			'published' => __( 'Published (label only)', 'sortcapy' ),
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
		$table = self::table();
		if ( null === $where || '' === $table ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- BuddyPress' table; keyset pagination; bulk_where() is built with prepare().
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT a.id FROM {$table} a WHERE a.id > %d", $after_id ) . $where . $wpdb->prepare( ' ORDER BY a.id ASC LIMIT %d', max( 1, $limit ) ) );
		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Bulk: number of selected activities.
	 *
	 * @param BulkSelection $selection Selection.
	 */
	public function bulk_count( BulkSelection $selection ): int {
		global $wpdb;
		$where = $this->bulk_where( $selection );
		$table = self::table();
		if ( null === $where || '' === $table ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- BuddyPress' table; bulk_where() is built with prepare().
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} a WHERE 1 = 1" . $where );
	}

	/**
	 * Conditions shared by bulk_ids() and bulk_count().
	 *
	 * @param BulkSelection $selection Selection.
	 */
	private function bulk_where( BulkSelection $selection ): ?string {
		global $wpdb;
		$types = $this->types();
		if ( array() === $types ) {
			return null;
		}
		$sql = $wpdb->prepare( ' AND a.is_spam = 0 AND a.type IN ( ' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ' )', ...$types );
		return $sql . $selection->date_sql( 'a.date_recorded' ) . $selection->unclassified_sql( $this->id(), 'activity', 'a.id' );
	}

	/**
	 * Privacy: the updates and replies of the member with this e-mail
	 * address.
	 *
	 * @param string $email    E-mail address.
	 * @param int    $page     Page, from 1.
	 * @param int    $per_page Most identifiers returned.
	 * @return list<int>
	 */
	public function personal_objects( string $email, int $page, int $per_page ): array {
		global $wpdb;
		$user  = get_user_by( 'email', $email );
		$table = self::table();
		if ( ! $user instanceof \WP_User || '' === $table ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- BuddyPress' table, paged privacy request.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE user_id = %d AND type IN ( %s, %s ) ORDER BY id ASC LIMIT %d OFFSET %d', $table, (int) $user->ID, self::KIND_UPDATE, self::KIND_REPLY, max( 1, $per_page ), max( 0, $page - 1 ) * max( 1, $per_page ) ) );
		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * The state sent to the model: the text and where it was posted, never
	 * its author. A group's name is sent only for a public group; @-mentions
	 * become "@member".
	 *
	 * @param BP_Activity_Activity $activity Activity.
	 * @return array<string, mixed>
	 */
	protected function state( BP_Activity_Activity $activity ): array {
		$is_reply = self::KIND_REPLY === $activity->type;
		$content  = (string) $activity->content;
		$text     = (string) preg_replace( '/(?<![\w@.])@[\p{L}\p{N}_.\-]+/u', '@member', CommentsSource::normalize( $content ) );

		$state = array(
			'type'          => $is_reply ? 'reply to an activity update' : 'activity update',
			'site_language' => str_replace( '_', '-', get_locale() ),
			'component'     => (string) $activity->component,
			'group'         => self::group_name( $activity, true ),
			'is_reply'      => $is_reply,
			'link_count'    => (int) preg_match_all( '#https?://|www\.#i', $content ),
			'text'          => mb_substr( $text, 0, $this->text_length() ),
		);
		return array_filter( $state, static fn ( $value ): bool => null !== $value && '' !== $value );
	}

	/**
	 * Name of the group an activity was posted in. With $public_only, only a
	 * public group's name (a private or hidden group's name is never sent).
	 *
	 * @param BP_Activity_Activity $activity    Activity.
	 * @param bool                 $public_only Whether to leave private and hidden groups out.
	 */
	private static function group_name( BP_Activity_Activity $activity, bool $public_only ): ?string {
		if ( ! function_exists( 'groups_get_group' ) ) {
			return null;
		}
		$group_id = 0;
		if ( 'groups' === $activity->component ) {
			$group_id = (int) $activity->item_id;
		} elseif ( self::KIND_REPLY === $activity->type ) {
			$parent = self::activity( (int) $activity->item_id );
			if ( null !== $parent && 'groups' === $parent->component ) {
				$group_id = (int) $parent->item_id;
			}
		}
		if ( $group_id <= 0 ) {
			return null;
		}
		$group = groups_get_group( $group_id );
		if ( empty( $group->id ) || ( $public_only && 'public' !== $group->status ) ) {
			return null;
		}
		return CommentsSource::normalize( (string) $group->name );
	}

	/**
	 * A stored activity, or null.
	 *
	 * @param int $activity_id Activity identifier.
	 */
	public static function activity( int $activity_id ): ?BP_Activity_Activity {
		if ( $activity_id <= 0 || ! class_exists( BP_Activity_Activity::class ) ) {
			return null;
		}
		$activity = new BP_Activity_Activity( $activity_id );
		return empty( $activity->id ) ? null : $activity;
	}

	/**
	 * BuddyPress' activity table ('' without BuddyPress).
	 */
	private static function table(): string {
		if ( ! function_exists( 'buddypress' ) || ! isset( buddypress()->activity->table_name ) ) {
			return '';
		}
		return (string) buddypress()->activity->table_name;
	}

	/**
	 * Matching key between the pre and post stages.
	 *
	 * @param BP_Activity_Activity $activity Activity.
	 */
	public static function correlation( BP_Activity_Activity $activity ): string {
		return implode( ':', array( (string) $activity->type, (int) $activity->user_id, (int) $activity->item_id, (int) $activity->secondary_item_id ) );
	}
}
