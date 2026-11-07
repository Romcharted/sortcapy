<?php
/**
 * Forminator Source, against Forminator 1.58.4.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Capabilities;
use SortCapy\Db\DecisionQuery;
use SortCapy\Db\DecisionRepository;
use SortCapy\Pipeline\Decision;
use SortCapy\Review\Reviewer;
use SortCapy\Sources\Forms\FormSource;
use SortCapy\Sources\Forms\PersonalData;
use SortCapy\Tests\Integration\Support\FakeHttp;
use SortCapy\Tests\Integration\Support\FormsTestCase;

require_once __DIR__ . '/Support/FormsTestCase.php';

/**
 * @covers \SortCapy\Sources\Forms\ForminatorSource
 * @covers \SortCapy\Sources\Forms\FormSource
 */
final class FormsForminatorTest extends FormsTestCase {

	private int $form_id;

	public function set_up(): void {
		parent::set_up();
		if ( ! defined( 'FORMINATOR_VERSION' ) ) {
			$this->markTestSkipped( 'Forminator is not installed on the test site.' );
		}
		$this->form_id = $this->create_form();
		$this->enable_routing( 'forminator' );
		// The test site's default sender (wordpress@localhost) is not a valid address.
		add_filter( 'forminator_custom_form_mail_admin_from_email', static fn (): string => 'forms@example.org' );
	}

	/**
	 * A contact form: Forminator adds its admin notification; a copy goes
	 * to the visitor ({email-1}).
	 */
	private function create_form(): int {
		$field = static fn ( string $id, string $type, string $label ): array => array(
			'wrapper_id' => 'wrapper-' . $id,
			'fields'     => array(
				array(
					'element_id'  => $id,
					'type'        => $type,
					'field_label' => $label,
					'cols'        => '12',
				),
			),
		);
		$id    = \Forminator_API::add_form(
			'Contact',
			array(
				$field( 'name-1', 'name', 'Your name' ),
				$field( 'email-1', 'email', 'Email Address' ),
				$field( 'text-1', 'text', 'Subject' ),
				$field( 'textarea-1', 'textarea', 'Message' ),
			),
			array( 'formName' => 'Contact' )
		);
		$this->assertIsInt( $id );

		$model                = \Forminator_Base_Form_Model::get_model( $id );
		$notifications        = (array) $model->notifications;
		$notifications[]      = array(
			'slug'             => 'notification-visitor',
			'label'            => 'Copy to the visitor',
			'email-recipients' => 'default',
			'recipients'       => '{email-1}',
			'email-subject'    => 'We received your message',
			'email-editor'     => 'Thank you.',
		);
		$model->notifications = $notifications;
		$model->save();
		return $id;
	}

	/**
	 * Submits the form the way Forminator's AJAX handler does.
	 *
	 * @return array<mixed> Forminator's JSON answer.
	 */
	private function submit( string $message, string $subject = 'Hello' ): array {
		// Forminator handles one submission per request: forget the spam
		// verdict and the errors a previous test left in its static state.
		( new \ReflectionProperty( \Forminator_Front_Action::class, 'is_spam' ) )->setValue( null, false );
		\Forminator_CForm_Front_Action::$submit_errors = array();

		$_POST    = array(
			'action'           => 'forminator_submit_form_custom-forms',
			'form_id'          => (string) $this->form_id,
			'page_id'          => '0',
			'render_id'        => '0',
			'forminator_nonce' => wp_create_nonce( 'forminator_submit_form' . $this->form_id ),
			'name-1'           => 'Jane Doe',
			'email-1'          => 'jane.doe@example.org',
			'text-1'           => $subject,
			'textarea-1'       => $message,
		);
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The test builds the request.
		// What the AJAX submission calls (wp_ajax_nopriv_forminator_submit_form_custom-forms).
		return $this->ajax( static fn () => \Forminator_CForm_Front_Action::get_instance()->save_entry() );
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function entries(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Forminator's own table.
		return $wpdb->get_results( $wpdb->prepare( "SELECT entry_id, status, is_spam FROM {$wpdb->prefix}frmt_form_entry WHERE form_id = %d ORDER BY entry_id ASC", $this->form_id ), ARRAY_A );
	}

	/**
	 * @return array{to: list<string>, subject: string, body: string}|null
	 */
	private function site_mail(): ?array {
		foreach ( $this->mails() as $mail ) {
			if ( ! in_array( 'jane.doe@example.org', $mail['to'], true ) ) {
				return $mail;
			}
		}
		return null;
	}

	private function refuse_spam(): void {
		$this->enable( 'forminator', array( 'options' => array( FormSource::SPAM_MODE => FormSource::REFUSE ) ) );
	}

	public function test_a_quote_request_is_routed_but_the_visitor_copy_is_not(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'quote', 0.95 ) );

		$answer = $this->submit( 'Could you send me a price for 40 chairs?', 'Price' );

