<?php
/**
 * Registrations Source.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\Registrations;

use SortCapy\Pipeline\Decision;
use SortCapy\Sources\Applied;
use SortCapy\Sources\BulkSelection;
use SortCapy\Sources\Category;
use SortCapy\Sources\Comments\CommentsSource;
use SortCapy\Sources\Hook;
use SortCapy\Sources\Item;
use SortCapy\Sources\Preview;
use SortCapy\Sources\Source;
use SortCapy\Sources\SourceSettings;
use WP_Error;
use WP_Session_Tokens;
use WP_User;

/**
 * Sorts new accounts as they register, on wp-login.php?action=register and on
 * WooCommerce's "My account" page.
 *
 * - pre:  `registration_errors` (wp-includes/user.php, register_new_user())
 *         and `woocommerce_registration_errors` (wc-user-functions.php,
 *         wc_create_new_customer()). Adding an error refuses the registration.
 *         WooCommerce also creates accounts at checkout through the same
 *         function: only the "My account" form is classified, so that an order
 *         is never refused.
 * - post: `user_register` (wp_insert_user()), for both forms. after_store()
 *         marks the new account, removes its role or holds it.
 *
 * Only what tells a person from a bot is sent: the username the visitor typed
 * (not the one WooCommerce derives from the e-mail address), features of it
 * computed on the site, the domain of the e-mail address and the host of the
 * website, if any. Never the e-mail address, the IP address or the user agent.
 *
 * Rules:
 * - a registration is refused only at or above the automatic threshold;
 *   in the suggested band "refuse" becomes "hold for approval";
 * - below the review threshold, or when Jev cannot be reached, the account is
 *   created and marked: WordPress would have accepted it, and the account is
 *   classified again in the background;
 * - an account is never deleted, and users who can create users are never
 *   held, blocked or left without a role.
 */
class RegistrationsSource extends Source {

	/**
	 * State of the account set by SortCapy: flagged, no_role, awaiting_approval
	 * or blocked. The last two cannot log in (AccountGate).
	 */
	public const ACCOUNT = '_sortcapy_account';

	/**
	 * Roles the account had before SortCapy removed them.
	 */
	public const ROLES_BEFORE = '_sortcapy_roles_before';

	/**
	 * How the account registered: form and whether the username was sent.
	 */
	public const REGISTRATION = '_sortcapy_registration';

	/**
	 * Forms: wp-login.php?action=register, or WooCommerce's "My account".
	 */
	public const FORM_CORE        = 'wp-login';
	public const FORM_WOOCOMMERCE = 'woocommerce';

	public const STATE_FLAGGED  = 'flagged';
	public const STATE_NO_ROLE  = 'no_role';
	public const STATE_AWAITING = 'awaiting_approval';
	public const STATE_BLOCKED  = 'blocked';

	/**
	 * Form of each registration seen at the pre stage during this request,
	 * by correlation key, for after_store().
	 *
	 * @var array<string, array{form: string, send_name: bool}>
	 */
	private array $seen = array();

	/**
	 * Identifier.
	 */
	public function id(): string {
		return 'registrations';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return __( 'Registrations', 'sortcapy' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Sorts new accounts from the WordPress registration form and the WooCommerce "My account" page: bots are refused, suspicious accounts wait for your approval.', 'sortcapy' );
	}

	/**
	 * Source API 1.2: needs after_store().
	 */
	public function min_core_version(): string {
		return '1.2';
	}

	/**
	 * Users.
	 */
	public function object_type(): string {
		return 'user';
	}

	/**
	 * Hooks.
	 *
	 * @return list<Hook>
	 */
	public function hooks(): array {
		return array(
			new Hook( 'registration_errors', Hook::PRE, 20, 3 ),
			new Hook( 'woocommerce_registration_errors', Hook::PRE, 20, 3 ),
			new Hook( 'user_register', Hook::POST, 10, 2 ),
		);
	}

	/**
	 * Actions.
	 *
	 * @return array<string, string>
	 */
	public function outcomes(): array {
		return array(
			'allow'   => __( 'Accept the account', 'sortcapy' ),
			'flag'    => __( 'Accept and mark for review', 'sortcapy' ),
			'no_role' => __( 'Accept without a role', 'sortcapy' ),
			'hold'    => __( 'Hold for manual approval', 'sortcapy' ),
			'block'   => __( 'Refuse the registration', 'sortcapy' ),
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
				new Category( 'legit', __( 'Genuine person', 'sortcapy' ), 'A real person signing up: a plausible name or username, an ordinary e-mail provider or a company domain.', 'allow' ),
				new Category( 'suspicious', __( 'Suspicious', 'sortcapy' ), 'Possibly fake but not clearly automated: random-looking username, throwaway e-mail domain, or a website unrelated to the site.', 'hold' ),
				new Category( 'bot', __( 'Bot or fake account', 'sortcapy' ), 'An automated or fake sign-up: gibberish or keyword-stuffed username, disposable e-mail domain, spam or adult website.', 'block' ),
			)
		);
	}

