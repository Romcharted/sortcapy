<?php
/**
 * Registrations Source: WordPress and WooCommerce "My account".
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Capabilities;
use SortCapy\Db\DecisionRepository;
use SortCapy\Db\FeedbackRepository;
use SortCapy\Db\MetaMirror;
use SortCapy\Pipeline\Decision;
use SortCapy\Review\Reviewer;
use SortCapy\Sources\Registrations\RegistrationsSource;
use SortCapy\Sources\Registry;
use SortCapy\Tests\Integration\Support\FakeHttp;
use SortCapy\Tests\Integration\Support\SourceTestCase;
use WP_Error;
use WP_User;

require_once __DIR__ . '/Support/SourceTestCase.php';

/**
 * @covers \SortCapy\Sources\Registrations\RegistrationsSource
 * @covers \SortCapy\Sources\Registrations\AccountGate
 * @covers \SortCapy\Sources\Registrations\UserFeedback
 */
final class RegistrationsSourceTest extends SourceTestCase {

	public function set_up(): void {
		parent::set_up();
		update_option( 'users_can_register', 1 );
		update_option( 'woocommerce_registration_generate_username', 'yes' );
		// bbPress (installed for the community Sources) gives every new account its forum
		// role as well; these tests check WordPress' roles.
		remove_action( 'bbp_user_register', 'bbp_user_add_role_on_register', 10 );
		$this->enable( 'registrations' );
	}

	public function tear_down(): void {
		unset( $_POST['register'], $_POST['user_url'] );
		parent::tear_down();
	}

	private function source(): RegistrationsSource {
		$source = $this->container_get( Registry::class )->get( 'registrations' );
		$this->assertInstanceOf( RegistrationsSource::class, $source );
		return $source;
	}

	/**
	 * Registers through wp-login.php?action=register.
	 *
	 * @return int|WP_Error
	 */
	private function register( string $login, string $email ) {
		return register_new_user( $login, $email );
	}

	/**
	 * Registers through WooCommerce's "My account" form, which runs on
	 * wp_loaded (WC_Form_Handler::process_registration()).
	 *
	 * @return int|WP_Error
	 */
	private function register_my_account( string $email, string $username = '' ) {
		$_POST['register'] = 'Register';
		$result            = null;
		$callback          = static function () use ( &$result, $email, $username ): void {
			$result = wc_create_new_customer( $email, $username );
		};
		add_action( 'wp_loaded', $callback, 1 );
		do_action( 'wp_loaded' );
		remove_action( 'wp_loaded', $callback, 1 );
		unset( $_POST['register'] );
		return $result;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function rows( int $user_id ): array {
		return $this->container_get( DecisionRepository::class )->for_object( 'user', $user_id );
	}

	private function account( int $user_id ): string {
		return (string) get_user_meta( $user_id, RegistrationsSource::ACCOUNT, true );
	}

	private function admin(): int {
		get_role( 'administrator' )->add_cap( Capabilities::REVIEW );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		return $admin;
	}

	public function test_a_genuine_registration_is_accepted(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'legit', 0.95 ) );

		$id = $this->register( 'jane_doe', 'jane.doe@example.org' );

