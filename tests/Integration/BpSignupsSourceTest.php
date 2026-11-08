<?php
/**
 * BuddyPress registrations Source.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use BP_Signup;
use SortCapy\Capabilities;
use SortCapy\Db\DecisionRepository;
use SortCapy\Pipeline\Decision;
use SortCapy\Sources\Community\SignupsSource;
use SortCapy\Sources\Registrations\RegistrationsSource;
use SortCapy\Sources\Registry;
use SortCapy\Tests\Integration\Support\FakeHttp;
use SortCapy\Tests\Integration\Support\SourceTestCase;
use WP_Error;

require_once __DIR__ . '/Support/SourceTestCase.php';

/**
 * @covers \SortCapy\Sources\Community\SignupsSource
 * @covers \SortCapy\Review\SignupsListTable
 */
final class BpSignupsSourceTest extends SourceTestCase {

	/**
	 * Activation e-mails BuddyPress prepared.
	 */
	private int $activation_emails = 0;

	public function set_up(): void {
		parent::set_up();
		$this->assertTrue( class_exists( BP_Signup::class ), 'BuddyPress is loaded.' );
		update_option( 'users_can_register', 1 );
		$this->enable( 'bp_signups' );
		// BuddyPress' e-mails are posts, which the test suite deletes
		// between test classes; sent through the mocked wp_mail().
		bp_core_install_emails();
		add_filter( 'bp_email_use_wp_mail', '__return_true' );
		// wordpress@localhost, the test site's default sender, is not a valid address.
		add_filter( 'wp_mail_from', static fn (): string => 'community@example.org' );
		add_action(
			'bp_send_email',
			function ( $email, $type ): void {
				if ( 'core-user-registration' === $type ) {
					++$this->activation_emails;
				}
			},
			10,
			2
		);
		reset_phpmailer_instance();
	}

	private function source(): SignupsSource {
		$source = $this->container_get( Registry::class )->get( 'bp_signups' );
		$this->assertInstanceOf( SignupsSource::class, $source );
		return $source;
	}

	/**
	 * Signs up as BuddyPress' registration page does (screens/register.php):
	 * validation, then the pending sign-up and its activation e-mail.
	 *
	 * @return int|WP_Error Sign-up identifier, or the validation errors.
	 */
	private function sign_up( string $login, string $email ) {
		$result = bp_core_validate_user_signup( $login, $email );
		if ( $result['errors']->has_errors() ) {
			return $result['errors'];
		}
		bp_core_signup_user( $login, 'Correct-Horse-9-Battery', $email, array() );
		$found = BP_Signup::get( array( 'user_login' => $login ) );
		$this->assertNotEmpty( $found['signups'] );
		return (int) $found['signups'][0]->signup_id;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function rows( int $signup_id ): array {
		return $this->container_get( DecisionRepository::class )->for_object( 'bp_signup', $signup_id );
	}

	/**
	 * Messages actually sent through wp_mail().
	 */
	private function mails(): int {
		$mailer = tests_retrieve_phpmailer_instance();
		return count( $mailer->mock_sent );
	}

	public function test_a_genuine_sign_up_gets_its_activation_email(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'legit', 0.95 ) );

		$id = $this->sign_up( 'janedoe', 'jane.doe@example.org' );

		$this->assertIsInt( $id );
		$row = $this->rows( $id )[0];
		$this->assertSame( 'bp_signups', $row['source'] );
		$this->assertSame( 'allow', $row['applied_action'] );
		$this->assertSame( 1, $this->activation_emails );
		$this->assertSame( 1, $this->mails() );
		$this->assertSame( '', SignupsSource::state_of( $id ) );
	}

	public function test_the_state_carries_the_username_and_only_the_email_domain(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'legit', 0.95 ) );

		$this->sign_up( 'janedoe', 'jane.doe@example.org' );

		$state = $this->sent_state();
		$this->assertSame( 'account registration', $state['type'] );
		$this->assertSame( 'buddypress', $state['form'] );
		$this->assertSame( 'janedoe', $state['username'] );
		$this->assertSame( 'example.org', $state['email_domain'] );
		$this->assertStringNotContainsString( 'jane.doe@', (string) wp_json_encode( $this->http->sent_body() ) );
	}

	public function test_a_bot_is_refused_next_to_the_email_field(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'bot', 0.97 ) );

		$result = $this->sign_up( 'xkqzvbnmw', 'xkqz@mailinator.example' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertStringContainsString( 'could not be accepted', (string) $result->get_error_message( 'user_email' ) );
		$this->assertSame( array(), BP_Signup::get( array( 'user_login' => 'xkqzvbnmw' ) )['signups'] );
		$this->assertSame( 0, $this->activation_emails );
	}

	public function test_a_suspicious_sign_up_waits_without_activation_email(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'suspicious', 0.92 ) );

		$id = $this->sign_up( 'promo2024', 'promo2024@example.net' );

		$this->assertSame( 'hold', $this->rows( $id )[0]['applied_action'] );
		$this->assertSame( RegistrationsSource::STATE_AWAITING, SignupsSource::state_of( $id ) );
		$this->assertSame( 0, $this->mails(), 'No activation e-mail.' );

		// Asking for it again (login screen, REST route) sends nothing either.
		BP_Signup::resend( array( $id ) );
		$this->assertSame( 0, $this->mails() );

		// The login screen says it waits for approval, without a resend link.
		$error = wp_authenticate( 'promo2024', 'Correct-Horse-9-Battery' );
		$this->assertInstanceOf( WP_Error::class, $error );
		$this->assertStringContainsString( 'waiting for the approval', $error->get_error_message() );
		$this->assertStringNotContainsString( 'bp-resend-activation', $error->get_error_message() );
	}

	public function test_accepting_a_held_sign_up_sends_its_activation_email(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'suspicious', 0.92 ) );
		$id = $this->sign_up( 'promo2024', 'promo2024@example.net' );
		get_role( 'administrator' )->add_cap( Capabilities::REVIEW );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertTrue( $this->source()->can_review( $id ) );
		$this->assertSame( 'allow', $this->source()->apply_review( 'allow', $id ) );

		$this->assertSame( '', SignupsSource::state_of( $id ) );
		$this->assertSame( 1, $this->mails() );
	}

	public function test_an_outage_lets_the_sign_up_go_on_and_marks_it(): void {
		$this->http->fail( 'cURL error 28: timed out' );

		$id = $this->sign_up( 'janedoe', 'jane.doe@example.org' );

		$this->assertSame( Decision::ERROR, $this->rows( $id )[0]['status'] );
		$this->assertSame( 'flag', $this->rows( $id )[0]['applied_action'] );
		$this->assertSame( RegistrationsSource::STATE_FLAGGED, SignupsSource::state_of( $id ) );
		$this->assertSame( 1, $this->mails(), 'The activation e-mail is sent, as without SortCapy.' );
		$this->assertFalse( $this->is_queued( 'bp_signups', $id ), 'Sign-ups are not classified again automatically.' );
	}

	public function test_users_who_create_users_are_trusted(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->sign_up( 'newmember', 'new.member@example.org' );

		$this->assertCount( 0, $this->http->requests );
	}

	public function test_bulk_selects_sign_ups_not_activated(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'legit', 0.95 ) );
		$id = $this->sign_up( 'janedoe', 'jane.doe@example.org' );

		$this->assertSame( array( $id ), $this->source()->bulk_ids( new \SortCapy\Sources\BulkSelection( 'pending', '', '', false ), 0, 10 ) );
		$this->assertSame( array( $id ), $this->source()->personal_objects( 'jane.doe@example.org', 1, 10 ) );
	}
}