	/**
	 * Instructions of the Choice question.
	 */
	public function instructions(): string {
		return 'Classify this new account registration on a website: a genuine person, or a bot or fake account.';
	}

	/**
	 * Builds the item.
	 *
	 * @param string       $stage Stage.
	 * @param array<mixed> $args  Hook arguments.
	 */
	public function extract( string $stage, array $args ): ?Item {
		if ( Hook::POST === $stage ) {
			$user = get_userdata( (int) ( $args[0] ?? 0 ) );
			if ( ! $user instanceof WP_User ) {
				return null;
			}
			return new Item( array(), self::correlation( $user->user_email ), (int) $user->ID );
		}

		$errors = $args[0] ?? null;
		$login  = is_string( $args[1] ?? null ) ? $args[1] : '';
		$email  = is_string( $args[2] ?? null ) ? $args[2] : '';
		if ( ! $errors instanceof WP_Error || $errors->has_errors() || '' === $email ) {
			// WordPress already refuses it: no call.
			return null;
		}

		$woocommerce = doing_filter( 'woocommerce_registration_errors' );
		if ( $woocommerce && ! self::is_my_account_form() ) {
			// Checkout and other WooCommerce paths: an order is never refused.
			return null;
		}

		$form        = $woocommerce ? self::FORM_WOOCOMMERCE : self::FORM_CORE;
		$send_name   = ! $woocommerce || 'no' === get_option( 'woocommerce_registration_generate_username' );
		$correlation = self::correlation( $email );
		$context     = array(
			'form'      => $form,
			'send_name' => $send_name,
		);

		$this->seen[ $correlation ] = $context;
		return new Item(
			$this->state( $form, $send_name ? $login : '', $email, self::posted_website() ),
			$correlation,
			0,
			current_user_can( 'create_users' ),
			$context
		);
	}

	/**
	 * Rebuilds the item of a stored account, with the fields sent at
	 * registration.
	 *
	 * @param int $object_id User identifier.
	 */
	public function load( int $object_id ): ?Item {
		$user = get_userdata( $object_id );
		if ( ! $user instanceof WP_User ) {
			return null;
		}
		$registration = get_user_meta( $object_id, self::REGISTRATION, true );
		$registration = is_array( $registration ) ? $registration : array();
		$form         = self::FORM_WOOCOMMERCE === ( $registration['form'] ?? '' ) ? self::FORM_WOOCOMMERCE : self::FORM_CORE;
		$send_name    = false !== ( $registration['send_name'] ?? true );

		return new Item(
			$this->state( $form, $send_name ? $user->user_login : '', $user->user_email, $user->user_url ),
			self::correlation( $user->user_email ),
			$object_id
		);
	}

	/**
	 * Pre stage: the errors, with one more when the registration is refused.
	 *
	 * @param Decision     $decision Decision.
	 * @param Item         $item     Item.
	 * @param array<mixed> $args     Hook arguments.
	 */
	public function apply( Decision $decision, Item $item, array $args ): Applied {
		$errors = $args[0] ?? null;
		$target = $this->target( $decision );
		if ( 'block' === $target && $errors instanceof WP_Error ) {
			$message = __( 'This registration could not be accepted. If you are a person, please contact the site owner.', 'sortcapy' );
			$errors->add( 'sortcapy_registration_refused', self::FORM_WOOCOMMERCE === ( $item->context['form'] ?? '' ) ? $message : '<strong>' . __( 'Error:', 'sortcapy' ) . '</strong> ' . $message );
		}
		return new Applied( $errors, $target );
	}