		$this->assertIsInt( $id );
		$this->assertCount( 1, $this->http->requests );
		$row = $this->rows( $id )[0];
		$this->assertSame( 'registrations', $row['source'] );
		$this->assertSame( Decision::AUTO, $row['status'] );
		$this->assertSame( 'allow', $row['applied_action'] );
		$this->assertSame( '', $this->account( $id ) );
		$this->assertSame( array( 'subscriber' ), get_userdata( $id )->roles );
		$this->assertSame( 'legit', $this->container_get( MetaMirror::class )->read( 'user', $id )['label'] );
	}

	public function test_the_request_carries_no_complete_personal_data(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'legit', 0.95 ) );
		$_POST['user_url']      = 'https://www.Jane-Portfolio.example/about';
		$_SERVER['REMOTE_ADDR'] = '198.51.100.23';

		$this->register( 'jane_doe', 'jane.doe@example.org' );

		$body  = (string) $this->http->requests[0]['args']['body'];
		$state = $this->sent_state();
		$this->assertSame(
			array(
				'type'            => 'account registration',
				'form'            => 'wp-login',
				'site_language'   => 'en-US',
				'site_name'       => get_bloginfo( 'name' ),
				'username'        => 'jane_doe',
				'username_traits' => array(
					'length'                => 8,
					'digits'                => 0,
					'symbols'               => 1,
					'longest_consonant_run' => 1,
				),
				'email_domain'    => 'example.org',
				'website_host'    => 'www.jane-portfolio.example',
			),
			$state
		);
		foreach ( array( 'jane.doe@', 'jane.doe', '198.51.100.23', '/about', 'https://' ) as $private ) {
			$this->assertStringNotContainsString( $private, $body );
		}
	}

	public function test_a_bot_is_refused(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'bot', 0.96 ) );

		$result = $this->register( 'xxbot4821', 'qzx@mailinator.com' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'sortcapy_registration_refused', $result->get_error_code() );
		$this->assertStringContainsString( 'contact the site owner', $result->get_error_message() );
		$this->assertFalse( get_user_by( 'email', 'qzx@mailinator.com' ) );
	}

	public function test_a_likely_bot_waits_for_approval_and_cannot_log_in(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'bot', 0.7 ) );

		$id = $this->register( 'mark_t', 'mark@throwaway.example' );

		$this->assertIsInt( $id );
		$this->assertSame( 'hold', $this->rows( $id )[0]['applied_action'], 'Refuse becomes a hold in the suggested band.' );
		$this->assertSame( RegistrationsSource::STATE_AWAITING, $this->account( $id ) );
		wp_set_password( 'a-long-password-123', $id );
		$login = wp_authenticate( 'mark_t', 'a-long-password-123' );
		$this->assertInstanceOf( WP_Error::class, $login );
		$this->assertSame( 'sortcapy_account_awaiting_approval', $login->get_error_code() );
	}

	public function test_approving_from_the_review_lets_the_account_log_in(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'bot', 0.7 ) );
		$id = $this->register( 'mark_t', 'mark@throwaway.example' );
		wp_set_password( 'a-long-password-123', $id );

		$this->admin();
		$outcome = $this->container_get( Reviewer::class )->review( (int) $this->rows( $id )[0]['id'], Reviewer::CORRECT, 'legit', get_current_user_id() );

		$this->assertIsArray( $outcome );
		$this->assertSame( 'allow', $outcome['applied'] );
		$this->assertSame( '', $this->account( $id ) );
		$this->assertInstanceOf( WP_User::class, wp_authenticate( 'mark_t', 'a-long-password-123' ) );
		$feedback = $this->container_get( FeedbackRepository::class )->for_decision( (int) $this->rows( $id )[0]['id'] );
		$this->assertCount( 1, $feedback, 'The review is not also implicit feedback.' );
		$this->assertSame( FeedbackRepository::CORRECTED, $feedback[0]['feedback_type'] );
	}

	public function test_an_outage_accepts_and_marks_the_account_then_the_recheck_holds_it(): void {
		$id = $this->register( 'mark_t', 'mark@mailinator.com' );

		$this->assertIsInt( $id, 'WordPress would have accepted it: an outage never refuses.' );
		$this->assertSame( RegistrationsSource::STATE_FLAGGED, $this->account( $id ) );
		$this->assertSame( Decision::ERROR, $this->rows( $id )[0]['status'] );
		$this->assertTrue( $this->is_queued( 'registrations', $id ) );

		$this->http->respond( 200, FakeHttp::choice_body( 'bot', 0.96 ) );
		$this->run_queue( 'registrations', $id );

		$this->assertSame( RegistrationsSource::STATE_AWAITING, $this->account( $id ), 'The account exists: "refuse" holds it.' );
		$this->assertSame( 'mailinator.com', $this->sent_state( 2 )['email_domain'] );
	}

	public function test_without_a_role(): void {
		$source                  = $this->source();
		$categories              = array_map( static fn ( $category ) => $category->to_array(), $source->default_settings()->categories );
		$categories[1]['action'] = 'no_role';
		$this->enable( 'registrations', array( 'categories' => $categories ) );
		$this->http->respond( 200, FakeHttp::choice_body( 'suspicious', 0.95 ) );

		$id = $this->register( 'mark_t', 'mark@example.net' );

		$this->assertSame( array(), get_userdata( $id )->roles );
		$this->assertSame( RegistrationsSource::STATE_NO_ROLE, $this->account( $id ) );

		$this->admin();
		$this->container_get( Reviewer::class )->review( (int) $this->rows( $id )[0]['id'], Reviewer::CORRECT, 'legit', get_current_user_id() );
		$this->assertSame( array( 'subscriber' ), get_userdata( $id )->roles, 'The role comes back.' );
	}

	public function test_registrations_by_a_user_manager_and_rejected_ones_cost_nothing(): void {
		$this->admin();
		$this->register( 'staff_member', 'staff@example.org' );
		wp_set_current_user( 0 );
		$this->register( 'staff_member', 'other@example.org' );
		$this->register( 'bad name!', 'not-an-email' );

		$this->assertCount( 0, $this->http->requests );
	}

	public function test_users_who_manage_users_are_never_locked_out(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->assertFalse( $this->source()->apply_account( $admin, 'hold' ) );
		$this->assertFalse( $this->source()->apply_account( $admin, 'no_role' ) );
		$this->assertTrue( RegistrationsSource::can_log_in( $admin ) );
	}

	public function test_giving_a_role_is_implicit_feedback(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'bot', 0.4 ) );
		$id = $this->register( 'mark_t', 'mark@example.net' );
		$this->assertSame( RegistrationsSource::STATE_FLAGGED, $this->account( $id ) );

		$this->admin();
		$user = get_userdata( $id );
		$user->set_role( 'subscriber' );
		$this->assertSame( array(), $this->container_get( FeedbackRepository::class )->for_decision( (int) $this->rows( $id )[0]['id'] ), 'Saving the same role says nothing.' );

		$user->set_role( 'contributor' );

		$feedback = $this->container_get( FeedbackRepository::class )->for_decision( (int) $this->rows( $id )[0]['id'] );
		$this->assertCount( 1, $feedback );
		$this->assertSame( 'legit', $feedback[0]['label'] );
		$this->assertSame( 'bot', $feedback[0]['predicted'] );
		$this->assertSame( FeedbackRepository::IMPLICIT_STATUS_CHANGE, $feedback[0]['feedback_type'] );
		$this->assertSame( 0, $this->container_get( MetaMirror::class )->read( 'user', $id )['pending'] );
	}

	public function test_preview_and_capability(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'legit', 0.95 ) );
		$id = $this->register( 'jane_doe', 'jane.doe@example.org' );

		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		get_role( 'editor' )->add_cap( Capabilities::REVIEW );
		wp_set_current_user( $editor );
		$this->assertFalse( $this->source()->can_review( $id ), 'Editors cannot edit users.' );
		get_role( 'editor' )->remove_cap( Capabilities::REVIEW );

		$preview = $this->source()->preview( $id );
		$this->assertNotNull( $preview );
		$this->assertSame( 'jane_doe', $preview->title );
		$this->assertStringContainsString( 'E-mail domain: example.org.', $preview->excerpt );
		$this->assertStringNotContainsString( 'jane.doe@', $preview->excerpt );
		$this->assertSame( 'Active', $preview->state );
	}

	public function test_woocommerce_my_account_registration(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'legit', 0.95 ) );

		$id = $this->register_my_account( 'mike.smith@shop-customer.example' );

		$this->assertIsInt( $id );
		$this->assertSame( array( 'customer' ), get_userdata( $id )->roles );
		$state = $this->sent_state();
		$this->assertSame( 'woocommerce', $state['form'] );
		$this->assertSame( 'shop-customer.example', $state['email_domain'] );
		$this->assertArrayNotHasKey( 'username', $state, 'WooCommerce derived the username from the e-mail address: it is not sent.' );
		$this->assertStringNotContainsString( 'mike', (string) $this->http->requests[0]['args']['body'] );
		$this->assertSame(
			array(
				'form'      => 'woocommerce',
				'send_name' => false,
			),
			get_user_meta( $id, RegistrationsSource::REGISTRATION, true )
		);
	}

	public function test_woocommerce_my_account_refuses_a_bot_and_never_signs_in_a_held_customer(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'bot', 0.96 ) );
		$refused = $this->register_my_account( 'qzx@mailinator.com' );
		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertSame( 'sortcapy_registration_refused', $refused->get_error_code() );
		$this->assertStringNotContainsString( '<strong>', $refused->get_error_message() );

		// The visitor types a username when WooCommerce does not generate one.
		update_option( 'woocommerce_registration_generate_username', 'no' );
		$this->http->respond( 200, FakeHttp::choice_body( 'bot', 0.7 ) );
		$held = $this->register_my_account( 'unsure@example.net', 'unsure_customer' );
		$this->assertIsInt( $held );
		$this->assertSame( 'unsure_customer', $this->sent_state( 1 )['username'], 'A username typed by the visitor is sent.' );
		$this->assertFalse( apply_filters( 'woocommerce_registration_auth_new_customer', true, $held ) );
	}

	public function test_woocommerce_checkout_accounts_are_never_classified(): void {
		$id = wc_create_new_customer( 'buyer@example.org' );

		$this->assertIsInt( $id );
		$this->assertCount( 0, $this->http->requests );
		$this->assertSame( array(), $this->rows( $id ) );
	}
}
