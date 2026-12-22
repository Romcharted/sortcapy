<?php
/**
 * Ninja Forms Source, against Ninja Forms 3.16.0.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Db\DecisionQuery;
use SortCapy\Db\DecisionRepository;
use SortCapy\Db\MetaMirror;
use SortCapy\Pipeline\Decision;
use SortCapy\Sources\Forms\FormSource;
use SortCapy\Sources\Forms\PersonalData;
use SortCapy\Tests\Integration\Support\FakeHttp;
use SortCapy\Tests\Integration\Support\FormsTestCase;

require_once __DIR__ . '/Support/FormsTestCase.php';

/**
 * @covers \SortCapy\Sources\Forms\NinjaFormsSource
 * @covers \SortCapy\Sources\Forms\NinjaFormsAction
 * @covers \SortCapy\Sources\Forms\FormSource
 */
final class FormsNinjaFormsTest extends FormsTestCase {

	/**
	 * One form for the whole class: Ninja Forms keeps the fields of a form ID
	 * in a static cache for the request, and the IDs of rolled back test
	 * rows come back, so a form per test would read an earlier test's fields.
	 */
	private static int $form_id = 0;

	/**
	 * Field identifiers by key.
	 *
	 * @var array<string, int>
	 */
	private static array $fields = array();

	public static function wpSetUpBeforeClass(): void {
		if ( function_exists( 'Ninja_Forms' ) ) {
			self::$form_id = self::create_form();
		}
	}

	public static function wpTearDownAfterClass(): void {
		if ( function_exists( 'Ninja_Forms' ) && self::$form_id > 0 ) {
			Ninja_Forms()->form( self::$form_id )->delete();
			\WPN_Helper::delete_nf_cache( self::$form_id );
		}
	}

	public function set_up(): void {
		parent::set_up();
		if ( ! function_exists( 'Ninja_Forms' ) ) {
			$this->markTestSkipped( 'Ninja Forms is not installed on the test site.' );
		}
		$this->enable_routing( 'ninja_forms' );
	}

	/**
	 * A contact form: Store Submission, an e-mail to the site
	 * ({wp:admin_email}) and a copy to the visitor ({field:email}).
	 */
	private static function create_form(): int {
		$form = Ninja_Forms()->form()->get();
		$form->update_setting( 'title', 'Contact' );
		$form->save();
		$form_id = (int) $form->get_id();

		$order = 0;
		foreach ( array(
			'name'    => array( 'textbox', 'Your name' ),
			'email'   => array( 'email', 'Email' ),
			'subject' => array( 'textbox', 'Subject' ),
			'message' => array( 'textarea', 'Message' ),
		) as $key => $definition ) {
			$field = Ninja_Forms()->form( $form_id )->field()->get();
			$field->update_settings(
				array(
					'key'      => $key,
					'type'     => $definition[0],
					'label'    => $definition[1],
					'order'    => ++$order,
					'required' => 0,
				)
			);
			$field->save();
			self::$fields[ $key ] = (int) $field->get_id();
		}

		$actions = array(
			array(
				'type'   => 'save',
				'label'  => 'Store Submission',
				'active' => 1,
			),
			array(
				'type'                => 'email',
				'label'               => 'Admin Email',
				'active'              => 1,
				'to'                  => '{wp:admin_email}',
				'email_subject'       => 'New message: {field:subject}',
				'email_message'       => 'Message: {field:message}',
				'email_message_plain' => 'Message: {field:message}',
				'email_format'        => 'plain',
				'from_address'        => 'forms@example.org',
				'from_name'           => 'Test site',
				'reply_to'            => '',
				'cc'                  => '',
				'bcc'                 => '',
			),
			array(
				'type'                => 'email',
				'label'               => 'Copy to the visitor',
				'active'              => 1,
				'to'                  => '{field:email}',
				'email_subject'       => 'We received your message',
				'email_message'       => 'Thank you.',
				'email_message_plain' => 'Thank you.',
				'email_format'        => 'plain',
				'from_address'        => 'forms@example.org',
				'from_name'           => 'Test site',
				'reply_to'            => '',
				'cc'                  => '',
				'bcc'                 => '',
			),
		);
		foreach ( $actions as $settings ) {
			$action = Ninja_Forms()->form( $form_id )->action()->get();
			$action->update_settings( $settings );
			$action->save();
		}
		return $form_id;
	}

	/**
	 * Submits the form the way Ninja Forms' front end does
	 * (admin-ajax.php?action=nf_ajax_submit).
	 *
	 * @return array<mixed> Ninja Forms' JSON answer.
	 */
	private function submit( string $message, string $subject = 'Hello' ): array {
		$values = array(
			'name'    => 'Jane Doe',
			'email'   => 'jane.doe@example.org',
			'subject' => $subject,
			'message' => $message,
		);
		$fields = array();
		foreach ( self::$fields as $key => $id ) {
			$fields[ $id ] = array(
				'id'    => $id,
				'value' => $values[ $key ],
			);
		}
		$_POST    = array(
			'action'   => 'nf_ajax_submit',
			'security' => wp_create_nonce( 'ninja_forms_display_nonce' ),
			'formData' => (string) wp_json_encode(
				array(
					'id'       => self::$form_id,
					'fields'   => $fields,
					'settings' => array(),
					'extra'    => array(),
				)
			),
		);
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The test builds the request.
		return $this->ajax( static fn () => ( new \NF_AJAX_Controllers_Submission() )->submit() );
	}

