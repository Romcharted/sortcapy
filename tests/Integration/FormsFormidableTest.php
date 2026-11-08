<?php
/**
 * Formidable Forms Source, against Formidable Forms 7.0.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Sources\Forms\FormSource;
use SortCapy\Sources\Forms\PersonalData;
use SortCapy\Sources\Registry;
use SortCapy\Tests\Integration\Support\FakeHttp;
use SortCapy\Tests\Integration\Support\FormsTestCase;

require_once __DIR__ . '/Support/FormsTestCase.php';

/**
 * @covers \SortCapy\Sources\Forms\FormidableSource
 */
final class FormsFormidableTest extends FormsTestCase {

	private const VISITOR = 'jane.doe@example.org';

	private int $form_id;

	/**
	 * Field IDs by key.
	 *
	 * @var array<string, int>
	 */
	private array $fields = array();

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( 'FrmSpamEntriesHelper' ) ) {
			$this->markTestSkipped( 'Formidable Forms 7.0 is not installed on the test site.' );
		}
		$this->form_id = $this->create_form();
		$this->enable_routing( 'formidable' );
	}

	public function tear_down(): void {
		\FrmSpamEntriesHelper::reset_flags();
		parent::tear_down();
	}

	/**
	 * A contact form with a site notification and a copy to the visitor.
	 */
	private function create_form(): int {
		$form_id = (int) \FrmForm::create(
			array(
				'name'        => 'Contact',
				'description' => '',
				'form_key'    => 'contact' . wp_rand(),
				'status'      => 'published',
				'is_template' => 0,
			)
		);
		$this->assertGreaterThan( 0, $form_id );
		foreach ( array(
			'name'    => array( 'name', 'Your name' ),
			'email'   => array( 'email', 'Email' ),
			'subject' => array( 'text', 'Subject' ),
			'message' => array( 'textarea', 'Message' ),
		) as $key => $field ) {
			$this->fields[ $key ] = (int) \FrmField::create(
				array(
					'form_id'     => $form_id,
					'type'        => $field[0],
					'name'        => $field[1],
					'field_key'   => $key . $form_id,
					'field_order' => count( $this->fields ) + 1,
					'required'    => 0,
				)
			);
		}
		$this->email_action( $form_id, '[admin_email]', 'New message from [sitename]' );
		$this->email_action( $form_id, '[' . $this->fields['email'] . ']', 'We received your message' );
		return $form_id;
	}

	/**
	 * An e-mail action, stored as Formidable stores them.
	 *
	 * @param int    $form_id Form.
	 * @param string $to      Raw "To".
	 * @param string $subject Subject.
	 */
	private function email_action( int $form_id, string $to, string $subject ): void {
		wp_insert_post(
			array(
				'post_type'    => 'frm_form_actions',
				'post_excerpt' => 'email',
				'post_status'  => 'publish',
				'menu_order'   => $form_id,
				'post_title'   => 'Email',
				'post_content' => wp_slash(
					(string) wp_json_encode(
						array(
							'email_to'      => $to,
							'from'          => 'Forms <forms@example.org>',
							'email_subject' => $subject,
							'email_message' => '[default-message]',
							'event'         => array( 'create' ),
						)
					)
				),
			)
		);
	}

	/**
	 * Submits the form the way Formidable's front end does.
	 *
	 * @param string $message Message.
	 * @param string $subject Subject.
	 * @return array{errors: array<mixed>, entry_id: int}
	 */
	private function submit( string $message, string $subject = 'Hello' ): array {
		global $frm_vars;
		$frm_vars = array();
		\FrmSpamEntriesHelper::reset_flags();
		$_POST    = array(
			'form_id'    => (string) $this->form_id,
			'frm_action' => 'create',
			'item_key'   => '',
			'item_meta'  => array(
				$this->fields['name']    => 'Jane Doe',
				$this->fields['email']   => self::VISITOR,
				$this->fields['subject'] => $subject,
				$this->fields['message'] => $message,
			),
		);
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The test builds the request.
		\FrmEntriesController::process_entry();
		$created = $frm_vars['created_entries'][ $this->form_id ] ?? array();
		return array(
			'errors'   => is_array( $created['errors'] ?? null ) ? $created['errors'] : array(),
			'entry_id' => (int) ( $created['entry_id'] ?? 0 ),
		);
	}

	/**
	 * Status of an entry (Formidable's is_draft: 0 submitted, 4 spam).
	 */
	private function status( int $entry_id ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Formidable's own table.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT is_draft FROM {$wpdb->prefix}frm_items WHERE id = %d", $entry_id ) );
	}

	/**
	 * @return array{to: list<string>, subject: string, body: string}|null
	 */
	private function site_mail(): ?array {
		foreach ( $this->mails() as $mail ) {
			if ( ! in_array( self::VISITOR, $mail['to'], true ) ) {
				return $mail;
			}
		}
		return null;
	}

	public function test_the_source_is_available_with_its_forms(): void {
		$source = $this->container_get( Registry::class )->get( 'formidable' );
		$this->assertNotNull( $source );
		$this->assertTrue( $this->container_get( Registry::class )->is_available( $source ) );
		$choices = array();
		foreach ( $source->settings_fields() as $field ) {
			if ( FormSource::FORMS === $field->id ) {
				$choices = array_column( $field->choices, 'label', 'value' );
			}
		}
		$this->assertSame( 'Contact', $choices[ (string) $this->form_id ] ?? null );
	}

	public function test_a_quote_request_is_routed_but_the_visitor_copy_is_not(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'quote', 0.95 ) );

		$result = $this->submit( 'Could you send me a price for 40 chairs?', 'Price' );

		$this->assertSame( array(), $result['errors'] );
		$this->assertGreaterThan( 0, $result['entry_id'] );
		$this->assertSame( 0, $this->status( $result['entry_id'] ) );

		$fields = $this->sent_fields();
		$this->assertSame( PersonalData::PROVIDED, $fields['Your name'] );
		$this->assertSame( PersonalData::PROVIDED, $fields['Email'] );
		$this->assertSame( 'Could you send me a price for 40 chairs?', $fields['Message'] );
		$this->assertSame( 'Contact', $this->sent_state()['form'] );

		$site = $this->site_mail();
		$this->assertNotNull( $site, (string) wp_json_encode( $this->mails() ) );
		$this->assertSame( array( self::SALES ), $site['to'] );
		$this->assertStringStartsWith( '[Quote request] ', $site['subject'] );
		$visitor = array_values( array_filter( $this->mails(), static fn ( array $mail ): bool => in_array( self::VISITOR, $mail['to'], true ) ) );
		$this->assertCount( 1, $visitor );
		$this->assertSame( 'We received your message', $visitor[0]['subject'] );

		$rows = $this->rows_of( 'formidable' );
		$this->assertCount( 1, $rows );
		$this->assertSame( (string) $result['entry_id'], (string) $rows[0]['object_id'] );
		$this->assertSame( 'formidable', $rows[0]['object_type'] );
		$this->assertCount( 1, $this->webhook_jobs() );
	}

	public function test_a_kept_spam_goes_to_formidable_spam_without_any_mail_and_a_reviewer_restores_it(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.97 ) );

		$result = $this->submit( 'Grow your audience with our marketing offer, reply YES.' );

		$this->assertSame( array(), $result['errors'], 'The visitor sees the usual success.' );
		$this->assertSame( 4, $this->status( $result['entry_id'] ), 'Formidable\'s spam status.' );
		$this->assertSame( array(), $this->mails() );
		$this->assertSame( 'spam', $this->rows_of( 'formidable' )[0]['applied_action'] );
		$this->assertSame( array(), $this->webhook_jobs() );

		$source = $this->container_get( Registry::class )->get( 'formidable' );
		$this->assertSame( FormSource::DELIVER, $source->apply_review( FormSource::DELIVER, $result['entry_id'] ) );
		$this->assertSame( 0, $this->status( $result['entry_id'] ) );
		$this->assertSame( FormSource::SPAM, $source->apply_review( FormSource::SPAM, $result['entry_id'] ) );
		$this->assertSame( 4, $this->status( $result['entry_id'] ) );
		$this->assertSame( 'Contact', $source->preview( $result['entry_id'] )->title );
	}

	public function test_a_refused_spam_stores_nothing_and_says_nothing_about_spam(): void {
		$this->enable( 'formidable', array( 'options' => array( FormSource::SPAM_MODE => FormSource::REFUSE ) ) );
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.97 ) );

		$result = $this->submit( 'Grow your audience with our marketing offer, reply YES.' );

		$this->assertSame( FormSource::refusal(), $result['errors']['form'] ?? null );
		$this->assertSame( 0, $result['entry_id'] );
		$this->assertSame( array(), $this->mails() );
		$rows = $this->rows_of( 'formidable' );
		$this->assertCount( 1, $rows );
		$this->assertSame( '0', (string) $rows[0]['object_id'] );
	}

	public function test_a_doubtful_spam_and_an_outage_are_delivered(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.84 ) );
		$doubtful = $this->submit( 'Is your website for sale?' );
		$this->assertSame( 0, $this->status( $doubtful['entry_id'] ) );
		$site = $this->site_mail();
		$this->assertNotNull( $site );
		$this->assertStringStartsWith( '[Spam?] ', $site['subject'] );

		reset_phpmailer_instance();
		$this->http->respond( 503, '{"error":"unavailable"}' );
		$outage = $this->submit( 'Hello, I would like to visit your shop.' );
		$this->assertSame( array(), $outage['errors'] );
		$this->assertSame( 0, $this->status( $outage['entry_id'] ) );
		$site = $this->site_mail();
		$this->assertNotNull( $site, 'Delivered during an outage.' );
		$this->assertSame( 'New message from ' . get_bloginfo( 'name' ), $site['subject'] );
	}

	public function test_a_message_formidable_already_flagged_is_not_sent_to_the_model(): void {
		// Formidable's own denylist (enabled by default) catches this one.
		$this->http->respond( 200, FakeHttp::choice_body( 'quote', 0.99 ) );

		$result = $this->submit( 'Buy cheap SEO backlinks now!!!' );

		$this->assertSame( 4, $this->status( $result['entry_id'] ), 'Formidable stored it as spam itself.' );
		$this->assertSame( array(), $this->rows_of( 'formidable' ), 'SortCapy left it alone.' );
		$this->assertSame( array(), $this->mails() );
	}

	public function test_privacy_finds_the_entries_with_an_address(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'other', 0.9 ) );
		$result = $this->submit( 'Just saying hello.' );
		$source = $this->container_get( Registry::class )->get( 'formidable' );
		$this->assertSame( array( $result['entry_id'] ), $source->personal_objects( self::VISITOR, 1, 10 ) );
		$this->assertSame( 1, $source->recent_count( 30 ) );
	}
}
