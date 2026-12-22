<?php
/**
 * BuddyPress registrations Source.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\Community;

use BP_Email;
use BP_Signup;
use SortCapy\Pipeline\Decision;
use SortCapy\Sources\Applied;
use SortCapy\Sources\BulkSelection;
use SortCapy\Sources\Category;
use SortCapy\Sources\Comments\CommentsSource;
use SortCapy\Sources\Hook;
use SortCapy\Sources\Item;
use SortCapy\Sources\Preview;
use SortCapy\Sources\Registrations\RegistrationsSource;
use SortCapy\Sources\Requirement;
use SortCapy\Sources\Source;
use SortCapy\Sources\SourceSettings;
use WP_Error;

/**
 * Sorts sign-ups on BuddyPress' registration page (and its REST route), on
 * the model of the Registrations Source. Checked in BuddyPress 14.5.4.
 *
 * - pre:  `bp_core_validate_user_signup` (bp-members/bp-members-functions.php
 *         l. 1775), priority 20: an error already present means BuddyPress
 *         refuses the sign-up, so no call is made. Refusing adds an error
 *         under `user_email`, which the registration page shows next to the
 *         e-mail field (screens/register.php l. 86).
 * - post: `bp_core_signups_after_add` (classes/class-bp-signup.php l. 513),
 *         with the pending sign-up's identifier. Since BuddyPress 14 the
 *         WordPress account only exists once the sign-up is activated: the
 *         object is the row of `{prefix}signups`, which has no meta table
 *         (object type `bp_signup`, Source API 1.4: no meta mirror, no
 *         automatic new attempt, reviewed on SortCapy > To review).
 *
 * "Hold for manual approval" sends no activation e-mail: BuddyPress applies
 * `bp_core_signup_send_activation_key` (l. ~1922) after the post stage. The
 * sign-up waits on Users > Pending accounts, where an admin activates it.
 * SignupsSource::boot() also keeps the "resend the activation e-mail" paths
 * (the login screen, the REST route) from sending it, and replaces the login
 * message of a held sign-up. When the model cannot be reached, the sign-up
 * goes on as without SortCapy (activation e-mail sent) and is marked for
 * review; it is not classified again automatically.
 */
class SignupsSource extends Source {

	/**
	 * Key of the sign-up's meta (BuddyPress' `meta` column) where SortCapy
	 * keeps its state: flagged, awaiting_approval or blocked.
	 */
	public const STATE = 'sortcapy_state';

	/**
	 * BuddyPress e-mail types that carry the activation link.
	 */
	private const ACTIVATION_EMAILS = array( 'core-user-registration', 'core-user-registration-with-blog' );

	/**
	 * E-mail addresses held at the post stage of this request (correlation
	 * keys), for the activation e-mail filter.
	 *
	 * @var array<string, true>
	 */
	private array $held_now = array();

	/**
	 * BuddyPress e-mails being sent to a held sign-up (spl_object_id).
	 *
	 * @var array<int, true>
	 */
	private array $refused_emails = array();