		$this->assertTrue( $answer['success'] ?? false, (string) wp_json_encode( $answer ) );
		$site = $this->site_mail();
		$this->assertNotNull( $site, (string) wp_json_encode( $this->mails() ) );
		$this->assertSame( array( self::SALES ), $site['to'] );
		$this->assertStringStartsWith( '[Quote request] ', $site['subject'] );
		$visitor = array_values( array_filter( $this->mails(), static fn ( array $mail ): bool => in_array( 'jane.doe@example.org', $mail['to'], true ) ) );
		$this->assertCount( 1, $visitor );
		$this->assertSame( 'We received your message', $visitor[0]['subject'] );

		$entries = $this->entries();
		$rows    = $this->rows_of( 'forminator' );
		$this->assertCount( 1, $rows );
		$this->assertSame( (string) $entries[0]['entry_id'], (string) $rows[0]['object_id'] );
		$this->assertSame( 'forminator', $rows[0]['object_type'] );
		$this->assertCount( 1, $this->webhook_jobs() );
	}

	public function test_a_kept_spam_is_stored_as_spam_without_any_mail(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.97 ) );

		$answer = $this->submit( 'Buy cheap SEO backlinks now!!!' );

		$this->assertTrue( $answer['success'] ?? false, 'The visitor sees the usual success.' );
		$this->assertSame( array(), $this->mails() );
		$entries = $this->entries();
		$this->assertCount( 1, $entries );
		$this->assertSame( 'spam', $entries[0]['status'] );
		$this->assertSame( '1', (string) $entries[0]['is_spam'] );
		$this->assertSame( 'spam', $this->rows_of( 'forminator' )[0]['applied_action'] );
		$this->assertSame( array(), $this->webhook_jobs() );
	}

	public function test_a_refused_spam_stores_nothing_sends_nothing_and_says_nothing_about_spam(): void {
		$this->refuse_spam();
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.97 ) );

		$answer = $this->submit( 'Buy cheap SEO backlinks now!!!' );

		$this->assertFalse( $answer['success'] ?? true );
		$message = (string) ( $answer['data']['message'] ?? '' );
		$this->assertStringContainsString( FormSource::refusal(), $message );
		$this->assertStringNotContainsStringIgnoringCase( 'spam', $message );
		$this->assertSame( array(), $this->entries() );
		$this->assertSame( array(), $this->mails() );
		$rows = $this->rows_of( 'forminator' );
		$this->assertCount( 1, $rows );
		$this->assertSame( '0', (string) $rows[0]['object_id'] );
	}

	public function test_a_spam_below_the_automatic_threshold_is_delivered_with_a_question_mark(): void {
		$this->refuse_spam();
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.84 ) );

		$answer = $this->submit( 'Is your website for sale?' );

		$this->assertTrue( $answer['success'] ?? false );
		$site = $this->site_mail();
		$this->assertNotNull( $site );
		$this->assertStringStartsWith( '[Spam?] ', $site['subject'] );
		$this->assertSame( 'active', $this->entries()[0]['status'] );
	}

	public function test_an_outage_still_delivers_the_message(): void {
		$answer = $this->submit( 'Could you send me a price for 40 chairs?' );

		$this->assertTrue( $answer['success'] ?? false );
		$site = $this->site_mail();
		$this->assertNotNull( $site );
		$this->assertSame( array( get_option( 'admin_email' ) ), $site['to'] );
		$this->assertStringNotContainsString( '[', $site['subject'] );
		$this->assertSame( Decision::ERROR, $this->rows_of( 'forminator' )[0]['status'] );
	}

	public function test_personal_fields_are_replaced_before_sending(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'other', 0.9 ) );

		$this->submit( 'Thanks for the great article.', 'Feedback' );

		$fields = $this->sent_fields();
		$this->assertSame( PersonalData::PROVIDED, $fields['Your name'] );
		$this->assertSame( PersonalData::PROVIDED, $fields['Email Address'] );
		$this->assertSame( 'Feedback', $fields['Subject'] );
		$this->assertSame( 'Thanks for the great article.', $fields['Message'] );
	}

	public function test_a_kept_spam_waits_under_blocked_and_a_reviewer_restores_it(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.97 ) );
		$this->submit( 'Buy cheap SEO backlinks now!!!' );

		$blocked = $this->container_get( DecisionRepository::class )->search( DecisionQuery::queue( 'forminator', DecisionQuery::BLOCKED ) );
		$this->assertSame( 1, $blocked['total'] );
		$row = $blocked['rows'][0];

		get_role( 'administrator' )->add_cap( Capabilities::REVIEW );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		$review = $this->container_get( Reviewer::class )->review( (int) $row['id'], Reviewer::CORRECT, 'support', $admin );

		$this->assertIsArray( $review );
		$this->assertSame( 'deliver', $review['applied'] );
		$this->assertSame( 'active', $this->entries()[0]['status'] );
		$this->assertSame( 0, $this->container_get( DecisionRepository::class )->search( DecisionQuery::queue( 'forminator', DecisionQuery::BLOCKED ) )['total'] );
	}
}
