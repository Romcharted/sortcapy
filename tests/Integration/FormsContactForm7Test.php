<?php
/**
 * Contact Form 7 Source, against Contact Form 7 6.2.4.1 and Flamingo 2.6.4.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Capabilities;
use SortCapy\Db\DecisionRepository;
use SortCapy\Pipeline\Decision;
use SortCapy\Review\Reviewer;
use SortCapy\Sources\Forms\PersonalData;
use SortCapy\Sources\Forms\Webhook;
use SortCapy\Tests\Integration\Support\FakeHttp;
use SortCapy\Tests\Integration\Support\FormsTestCase;
use WPCF7_ContactForm;
use WPCF7_Submission;

require_once __DIR__ . '/Support/FormsTestCase.php';

/**
 * @covers \SortCapy\Sources\Forms\ContactForm7Source
 * @covers \SortCapy\Sources\Forms\FormSource
 * @covers \SortCapy\Sources\Forms\Webhook
 */
final class FormsContactForm7Test extends FormsTestCase {

	private WPCF7_ContactForm $form;

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( 'WPCF7_ContactForm' ) ) {
			$this->markTestSkipped( 'Contact Form 7 is not installed on the test site.' );
		}
		$this->form = WPCF7_ContactForm::get_template( array( 'title' => 'Contact us' ) );
		$this->form->save();
		$this->enable_routing( 'cf7' );
	}

	/**
	 * Submits the form like the front end does.
	 *
	 * @return array<string, mixed> CF7's result.
	 */
	private function submit( string $message, string $subject = 'Hello' ): array {
		// One submission per request in CF7: forget the previous one.
		$instance = new \ReflectionProperty( WPCF7_Submission::class, 'instance' );
		$instance->setValue( null, null );

		$_POST = array(
			'_wpcf7'       => (string) $this->form->id(),
			'your-name'    => 'Jane Doe',
			'your-email'   => 'jane.doe@example.org',
			'your-subject' => $subject,
			'your-message' => $message,
		);
		return $this->form->submit();
	}

	public function test_a_quote_request_is_routed_to_the_sales_address(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'quote', 0.95 ) );

		$result = $this->submit( 'Could you send me a price for 40 chairs?', 'Price' );

		$this->assertSame( 'mail_sent', $result['status'] );
		$mails = $this->mails();
		$this->assertCount( 1, $mails );
		$this->assertSame( array( self::SALES ), $mails[0]['to'] );
		$this->assertStringStartsWith( '[Quote request] ', $mails[0]['subject'] );

		$rows = $this->rows_of( 'cf7' );
		$this->assertCount( 1, $rows );
		$this->assertSame( Decision::AUTO, $rows[0]['status'] );
		$this->assertSame( 'quote', $rows[0]['label'] );
		$this->assertSame( 'deliver', $rows[0]['applied_action'] );
		// Without Flamingo storing it, the row is a log (object 0).
		if ( ! class_exists( 'Flamingo_Inbound_Message' ) ) {
			$this->assertSame( '0', (string) $rows[0]['object_id'] );
		}
	}

	public function test_a_confident_spam_is_blocked_and_no_mail_is_sent(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.97 ) );

		$result = $this->submit( 'Buy cheap SEO backlinks now!!!' );

		$this->assertSame( 'spam', $result['status'] );
		$this->assertSame( array(), $this->mails() );
		$rows = $this->rows_of( 'cf7' );
		$this->assertSame( 'spam', $rows[0]['applied_action'] );
		$this->assertSame( array(), $this->webhook_jobs() );
	}

	public function test_a_flamingo_message_keeps_the_spam_with_sortcapy_in_its_log(): void {
		if ( ! class_exists( 'Flamingo_Inbound_Message' ) ) {
			$this->markTestSkipped( 'Flamingo is not installed on the test site.' );
		}
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.97 ) );

		$this->submit( 'Buy cheap SEO backlinks now!!!' );

		$row = $this->rows_of( 'cf7' )[0];
		$id  = (int) $row['object_id'];
		$this->assertGreaterThan( 0, $id );
		$this->assertSame( 'flamingo_inbound', get_post_type( $id ) );
		$message = new \Flamingo_Inbound_Message( $id );
		$this->assertTrue( $message->spam );
		$this->assertContains( 'sortcapy', array_column( (array) $message->spam_log, 'agent' ) );
	}

	public function test_a_suggested_spam_is_delivered_with_a_question_mark(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.7 ) );

		$result = $this->submit( 'Maybe an offer for your website' );

		$this->assertSame( 'mail_sent', $result['status'] );
		$this->assertStringStartsWith( '[Spam?] ', $this->mails()[0]['subject'] );
		$this->assertSame( array( get_option( 'admin_email' ) ), $this->mails()[0]['to'] );
	}

	public function test_an_outage_still_delivers_the_message_and_logs_it(): void {
		// No scripted response: every request fails.
		$result = $this->submit( 'Could you send me a price for 40 chairs?' );

		$this->assertSame( 'mail_sent', $result['status'] );
		$mails = $this->mails();
		$this->assertCount( 1, $mails );
		$this->assertSame( array( get_option( 'admin_email' ) ), $mails[0]['to'] );
		$this->assertStringNotContainsString( '[', $mails[0]['subject'] );
		$this->assertSame( Decision::ERROR, $this->rows_of( 'cf7' )[0]['status'] );
	}

	public function test_personal_fields_are_replaced_before_sending(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'other', 0.9 ) );

		$this->submit( 'Thanks for the great article.', 'Feedback' );

		$fields = $this->sent_fields();
		$this->assertSame( PersonalData::PROVIDED, $fields['your-name'] );
		$this->assertSame( PersonalData::PROVIDED, $fields['your-email'] );
		$this->assertSame( 'Feedback', $fields['your-subject'] );
		$this->assertSame( 'Thanks for the great article.', $fields['your-message'] );
		$body = (string) $this->http->requests[0]['args']['body'];
		$this->assertStringNotContainsString( 'jane.doe@example.org', $body );
		$this->assertStringNotContainsString( 'Jane Doe', $body );
		$this->assertStringNotContainsString( '203.0.113.7', $body );
	}

	public function test_the_webhook_is_queued_then_signed(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'quote', 0.95 ) );
		$this->submit( 'Could you send me a price for 40 chairs?' );

		$jobs = $this->webhook_jobs();
		$this->assertCount( 1, $jobs );
		$this->assertSame( self::HOOK_URL, $jobs[0]['url'] );
		$this->assertSame( 'quote', $jobs[0]['payload']['category']['id'] );
		$this->assertSame( (string) $this->form->id(), $jobs[0]['payload']['form']['id'] );
		// Decisions only: nothing the visitor typed waits in the queue.
		$this->assertStringNotContainsString( 'chairs', (string) wp_json_encode( $jobs[0] ) );

		$this->http->respond( 200, '{}' );
		do_action( Webhook::HOOK, $jobs[0] );

		$request = end( $this->http->requests );
		$this->assertSame( self::HOOK_URL, $request['url'] );
		$headers = $request['args']['headers'];
		$secret  = $this->container_get( Webhook::class )->secret();
		$this->assertSame( 'sha256=' . Webhook::signature( $headers['X-SortCapy-Timestamp'], (string) $request['args']['body'], $secret ), $headers['X-SortCapy-Signature'] );
		$this->assertTrue( $request['args']['reject_unsafe_urls'] );
		$this->assertSame( 0, $request['args']['redirection'] );
	}

	public function test_an_urgent_quote_is_labelled_and_also_sent_to_the_label_addresses_once(): void {
		$this->enable_urgent( 'cf7' );
		$this->http->respond( 200, self::labelled_body( 'quote', 0.95, 0.93 ) );

		$result = $this->submit( 'We need a price for 40 chairs before Friday, it is urgent.', 'Price' );

		$this->assertSame( 'mail_sent', $result['status'] );
		$mails = $this->mails();
		$this->assertCount( 1, $mails );
		$this->assertSame( array( self::SALES, self::BOSS ), $mails[0]['to'], 'The sales address, already a recipient, gets the message once.' );
		$this->assertStringStartsWith( '[Urgent] [Quote request] ', $mails[0]['subject'] );
		$this->assertArrayHasKey( 'flag_urgent', $this->http->sent_body()['questions'] );

		$jobs = $this->webhook_jobs();
		$this->assertCount( 2, $jobs );
		$label = array_values( array_filter( $jobs, static fn ( array $job ): bool => Webhook::FORM_FLAG_EVENT === $job['payload']['event'] ) );
		$this->assertCount( 1, $label );
		$this->assertSame( self::HOOK_URL . '/urgent', $label[0]['url'] );
		$this->assertSame( 'urgent', $label[0]['payload']['label']['id'] );
		$this->assertStringNotContainsString( 'chairs', (string) wp_json_encode( $label[0] ) );
	}

	public function test_a_label_under_its_threshold_or_on_a_spam_does_nothing(): void {
		$this->enable_urgent( 'cf7' );
		$this->http->respond( 200, self::labelled_body( 'quote', 0.95, 0.4 ) );
		$this->submit( 'Could you send me a price for 40 chairs?', 'Price' );

		$this->assertSame( array( self::SALES ), $this->mails()[0]['to'] );
		$this->assertStringStartsWith( '[Quote request] ', $this->mails()[0]['subject'] );
		$this->assertCount( 1, $this->webhook_jobs() );

		reset_phpmailer_instance();
		$this->http->respond( 200, self::labelled_body( 'spam', 0.6, 0.99 ) );
		$this->submit( 'URGENT!!! Your account is suspended, click here.' );
		$this->assertStringStartsWith( '[Spam?] ', $this->mails()[0]['subject'] );
		$this->assertSame( array( get_option( 'admin_email' ) ), $this->mails()[0]['to'] );
	}

	public function test_a_form_that_is_not_watched_is_left_alone(): void {
		$other = WPCF7_ContactForm::get_template( array( 'title' => 'Newsletter' ) );
		$other->save();
		$this->enable( 'cf7', array( 'options' => array( 'forms' => array( (string) $other->id() ) ) ) );

		$result = $this->submit( 'Could you send me a price for 40 chairs?' );

		$this->assertSame( 'mail_sent', $result['status'] );
		$this->assertSame( array(), $this->http->requests );
		$this->assertSame( array(), $this->rows_of( 'cf7' ) );
	}

	public function test_a_reviewer_can_move_a_flamingo_message_out_of_spam(): void {
		if ( ! class_exists( 'Flamingo_Inbound_Message' ) ) {
			$this->markTestSkipped( 'Flamingo is not installed on the test site.' );
		}
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.97 ) );
		$this->submit( 'Buy cheap SEO backlinks now!!!' );
		$row = $this->rows_of( 'cf7' )[0];

		get_role( 'administrator' )->add_cap( Capabilities::REVIEW );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		$result = $this->container_get( Reviewer::class )->review( (int) $row['id'], Reviewer::CORRECT, 'other', $admin );

		$this->assertIsArray( $result );
		$this->assertSame( 'deliver', $result['applied'] );
		$this->assertFalse( ( new \Flamingo_Inbound_Message( (int) $row['object_id'] ) )->spam );
		$this->assertNotNull( $this->container_get( DecisionRepository::class )->find( (int) $row['id'] )['reviewed_at'] ?? null );
	}
}