	/**
	 * Identifier.
	 */
	public function id(): string {
		return 'bp_signups';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return __( 'Registrations (BuddyPress)', 'sortcapy' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Sorts sign-ups on the BuddyPress registration page: bots are refused, suspicious sign-ups get no activation e-mail and wait for you on Users > Pending accounts. When the model cannot be reached, the sign-up goes on as without SortCapy (the activation e-mail is sent) and is marked for review.', 'sortcapy' );
	}

	/**
	 * Source API 1.4: objects without a meta table, after_store() and boot().
	 */
	public function min_core_version(): string {
		return '1.4';
	}

	/**
	 * Rows of BuddyPress' signups table.
	 */
	public function object_type(): string {
		return 'bp_signup';
	}

	/**
	 * BuddyPress.
	 *
	 * @return list<Requirement>
	 */
	public function requires(): array {
		return array( new Requirement( 'class', 'BP_Signup', 'BuddyPress' ) );
	}

	/**
	 * Hooks.
	 *
	 * @return list<Hook>
	 */
	public function hooks(): array {
		return array(
			new Hook( 'bp_core_validate_user_signup', Hook::PRE, 20, 1 ),
			new Hook( 'bp_core_signups_after_add', Hook::POST, 10, 2 ),
		);
	}

	/**
	 * Actions.
	 *
	 * @return array<string, string>
	 */
	public function outcomes(): array {
		return array(
			'allow' => __( 'Accept the sign-up', 'sortcapy' ),
			'flag'  => __( 'Accept and mark for review', 'sortcapy' ),
			'hold'  => __( 'Hold for manual approval', 'sortcapy' ),
			'block' => __( 'Refuse the registration', 'sortcapy' ),
		);
	}

	/**
	 * Defaults: the Registrations Source's categories.
	 */
	public function default_settings(): SourceSettings {
		return new SourceSettings(
			false,
			SourceSettings::DEFAULT_AUTO_THRESHOLD,
			SourceSettings::DEFAULT_REVIEW_FLOOR,
			array(
				new Category( 'legit', __( 'Genuine person', 'sortcapy' ), 'A real person signing up: a plausible name or username, an ordinary e-mail provider or a company domain.', 'allow' ),
				new Category( 'suspicious', __( 'Suspicious', 'sortcapy' ), 'Possibly fake but not clearly automated: random-looking username or throwaway e-mail domain.', 'hold' ),
				new Category( 'bot', __( 'Bot or fake account', 'sortcapy' ), 'An automated or fake sign-up: gibberish or keyword-stuffed username, disposable e-mail domain.', 'block' ),
			)
		);
	}

	/**
	 * Instructions of the Choice question.
	 */
	public function instructions(): string {
		return 'Classify this new account registration on an online community: a genuine person, or a bot or fake account.';
	}

	/**
	 * Builds the item.
	 *
	 * @param string       $stage Stage.
	 * @param array<mixed> $args  Hook arguments.
	 */
	public function extract( string $stage, array $args ): ?Item {
		if ( Hook::POST === $stage ) {
			$signup_id = $args[0] ?? 0;
			$data      = $args[1] ?? array();
			if ( ! is_numeric( $signup_id ) || (int) $signup_id <= 0 || ! is_array( $data ) || ! is_string( $data['user_email'] ?? null ) ) {
				return null;
			}
			return new Item( array(), self::correlation( $data['user_email'] ), (int) $signup_id );
		}

		$result = $args[0] ?? null;
		if ( ! is_array( $result ) || ! ( $result['errors'] ?? null ) instanceof WP_Error || $result['errors']->has_errors() ) {
			// BuddyPress already refuses it: no call.
			return null;
		}
		$login = is_string( $result['user_name'] ?? null ) ? $result['user_name'] : '';
		$email = is_string( $result['user_email'] ?? null ) ? $result['user_email'] : '';
		if ( '' === $email ) {
			return null;
		}

		return new Item(
			$this->state( $login, $email ),
			self::correlation( $email ),
			0,
			current_user_can( 'create_users' )
		);
	}

	/**
	 * Rebuilds the item of a pending sign-up.
	 *
	 * @param int $object_id Sign-up identifier.
	 */
	public function load( int $object_id ): ?Item {
		$signup = self::signup( $object_id );
		if ( null === $signup ) {
			return null;
		}
		return new Item( $this->state( (string) $signup->user_login, (string) $signup->user_email ), self::correlation( (string) $signup->user_email ), $object_id );
	}

	/**
	 * Pre stage: the validation result, with one more error when the
	 * registration is refused.
	 *
	 * @param Decision     $decision Decision.
	 * @param Item         $item     Item.
	 * @param array<mixed> $args     Hook arguments.
	 */
	public function apply( Decision $decision, Item $item, array $args ): Applied {
		$result = $args[0] ?? null;
		$target = $this->target( $decision );
		if ( 'block' === $target && is_array( $result ) && ( $result['errors'] ?? null ) instanceof WP_Error ) {
			$result['errors']->add( 'user_email', __( 'This registration could not be accepted. If you are a person, please contact the site owner.', 'sortcapy' ) );
		}
		return new Applied( $result, $target );
	}

	/**
	 * Post stage: the sign-up exists; marks or holds it before BuddyPress
	 * sends the activation e-mail.
	 *
	 * @param Decision    $decision Decision.
	 * @param Item        $target   Post-stage item.
	 * @param string|null $action   Action apply() returned.
	 */
	public function after_store( Decision $decision, Item $target, ?string $action ): void {
		if ( 'hold' === $action ) {
			$this->held_now[ $target->correlation ] = true;
		}
		if ( null !== $action ) {
			$this->set_state( $target->object_id, $action );
		}
	}

	/**
	 * "Reclassify" (no automatic new attempt for sign-ups): applied only if
	 * the sign-up is still as the fallback left it (accepted, maybe marked)
	 * and not activated. "Refuse" holds it: it already exists.
	 *
	 * @param Decision $decision Decision.
	 * @param Item     $item     Item from load().
	 */
	public function apply_later( Decision $decision, Item $item ): ?string {
		if ( ! in_array( self::state_of( $item->object_id ), array( '', RegistrationsSource::STATE_FLAGGED ), true ) ) {
			return null;
		}
		$target = $this->target( $decision );
		if ( 'block' === $target ) {
			$target = 'hold';
		}
		return $this->apply_signup( $item->object_id, $target ) ? $target : null;
	}

	/**
	 * Review: applies the chosen category's action as is. Accepting a held
	 * sign-up sends its activation e-mail; "Refuse" keeps it from being
	 * activated by its owner (it is never deleted, an admin can still
	 * activate it).
	 *
	 * @param string $action    allow, flag, hold or block.
	 * @param int    $object_id Sign-up identifier.
	 */
	public function apply_review( string $action, int $object_id ): ?string {
		return $this->apply_signup( $object_id, $action ) ? $action : null;
	}

	/**
	 * Applies an action to a pending sign-up. False for an unknown or
	 * already activated one.
	 *
	 * @param int    $signup_id Sign-up identifier.
	 * @param string $action    allow, flag, hold or block.
	 */
	public function apply_signup( int $signup_id, string $action ): bool {
		$signup = self::signup( $signup_id );
		if ( null === $signup || ! empty( $signup->active ) || ! isset( $this->outcomes()[ $action ] ) ) {
			return false;
		}
		$was_held = in_array( self::state_of( $signup_id ), array( RegistrationsSource::STATE_AWAITING, RegistrationsSource::STATE_BLOCKED ), true );
		$this->set_state( $signup_id, $action );
		if ( $was_held && in_array( $action, array( 'allow', 'flag' ), true ) ) {
			// Its activation e-mail was never sent.
			BP_Signup::resend( array( $signup_id ) );
		}
		return true;
	}

	/**
	 * Stores SortCapy's state in the sign-up's meta.
	 *
	 * @param int    $signup_id Sign-up identifier.
	 * @param string $action    allow, flag, hold or block.
	 */
	private function set_state( int $signup_id, string $action ): void {
		$state = match ( $action ) {
			'flag'  => RegistrationsSource::STATE_FLAGGED,
			'hold'  => RegistrationsSource::STATE_AWAITING,
			'block' => RegistrationsSource::STATE_BLOCKED,
			default => '',
		};
		BP_Signup::update(
			array(
				'signup_id' => $signup_id,
				'meta'      => array( self::STATE => $state ),
			)
		);
	}

	/**
	 * What to do with the sign-up (the Registrations Source's rules: an
	 * outage or a doubt accepts and marks it).
	 *
	 * @param Decision $decision Decision.
	 */
	public function target( Decision $decision ): string {
		$auto      = Decision::AUTO === $decision->status;
		$suggested = Decision::SUGGESTED === $decision->status;
		if ( ( ! $auto && ! $suggested ) || null === $decision->action || ! isset( $this->outcomes()[ $decision->action ] ) ) {
			return 'flag';
		}
		if ( $suggested && 'block' === $decision->action ) {
			return 'hold';
		}
		return $decision->action;
	}

	/**
	 * The activation e-mail of a held sign-up, and the ways to ask for it
	 * again.
	 */
	public function boot(): void {
		add_filter( 'bp_core_signup_send_activation_key', array( $this, 'filter_send_activation_key' ), 20, 3 );
		add_action( 'bp_send_email', array( $this, 'watch_email' ), 20, 4 );
		add_filter( 'bp_email_validate', array( $this, 'filter_email_validate' ), 20, 2 );
		add_filter( 'authenticate', array( $this, 'filter_authenticate' ), 31, 2 );
		add_action( 'login_form_bp-resend-activation', array( $this, 'refuse_resend' ), 1 );
	}

	/**
	 * No activation e-mail for a sign-up held during this request.
	 *
	 * @param mixed $send       Whether to send it.
	 * @param mixed $user_id    Unused (false since BuddyPress 14).
	 * @param mixed $user_email E-mail address.
	 * @return mixed
	 */
	public function filter_send_activation_key( mixed $send, mixed $user_id = false, mixed $user_email = '' ): mixed { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Hook signature.
		if ( is_string( $user_email ) && isset( $this->held_now[ self::correlation( $user_email ) ] ) ) {
			return false;
		}
		return $send;
	}

	/**
	 * Notes a BuddyPress activation e-mail addressed to a held sign-up (the
	 * login screen's or the REST route's "resend"), unless a user who
	 * manages users sends it from Users > Pending accounts.
	 *
	 * @param mixed $email      BP_Email.
	 * @param mixed $email_type E-mail type.
	 * @param mixed $to         Recipient.
	 * @param mixed $args       Arguments, with the tokens.
	 */
	public function watch_email( mixed $email, mixed $email_type, mixed $to = null, mixed $args = array() ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Hook signature.
		if ( ! $email instanceof BP_Email || ! in_array( $email_type, self::ACTIVATION_EMAILS, true ) || current_user_can( 'edit_users' ) ) {
			return;
		}
		$key = is_array( $args ) && is_array( $args['tokens'] ?? null ) && is_string( $args['tokens']['key'] ?? null ) ? $args['tokens']['key'] : '';
		if ( '' === $key ) {
			return;
		}
		$found  = BP_Signup::get( array( 'activation_key' => $key ) );
		$signup = is_array( $found ) && isset( $found['signups'][0] ) ? $found['signups'][0] : null;
		if ( $signup instanceof BP_Signup && self::is_held( (int) $signup->signup_id ) ) {
			$this->refused_emails[ spl_object_id( $email ) ] = true;
		}
	}

	/**
	 * Refuses the e-mails watch_email() noted.
	 *
	 * @param mixed $valid Validation result.
	 * @param mixed $email BP_Email.
	 * @return mixed
	 */
	public function filter_email_validate( mixed $valid, mixed $email ): mixed {
		if ( $email instanceof BP_Email && isset( $this->refused_emails[ spl_object_id( $email ) ] ) ) {
			unset( $this->refused_emails[ spl_object_id( $email ) ] );
			return new WP_Error( 'sortcapy_signup_held', 'This sign-up waits for the approval of the site owner.' );
		}
		return $valid;
	}

	/**
	 * The login screen: a held sign-up gets a neutral message, without
	 * BuddyPress' "resend the activation e-mail" link.
	 *
	 * @param mixed $user     User, WP_Error or null.
	 * @param mixed $username Username typed.
	 * @return mixed
	 */
	public function filter_authenticate( mixed $user, mixed $username = '' ): mixed {
		if ( ! $user instanceof WP_Error || ! in_array( 'bp_account_not_activated', $user->get_error_codes(), true ) || ! is_string( $username ) ) {
			return $user;
		}
		$found  = BP_Signup::get( array( 'user_login' => sanitize_user( $username ) ) );
		$signup = is_array( $found ) && isset( $found['signups'][0] ) ? $found['signups'][0] : null;
		if ( ! $signup instanceof BP_Signup || ! self::is_held( (int) $signup->signup_id ) ) {
			return $user;
		}
		return new WP_Error( 'bp_account_not_activated', '<strong>' . esc_html__( 'Error:', 'sortcapy' ) . '</strong> ' . esc_html( self::waiting_message() ) );
	}

	/**
	 * The login screen's "resend" link for a held sign-up: BuddyPress' handler
	 * is skipped and the neutral message shown.
	 */
	public function refuse_resend(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- BuddyPress checks its nonce in its own handler; only the identifier is read here, to skip that handler.
		$signup_id = isset( $_GET['id'] ) && is_numeric( $_GET['id'] ) ? (int) $_GET['id'] : 0;
		if ( $signup_id <= 0 || ! self::is_held( $signup_id ) ) {
			return;
		}
		remove_action( 'login_form_bp-resend-activation', 'bp_members_login_resend_activation_email' );
		$GLOBALS['error'] = self::waiting_message(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- wp-login.php prints the global $error, as BuddyPress' handler does.
	}

	/**
	 * What a person whose sign-up is held reads.
	 */
	public static function waiting_message(): string {
		return __( 'Your registration is waiting for the approval of the site owner.', 'sortcapy' );
	}

	/**
	 * Review: users who manage users, as on Users > Pending accounts.
	 *
	 * @param int $object_id Sign-up identifier.
	 */
	public function can_review( int $object_id ): bool {
		return parent::can_review( $object_id ) && current_user_can( 'edit_users' );
	}

	/**
	 * Review: the username, the domain of the e-mail address, the date and
	 * the state. Never the whole e-mail address.
	 *
	 * @param int $object_id Sign-up identifier.
	 */
	public function preview( int $object_id ): ?Preview {
		$signup = self::signup( $object_id );
		if ( null === $signup ) {
			return null;
		}
		$details = sprintf(
			/* translators: 1: e-mail domain, e.g. example.org, 2: registration date. */
			__( 'E-mail domain: %1$s. Signed up on %2$s.', 'sortcapy' ),
			RegistrationsSource::domain( (string) $signup->user_email ),
			wp_date( (string) get_option( 'date_format' ), (int) strtotime( $signup->registered . ' UTC' ) )
		);
		return new Preview(
			CommentsSource::normalize( (string) $signup->user_login ),
			$details,
			'',
			add_query_arg(
				array(
					'page' => 'bp-signups',
					's'    => rawurlencode( (string) $signup->user_login ),
				),
				admin_url( 'users.php' )
			),
			empty( $signup->active ) ? self::state_label( $object_id ) : __( 'Activated', 'sortcapy' )
		);
	}

	/**
	 * Readable SortCapy state of a pending sign-up.
	 *
	 * @param int $signup_id Sign-up identifier.
	 */
	public static function state_label( int $signup_id ): string {
		return match ( self::state_of( $signup_id ) ) {
			RegistrationsSource::STATE_FLAGGED  => __( 'Marked for review', 'sortcapy' ),
			RegistrationsSource::STATE_AWAITING => __( 'Awaiting your approval (no activation e-mail)', 'sortcapy' ),
			RegistrationsSource::STATE_BLOCKED  => __( 'Refused (no activation e-mail)', 'sortcapy' ),
			default                             => __( 'Waiting for activation', 'sortcapy' ),
		};
	}

	/**
	 * Whether SortCapy keeps this sign-up from receiving its activation
	 * e-mail.
	 *
	 * @param int $signup_id Sign-up identifier.
	 */
	public static function is_held( int $signup_id ): bool {
		return in_array( self::state_of( $signup_id ), array( RegistrationsSource::STATE_AWAITING, RegistrationsSource::STATE_BLOCKED ), true );
	}

	/**
	 * SortCapy's state of a sign-up ('' when none).
	 *
	 * @param int $signup_id Sign-up identifier.
	 */
	public static function state_of( int $signup_id ): string {
		$signup = self::signup( $signup_id );
		$meta   = null === $signup ? array() : $signup->meta;
		return is_array( $meta ) && is_string( $meta[ self::STATE ] ?? null ) ? $meta[ self::STATE ] : '';
	}

	/**
	 * Bulk: sign-ups not activated yet; a job only records their label.
	 *
	 * @return array<string, string>
	 */
	public function bulk_statuses(): array {
		return array(
			'pending' => __( 'Not activated yet (label only)', 'sortcapy' ),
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
		$table = self::table();
		if ( '' === $table ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- BuddyPress' table; keyset pagination; bulk_where() is built with prepare().
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT s.signup_id FROM {$table} s WHERE s.signup_id > %d", $after_id ) . $this->bulk_where( $selection ) . $wpdb->prepare( ' ORDER BY s.signup_id ASC LIMIT %d', max( 1, $limit ) ) );
		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Bulk: number of selected sign-ups.
	 *
	 * @param BulkSelection $selection Selection.
	 */
	public function bulk_count( BulkSelection $selection ): int {
		global $wpdb;
		$table = self::table();
		if ( '' === $table ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- BuddyPress' table; bulk_where() is built with prepare().
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} s WHERE 1 = 1" . $this->bulk_where( $selection ) );
	}

	/**
	 * Conditions shared by bulk_ids() and bulk_count().
	 *
	 * @param BulkSelection $selection Selection.
	 */
	private function bulk_where( BulkSelection $selection ): string {
		return ' AND s.active = 0' . $selection->date_sql( 's.registered' ) . $selection->unclassified_sql( $this->id(), $this->object_type(), 's.signup_id' );
	}

	/**
	 * Privacy: the sign-ups with this e-mail address.
	 *
	 * @param string $email    E-mail address.
	 * @param int    $page     Page, from 1.
	 * @param int    $per_page Most identifiers returned.
	 * @return list<int>
	 */
	public function personal_objects( string $email, int $page, int $per_page ): array {
		global $wpdb;
		$table = self::table();
		if ( '' === $table ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- BuddyPress' table, paged privacy request.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT signup_id FROM %i WHERE user_email = %s ORDER BY signup_id ASC LIMIT %d OFFSET %d', $table, $email, max( 1, $per_page ), max( 0, $page - 1 ) * max( 1, $per_page ) ) );
		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * The state sent to the model: the username typed and features of it,
	 * the domain of the e-mail address. Never the e-mail address itself, the
	 * IP address, the password or the profile fields.
	 *
	 * @param string $username Username.
	 * @param string $email    E-mail address (only its domain is sent).
	 * @return array<string, mixed>
	 */
	protected function state( string $username, string $email ): array {
		$username = CommentsSource::normalize( $username );
		$state    = array(
			'type'            => 'account registration',
			'form'            => 'buddypress',
			'site_language'   => str_replace( '_', '-', get_locale() ),
			'site_name'       => CommentsSource::normalize( (string) get_bloginfo( 'name' ) ),
			'username'        => '' === $username ? null : mb_substr( $username, 0, 60 ),
			'username_traits' => '' === $username ? null : RegistrationsSource::traits( $username ),
			'email_domain'    => RegistrationsSource::domain( $email ),
		);
		return array_filter( $state, static fn ( $value ): bool => null !== $value && '' !== $value );
	}

	/**
	 * A sign-up, or null.
	 *
	 * @param int $signup_id Sign-up identifier.
	 */
	public static function signup( int $signup_id ): ?BP_Signup {
		if ( $signup_id <= 0 || ! class_exists( BP_Signup::class ) ) {
			return null;
		}
		$signup = new BP_Signup( $signup_id );
		return empty( $signup->signup_id ) ? null : $signup;
	}

	/**
	 * BuddyPress' signups table ('' without BuddyPress).
	 */
	private static function table(): string {
		if ( ! function_exists( 'buddypress' ) || ! isset( buddypress()->members->table_name_signups ) ) {
			return '';
		}
		return (string) buddypress()->members->table_name_signups;
	}

	/**
	 * Matching key between the pre and post stages (kept in memory only).
	 *
	 * @param string $email E-mail address.
	 */
	public static function correlation( string $email ): string {
		return 'signup:' . hash( 'sha256', strtolower( trim( $email ) ) );
	}
}