	/**
	 * Post stage: marks the new account, removes its role or holds it.
	 *
	 * @param Decision    $decision Decision.
	 * @param Item        $target   Post-stage item.
	 * @param string|null $action   Action apply() returned.
	 */
	public function after_store( Decision $decision, Item $target, ?string $action ): void {
		$context = $this->seen[ $target->correlation ] ?? array(
			'form'      => self::FORM_CORE,
			'send_name' => true,
		);
		unset( $this->seen[ $target->correlation ] );
		// What load() needs to send the same fields again.
		update_user_meta( $target->object_id, self::REGISTRATION, $context );
		if ( null !== $action ) {
			$this->apply_account( $target->object_id, $action );
		}
	}

	/**
	 * Asynchronous decision (outage recheck or "Reclassify"): applied only if
	 * the account is still as the fallback left it (accepted, maybe marked).
	 * "Refuse" holds the account: it already exists.
	 *
	 * @param Decision $decision Decision.
	 * @param Item     $item     Item from load().
	 */
	public function apply_later( Decision $decision, Item $item ): ?string {
		$state = (string) get_user_meta( $item->object_id, self::ACCOUNT, true );
		if ( ! in_array( $state, array( '', self::STATE_FLAGGED ), true ) ) {
			return null;
		}
		$target = $this->target( $decision );
		if ( 'block' === $target ) {
			$target = 'hold';
		}
		return $this->apply_account( $item->object_id, $target ) ? $target : null;
	}

	/**
	 * Review: applies the chosen category's action as is ("Refuse" blocks the
	 * account's login; it is never deleted).
	 *
	 * @param string $action    allow, flag, no_role, hold or block.
	 * @param int    $object_id User identifier.
	 */
	public function apply_review( string $action, int $object_id ): ?string {
		return $this->apply_account( $object_id, $action ) ? $action : null;
	}

	/**
	 * Bulk: every existing account. A bulk job only records the label (the
	 * default apply_bulk()): an account that already exists is never locked
	 * out by a job; the owner acts from the Users screen.
	 *
	 * @return array<string, string>
	 */
	public function bulk_statuses(): array {
		return array(
			'all' => __( 'All accounts (label only)', 'sortcapy' ),
		);
	}

	/**
	 * Bulk: selected user identifiers after $after_id.
	 *
	 * @param BulkSelection $selection Selection.
	 * @param int           $after_id  Last identifier handled.
	 * @param int           $limit     Most identifiers returned.
	 * @return list<int>
	 */
	public function bulk_ids( BulkSelection $selection, int $after_id, int $limit ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Keyset pagination; bulk_where() is built with prepare().
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT u.ID FROM {$wpdb->users} u WHERE u.ID > %d", $after_id ) . $this->bulk_where( $selection ) . $wpdb->prepare( ' ORDER BY u.ID ASC LIMIT %d', max( 1, $limit ) ) );
		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Bulk: number of selected accounts.
	 *
	 * @param BulkSelection $selection Selection.
	 */
	public function bulk_count( BulkSelection $selection ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- bulk_where() is built with prepare().
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users} u WHERE 1 = 1" . $this->bulk_where( $selection ) );
	}

	/**
	 * Privacy: the account with this e-mail address.
	 *
	 * @param string $email    E-mail address.
	 * @param int    $page     Page, from 1.
	 * @param int    $per_page Most identifiers returned.
	 * @return list<int>
	 */
	public function personal_objects( string $email, int $page, int $per_page ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- One account at most.
		$user = get_user_by( 'email', $email );
		return 1 === $page && $user instanceof \WP_User ? array( (int) $user->ID ) : array();
	}

	/**
	 * Conditions shared by bulk_ids() and bulk_count().
	 *
	 * @param BulkSelection $selection Selection.
	 */
	private function bulk_where( BulkSelection $selection ): string {
		return $selection->date_sql( 'u.user_registered' ) . $selection->unclassified_sql( $this->id(), 'user', 'u.ID' );
	}

