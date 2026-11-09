<?php
/**
 * Fluent Forms Source, against Fluent Forms 6.2.17.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Capabilities;
use SortCapy\Db\MetaMirror;
use SortCapy\Pipeline\Decision;
use SortCapy\Review\Reviewer;
use SortCapy\Sources\Forms\PersonalData;
use SortCapy\Tests\Integration\Support\FakeHttp;
use SortCapy\Tests\Integration\Support\FormsTestCase;

require_once __DIR__ . '/Support/FormsTestCase.php';

/**
 * @covers \SortCapy\Sources\Forms\FluentFormsSource
 * @covers \SortCapy\Sources\Forms\FormSource
 */
final class FormsFluentFormsTest extends FormsTestCase {

	private int $form_id;

	public function set_up(): void {
		parent::set_up();
		if ( ! defined( 'FLUENTFORM_VERSION' ) ) {
			$this->markTestSkipped( 'Fluent Forms is not installed on the test site.' );
		}
		$this->form_id = $this->create_form();
		$this->enable_routing( 'fluentforms' );
	}

	/**
	 * A text field definition.
	 *
	 * @return array<string, mixed>
	 */
	private static function input( string $element, string $name, string $label ): array {
		return array(
			'element'    => $element,
			'attributes' => array(
				'name' => $name,
				'type' => 'textarea' === $element ? null : 'text',
			),
			'settings'   => array(
				'label'            => $label,
				'validation_rules' => array(
					'required' => array(
						'value'   => false,
						'message' => 'Required',
					),
				),
			),
		);
	}

	/**
	 * A form with a notification to the site and a copy to the visitor.
	 */
	private function create_form(): int {
		global $wpdb;
		$fields = array(
			'fields' => array(
				array(
					'element'    => 'input_name',
					'attributes' => array( 'name' => 'names' ),
					'settings'   => array( 'admin_field_label' => 'Name' ),
					'fields'     => array(
						'first_name' => self::input( 'input_text', 'first_name', 'First Name' ),
						'last_name'  => self::input( 'input_text', 'last_name', 'Last Name' ),
					),
				),
				self::input( 'input_email', 'email', 'Email' ),
				self::input( 'input_text', 'subject', 'Subject' ),
				self::input( 'textarea', 'message', 'Your Message' ),
			),
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Test fixture in Fluent Forms' own table.
		$wpdb->insert(
			$wpdb->prefix . 'fluentform_forms',
			array(
				'title'       => 'Contact',
				'status'      => 'published',
				'form_fields' => wp_json_encode( $fields ),
				'has_payment' => 0,
				'type'        => 'form',
				'created_at'  => current_time( 'mysql' ),
				'updated_at'  => current_time( 'mysql' ),
			)
		);
		$form_id = (int) $wpdb->insert_id;

		foreach ( array( array( 'email', '{wp.admin_email}', 'New message: {inputs.subject}' ), array( 'field', '', 'We received your message' ) ) as $notification ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Test fixture in Fluent Forms' own table.
			$wpdb->insert(
				$wpdb->prefix . 'fluentform_form_meta',
				array(
					'form_id'  => $form_id,
					'meta_key' => 'notifications', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Fluent Forms' own table.
					'value'    => wp_json_encode(
						array(
							'name'           => 'Notification',
							'sendTo'         => array(
								'type'    => $notification[0],
								'email'   => $notification[1],
								'field'   => 'email',
								'routing' => array(),
							),
							'fromName'       => 'Test site',
							// The test site's default sender (wordpress@localhost) is not a valid address.
							'fromEmail'      => 'forms@example.org',
							'replyTo'        => '',
							'bcc'            => '',
							'subject'        => $notification[2],
							'message'        => '<p>{all_data}</p>',
							'conditionals'   => array(
								'status'     => false,
								'type'       => 'all',
								'conditions' => array(),
							),
							'enabled'        => true,
							'email_template' => '',
						)
					),
				)
			);
		}
		return $form_id;
	}

	/**
	 * Submits the form the way Fluent Forms' AJAX handler does.
	 *
	 * @return array<string, mixed>
	 */
	private function submit( string $message, string $subject = 'Hello' ): array {
		$service = new \FluentForm\App\Services\Form\SubmissionHandlerService();
		return $service->handleSubmission(
			array(
				'names'   => array(
					'first_name' => 'Jane',
					'last_name'  => 'Doe',
				),
				'email'   => 'jane.doe@example.org',
				'subject' => $subject,
				'message' => $message,
			),
			$this->form_id
		);
	}

	/**
	 * @return array{status: string}
	 */
	private function entry( int $id ): array {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( "SELECT status FROM {$wpdb->prefix}fluentform_submissions WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fluent Forms' own table.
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

	public function test_a_quote_request_is_routed_but_the_visitor_copy_is_not(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'quote', 0.95 ) );

		$result = $this->submit( 'Could you send me a price for 40 chairs?', 'Price' );

		$site = $this->site_mail();
		$this->assertNotNull( $site );
		$this->assertSame( array( self::SALES ), $site['to'] );
		$this->assertSame( '[Quote request] New message: Price', $site['subject'] );
		$visitor = array_values( array_filter( $this->mails(), static fn ( array $mail ): bool => in_array( 'jane.doe@example.org', $mail['to'], true ) ) );
		$this->assertCount( 1, $visitor );
		$this->assertSame( 'We received your message', $visitor[0]['subject'] );

		$id   = (int) $result['insert_id'];
		$rows = $this->rows_of( 'fluentforms' );
		$this->assertCount( 1, $rows );
		$this->assertSame( (string) $id, (string) $rows[0]['object_id'] );
		$this->assertSame( 'fluentform', $rows[0]['object_type'] );
		$this->assertSame( 'quote', $this->container_get( MetaMirror::class )->read( 'fluentform', $id )['label'] );
		$this->assertCount( 1, $this->webhook_jobs() );
	}

	public function test_an_urgent_quote_is_labelled_from_the_stored_answers(): void {
		// Fluent Forms' notifications read the routing back from the decision row.
		$this->enable_urgent( 'fluentforms' );
		$this->http->respond( 200, self::labelled_body( 'quote', 0.95, 0.93 ) );

		$this->submit( 'We need a price for 40 chairs before Friday, it is urgent.', 'Price' );

		$site = $this->site_mail();
		$this->assertNotNull( $site );
		$this->assertSame( array( self::SALES, self::BOSS ), $site['to'] );
		$this->assertSame( '[Urgent] [Quote request] New message: Price', $site['subject'] );
		$this->assertCount( 2, $this->webhook_jobs() );
	}

	public function test_routing_also_works_when_the_mails_are_sent_later(): void {
		// A site may queue e-mail notifications (Fluent Forms' own setting).
		add_filter( 'fluentform/notifying_async_email_notifications', '__return_true', 20 );
		$this->http->respond( 200, FakeHttp::choice_body( 'quote', 0.95 ) );

		$this->submit( 'Could you send me a price for 40 chairs?', 'Price' );
		$this->assertSame( array(), $this->mails(), 'Nothing is sent during the submission.' );

		// Another request: SortCapy keeps nothing in memory from the submission.
		$this->container_get( \SortCapy\Sources\Registry::class )->get( 'fluentforms' )->note_entry();
		$queued = as_get_scheduled_actions(
			array(
				'hook'   => 'fluentform/schedule_feed',
				'status' => \ActionScheduler_Store::STATUS_PENDING,
			)
		);
		$this->assertNotEmpty( $queued );
		foreach ( $queued as $action ) {
			do_action( 'fluentform/schedule_feed', $action->get_args()['queueId'] );
		}
		remove_filter( 'fluentform/notifying_async_email_notifications', '__return_true', 20 );

		$site = $this->site_mail();
		$this->assertNotNull( $site );
		$this->assertSame( array( self::SALES ), $site['to'] );
		$this->assertStringStartsWith( '[Quote request] ', $site['subject'] );
	}

	public function test_a_confident_spam_is_kept_as_spam_without_notification(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.97 ) );