	/**
	 * @return list<int>
	 */
	private function submissions(): array {
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'   => 'nf_sub',
					'post_status' => 'any',
					'numberposts' => -1,
					'fields'      => 'ids',
					'meta_key'    => '_form_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- A handful of test rows.
					'meta_value'  => (string) self::$form_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- A handful of test rows.
				)
			)
		);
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
		$this->enable( 'ninja_forms', array( 'options' => array( FormSource::SPAM_MODE => FormSource::REFUSE ) ) );
	}

	public function test_a_quote_request_is_routed_but_the_visitor_copy_is_not(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'quote', 0.95 ) );

		$answer = $this->submit( 'Could you send me a price for 40 chairs?', 'Price' );

		$this->assertEmpty( $answer['errors'] ?? array(), (string) wp_json_encode( $answer ) );
		$site = $this->site_mail();
		$this->assertNotNull( $site );
		$this->assertSame( array( self::SALES ), $site['to'] );
		$this->assertSame( '[Quote request] New message: Price', $site['subject'] );
		$visitor = array_values( array_filter( $this->mails(), static fn ( array $mail ): bool => in_array( 'jane.doe@example.org', $mail['to'], true ) ) );
		$this->assertCount( 1, $visitor );
		$this->assertSame( 'We received your message', $visitor[0]['subject'] );

		$subs = $this->submissions();
		$this->assertCount( 1, $subs );
		$rows = $this->rows_of( 'ninja_forms' );
		$this->assertCount( 1, $rows );
		$this->assertSame( (string) $subs[0], (string) $rows[0]['object_id'] );
		$this->assertSame( 'quote', $this->container_get( MetaMirror::class )->read( 'post', $subs[0] )['label'] );
		$this->assertCount( 1, $this->webhook_jobs() );
	}

	public function test_a_kept_spam_is_stored_marked_and_sends_no_mail(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.97 ) );

		$answer = $this->submit( 'Buy cheap SEO backlinks now!!!' );

		$this->assertEmpty( $answer['errors'] ?? array(), 'The visitor sees the usual success.' );
		$this->assertSame( array(), $this->mails() );
		$subs = $this->submissions();
		$this->assertCount( 1, $subs );
		$this->assertSame( 'spam', $this->container_get( MetaMirror::class )->read( 'post', $subs[0] )['label'] );
		$this->assertSame( 'spam', $this->rows_of( 'ninja_forms' )[0]['applied_action'] );

		// Ninja Forms has no spam folder: reviewers find it on SortCapy > To review.
		$blocked = $this->container_get( DecisionRepository::class )->search( DecisionQuery::queue( 'ninja_forms', DecisionQuery::BLOCKED ) );
		$this->assertSame( 1, $blocked['total'] );
		$this->assertSame( (string) $subs[0], (string) $blocked['rows'][0]['object_id'] );
	}

	public function test_a_refused_spam_stores_nothing_and_sends_nothing(): void {
		$this->refuse_spam();
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.97 ) );

		$answer = $this->submit( 'Buy cheap SEO backlinks now!!!' );

		$this->assertSame( FormSource::refusal(), $answer['errors']['form']['sortcapy'] ?? null );
		$this->assertSame( array(), $this->submissions() );
		$this->assertSame( array(), $this->mails() );
		$rows = $this->rows_of( 'ninja_forms' );
		$this->assertCount( 1, $rows );
		$this->assertSame( '0', (string) $rows[0]['object_id'] );
	}

	public function test_a_spam_below_the_automatic_threshold_is_delivered_with_a_question_mark(): void {
		$this->refuse_spam();
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.84 ) );

		$this->submit( 'Is your website for sale?' );

		$site = $this->site_mail();
		$this->assertNotNull( $site );
		$this->assertStringStartsWith( '[Spam?] ', $site['subject'] );
		$this->assertCount( 1, $this->submissions() );
	}

	public function test_an_outage_still_delivers_the_message(): void {
		$this->submit( 'Could you send me a price for 40 chairs?', 'Price' );

		$site = $this->site_mail();
		$this->assertNotNull( $site );
		$this->assertSame( array( get_option( 'admin_email' ) ), $site['to'] );
		$this->assertSame( 'New message: Price', $site['subject'] );
		$this->assertSame( Decision::ERROR, $this->rows_of( 'ninja_forms' )[0]['status'] );
	}

	public function test_personal_fields_are_replaced_before_sending(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'other', 0.9 ) );

		$this->submit( 'Thanks for the great article.', 'Feedback' );

		$fields = $this->sent_fields();
		$this->assertSame( PersonalData::PROVIDED, $fields['Your name'] );
		$this->assertSame( PersonalData::PROVIDED, $fields['Email'] );
		$this->assertSame( 'Feedback', $fields['Subject'] );
		$this->assertSame( 'Thanks for the great article.', $fields['Message'] );
	}
}