	/**
	 * Review: the reviewer must be allowed to edit this user and change its
	 * role, as on the Users screen.
	 *
	 * @param int $object_id User identifier.
	 */
	public function can_review( int $object_id ): bool {
		return parent::can_review( $object_id ) && current_user_can( 'edit_user', $object_id ) && current_user_can( 'promote_user', $object_id );
	}

	/**
	 * Review: the username, the domain of the e-mail address, the role and the
	 * state of the account. Never the whole e-mail address.
	 *
	 * @param int $object_id User identifier.
	 */
	public function preview( int $object_id ): ?Preview {
		$user = get_userdata( $object_id );
		if ( ! $user instanceof WP_User ) {
			return null;
		}
		$roles = array();
		foreach ( $user->roles as $role ) {
			$roles[] = translate_user_role( (string) ( wp_roles()->role_names[ $role ] ?? $role ) );
		}
		$details = sprintf(
			/* translators: 1: e-mail domain, e.g. example.org, 2: registration date, 3: roles. */
			__( 'E-mail domain: %1$s. Registered on %2$s. Role: %3$s.', 'sortcapy' ),
			self::domain( $user->user_email ),
			wp_date( (string) get_option( 'date_format' ), (int) strtotime( $user->user_registered . ' UTC' ) ),
			array() === $roles ? __( 'none', 'sortcapy' ) : implode( ', ', $roles )
		);

		return new Preview(
			CommentsSource::normalize( $user->user_login ),
			$details,
			'',
			(string) get_edit_user_link( $object_id ),
			self::state_label( (string) get_user_meta( $object_id, self::ACCOUNT, true ) )
		);
	}

	/**
	 * What to do with the account.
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
	 * Applies an action to an existing account. False when nothing could be
	 * done (unknown user, or a user who manages users: never locked out).
	 *
	 * @param int    $user_id User identifier.
	 * @param string $action  allow, flag, no_role, hold or block.
	 */
	public function apply_account( int $user_id, string $action ): bool {
		$user = get_userdata( $user_id );
		if ( ! $user instanceof WP_User || ! isset( $this->outcomes()[ $action ] ) ) {
			return false;
		}
		if ( 'allow' !== $action && 'flag' !== $action && user_can( $user, 'create_users' ) ) {
			return false;
		}

		switch ( $action ) {
			case 'allow':
				delete_user_meta( $user_id, self::ACCOUNT );
				$this->restore_roles( $user );
				break;
			case 'flag':
				update_user_meta( $user_id, self::ACCOUNT, self::STATE_FLAGGED );
				$this->restore_roles( $user );
				break;
			case 'no_role':
				$this->remove_roles( $user );
				update_user_meta( $user_id, self::ACCOUNT, self::STATE_NO_ROLE );
				break;
			default:
				update_user_meta( $user_id, self::ACCOUNT, 'hold' === $action ? self::STATE_AWAITING : self::STATE_BLOCKED );
				// Signed-in sessions end now (a held account cannot log in).
				WP_Session_Tokens::get_instance( $user_id )->destroy_all();
				break;
		}
		return true;
	}

	/**
	 * Whether this account may log in.
	 *
	 * @param int $user_id User identifier.
	 */
	public static function can_log_in( int $user_id ): bool {
		return ! in_array( (string) get_user_meta( $user_id, self::ACCOUNT, true ), array( self::STATE_AWAITING, self::STATE_BLOCKED ), true );
	}

	/**
	 * Readable state of an account.
	 *
	 * @param string $state Value of ACCOUNT.
	 */
	public static function state_label( string $state ): string {
		return match ( $state ) {
			self::STATE_FLAGGED  => __( 'Marked for review', 'sortcapy' ),
			self::STATE_NO_ROLE  => __( 'No role', 'sortcapy' ),
			self::STATE_AWAITING => __( 'Awaiting approval', 'sortcapy' ),
			self::STATE_BLOCKED  => __( 'Blocked', 'sortcapy' ),
			default              => __( 'Active', 'sortcapy' ),
		};
	}