		$result = $this->submit( 'Buy cheap SEO backlinks now!!!' );

		$this->assertSame( array(), $this->mails() );
		$id = (int) $result['insert_id'];
		$this->assertSame( 'spam', $this->entry( $id )['status'] );
		$this->assertSame( 'spam', $this->rows_of( 'fluentforms' )[0]['applied_action'] );
		$this->assertSame( array(), $this->webhook_jobs() );
	}

	public function test_an_outage_still_delivers_the_message(): void {
		$result = $this->submit( 'Could you send me a price for 40 chairs?', 'Price' );

		$site = $this->site_mail();
		$this->assertNotNull( $site );
		$this->assertSame( array( get_option( 'admin_email' ) ), $site['to'] );
		$this->assertSame( 'New message: Price', $site['subject'] );
		$this->assertSame( 'unread', $this->entry( (int) $result['insert_id'] )['status'] );
		$this->assertSame( Decision::ERROR, $this->rows_of( 'fluentforms' )[0]['status'] );
	}

	public function test_personal_fields_are_replaced_before_sending(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'other', 0.9 ) );

		$this->submit( 'Thanks for the great article.', 'Feedback' );

		$this->assertSame(
			array(
				'Name'         => PersonalData::PROVIDED,
				'Email'        => PersonalData::PROVIDED,
				'Subject'      => 'Feedback',
				'Your Message' => 'Thanks for the great article.',
			),
			$this->sent_fields()
		);
	}

	public function test_a_reviewer_can_restore_an_entry_marked_spam(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.97 ) );
		$result = $this->submit( 'Buy cheap SEO backlinks now!!!' );
		$row    = $this->rows_of( 'fluentforms' )[0];

		get_role( 'administrator' )->add_cap( Capabilities::REVIEW );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		$review = $this->container_get( Reviewer::class )->review( (int) $row['id'], Reviewer::CORRECT, 'support', $admin );

		$this->assertIsArray( $review );
		$this->assertSame( 'deliver', $review['applied'] );
		$this->assertSame( 'unread', $this->entry( (int) $result['insert_id'] )['status'] );
	}
}