	/**
	 * The state sent to Jev.
	 *
	 * @param string $form     FORM_CORE or FORM_WOOCOMMERCE.
	 * @param string $username Username typed by the visitor ('' to leave it out).
	 * @param string $email    E-mail address (only its domain is sent).
	 * @param string $website  Website, if any (only its host is sent).
	 * @return array<string, mixed>
	 */
	protected function state( string $form, string $username, string $email, string $website ): array {
		$username = CommentsSource::normalize( $username );
		$host     = '' === $website ? null : wp_parse_url( $website, PHP_URL_HOST );

		$state = array(
			'type'            => 'account registration',
			'form'            => $form,
			'site_language'   => str_replace( '_', '-', get_locale() ),
			'site_name'       => CommentsSource::normalize( (string) get_bloginfo( 'name' ) ),
			'username'        => '' === $username ? null : mb_substr( $username, 0, 60 ),
			'username_traits' => '' === $username ? null : self::traits( $username ),
			'email_domain'    => self::domain( $email ),
			'website_host'    => is_string( $host ) && '' !== $host ? strtolower( $host ) : null,
		);
		return array_filter( $state, static fn ( $value ): bool => null !== $value && '' !== $value );
	}

	/**
	 * Features of a username computed on the site.
	 *
	 * @param string $username Username.
	 * @return array{length: int, digits: int, symbols: int, longest_consonant_run: int}
	 */
	public static function traits( string $username ): array {
		$run = 0;
		preg_match_all( '/[bcdfghjklmnpqrstvwxz]+/i', $username, $matches );
		foreach ( $matches[0] as $match ) {
			$run = max( $run, mb_strlen( $match ) );
		}
		return array(
			'length'                => mb_strlen( $username ),
			'digits'                => (int) preg_match_all( '/\d/u', $username ),
			'symbols'               => (int) preg_match_all( '/[^\p{L}\p{N}]/u', $username ),
			'longest_consonant_run' => $run,
		);
	}

	/**
	 * Domain of an e-mail address, lowercase ('' when there is none).
	 *
	 * @param string $email E-mail address.
	 */
	public static function domain( string $email ): string {
		$at = strrpos( $email, '@' );
		return false === $at ? '' : strtolower( trim( substr( $email, $at + 1 ) ) );
	}

	/**
	 * Matching key between the pre and post stages (kept in memory only).
	 *
	 * @param string $email E-mail address.
	 */
	public static function correlation( string $email ): string {
		return 'user:' . hash( 'sha256', strtolower( trim( $email ) ) );
	}

	/**
	 * Whether WooCommerce is processing its "My account" registration form
	 * (WC_Form_Handler::process_registration(), on wp_loaded, after it checked
	 * its nonce).
	 */
	private static function is_my_account_form(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verified the woocommerce-register nonce before applying the filter; only the presence of the field is read.
		return doing_action( 'wp_loaded' ) && isset( $_POST['register'] );
	}

	/**
	 * Website field of the registration form, if a plugin added one.
	 */
	private static function posted_website(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Registration forms carry no nonce (core) or were verified (WooCommerce); the value is sanitised as a URL and only its host is sent.
		return isset( $_POST['user_url'] ) && is_string( $_POST['user_url'] ) ? esc_url_raw( wp_unslash( $_POST['user_url'] ) ) : '';
	}

	/**
	 * Removes the account's roles, remembering them.
	 *
	 * @param WP_User $user User.
	 */
	private function remove_roles( WP_User $user ): void {
		if ( array() !== $user->roles && '' === get_user_meta( $user->ID, self::ROLES_BEFORE, true ) ) {
			update_user_meta( $user->ID, self::ROLES_BEFORE, array_values( $user->roles ) );
		}
		$user->set_role( '' );
	}

	/**
	 * Gives back the roles SortCapy removed (or the default role).
	 *
	 * @param WP_User $user User.
	 */
	private function restore_roles( WP_User $user ): void {
		$before = get_user_meta( $user->ID, self::ROLES_BEFORE, true );
		if ( '' === $before ) {
			return;
		}
		delete_user_meta( $user->ID, self::ROLES_BEFORE );
		if ( array() !== $user->roles ) {
			// A human already gave it a role.
			return;
		}
		$roles = is_array( $before ) && array() !== $before ? $before : array( (string) get_option( 'default_role' ) );
		foreach ( $roles as $role ) {
			if ( is_string( $role ) && null !== get_role( $role ) ) {
				$user->add_role( $role );
			}
		}
	}
}
