<?php
/**
 * WPForms Source, against WPForms Lite 2.0.4.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Pipeline\Decision;
use SortCapy\Sources\Forms\PersonalData;
use SortCapy\Sources\Forms\WpFormsSource;
use SortCapy\Tests\Integration\Support\FakeHttp;
use SortCapy\Tests\Integration\Support\FormsTestCase;

require_once __DIR__ . '/Support/FormsTestCase.php';

/**
 * @covers \SortCapy\Sources\Forms\WpFormsSource
 * @covers \SortCapy\Sources\Forms\FormSource
 */
final class FormsWpFormsTest extends FormsTestCase {

	private int $form_id;

	public function set_up(): void {
		parent::set_up();
		if ( ! function_exists( 'wpforms' ) ) {
			$this->markTestSkipped( 'WPForms is not installed on the test site.' );
		}
		$this->form_id           = $this->create_form();
		$this->process()->errors = array();
		$this->enable_routing( 'wpforms' );
	}

	private function process(): \WPForms_Process {
		$process = wpforms()->obj( 'process' );
		$this->assertInstanceOf( \WPForms_Process::class, $process );
		return $process;
	}

	/**
	 * A contact form with an admin notification (WPForms Lite sends one).
	 */
	private function create_form(): int {
		$id   = self::factory()->post->create(
			array(
				'post_type'   => 'wpforms',
				'post_status' => 'publish',
				'post_title'  => 'Contact',
			)
		);
		$data = array(
			'id'       => $id,
			'field_id' => 4,
			'fields'   => array(
				'1' => array(
					'id'     => '1',
					'type'   => 'name',
					'label'  => 'Name',
					'format' => 'simple',
				),
				'2' => array(
					'id'    => '2',
					'type'  => 'email',
					'label' => 'Email',
				),
				'3' => array(
					'id'    => '3',
					'type'  => 'textarea',
					'label' => 'Comment or Message',
				),
			),
			'settings' => array(
				'form_title'          => 'Contact',
				'antispam'            => '0',
				'antispam_v3'         => '0',
				'notification_enable' => '1',
				'notifications'       => array(
					'1' => array(
						'email'          => '{admin_email}',
						'subject'        => 'New Entry: Contact',
						'sender_name'    => 'Test site',
						'sender_address' => '{admin_email}',
						'message'        => '{all_fields}',
					),
				),
				'confirmations'       => array(
					'1' => array(
						'type'    => 'message',
						'message' => 'Thanks!',
					),
				),
			),
		);
		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => wp_slash( (string) wp_json_encode( $data ) ),
			)
		);
		return $id;
	}

	private function submit( string $message ): void {
		$this->process()->process(
			array(
				'id'     => $this->form_id,
				'fields' => array(
					'1' => 'Jane Doe',
					'2' => 'jane.doe@example.org',
					'3' => $message,
				),
			)
		);
	}

	/**
	 * @return array<string, string>
	 */
	private function errors(): array {
		return $this->process()->errors[ $this->form_id ] ?? array();
	}

	/**
	 * The admin notification among the sent e-mails.
	 *
	 * @return array{to: list<string>, subject: string, body: string}|null
	 */
	private function admin_mail(): ?array {
		foreach ( $this->mails() as $mail ) {
			if ( ! in_array( 'jane.doe@example.org', $mail['to'], true ) ) {
				return $mail;
			}
		}
		return null;
	}

	public function test_a_quote_request_is_routed_but_the_visitor_copy_is_not(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'quote', 0.95 ) );

		$this->submit( 'Could you send me a price for 40 chairs?' );

		$this->assertSame( array(), $this->errors() );
		$admin = $this->admin_mail();
		$this->assertNotNull( $admin );
		$this->assertSame( array( self::SALES ), $admin['to'] );
		$this->assertStringStartsWith( '[Quote request] ', $admin['subject'] );

		$rows = $this->rows_of( 'wpforms' );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'quote', $rows[0]['label'] );
		$this->assertSame( '0', (string) $rows[0]['object_id'] );
		$this->assertCount( 1, $this->webhook_jobs() );
	}

	public function test_an_urgent_quote_is_labelled_and_also_sent_to_the_label_addresses_once(): void {
		$this->enable_urgent( 'wpforms' );
		$this->http->respond( 200, self::labelled_body( 'quote', 0.95, 0.93 ) );

		$this->submit( 'We need a price for 40 chairs before Friday, it is urgent.' );

		// WPForms sends one e-mail per address.
		$site = array_values( array_filter( $this->mails(), static fn ( array $mail ): bool => ! in_array( 'jane.doe@example.org', $mail['to'], true ) ) );
		$this->assertSame( array( self::SALES, self::BOSS ), array_merge( ...array_column( $site, 'to' ) ), 'The sales address, already a recipient, gets the message once.' );
		foreach ( $site as $mail ) {
			$this->assertStringStartsWith( '[Urgent] [Quote request] ', $mail['subject'] );
		}
		$this->assertCount( 2, $this->webhook_jobs() );
	}

	public function test_a_notification_sent_to_the_visitor_is_never_rerouted(): void {
		// WPForms Lite sends the first notification only: make it the visitor's.
		$data = json_decode( (string) get_post_field( 'post_content', $this->form_id ), true );
		$data['settings']['notifications']['1']['email'] = '{field_id="2"}';
		wp_update_post(
			array(
				'ID'           => $this->form_id,
				'post_content' => wp_slash( (string) wp_json_encode( $data ) ),
			)
		);
		$this->http->respond( 200, FakeHttp::choice_body( 'quote', 0.95 ) );

		$this->submit( 'Could you send me a price for 40 chairs?' );

		$mails = $this->mails();
		$this->assertCount( 1, $mails );
		$this->assertSame( array( 'jane.doe@example.org' ), $mails[0]['to'] );
		$this->assertSame( 'New Entry: Contact', $mails[0]['subject'] );
	}

	public function test_a_confident_spam_is_refused_with_a_neutral_message_and_no_mail(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.97 ) );

		$this->submit( 'Buy cheap SEO backlinks now!!!' );

		$this->assertSame( WpFormsSource::refusal(), $this->errors()['header'] ?? null );
		$this->assertStringNotContainsStringIgnoringCase( 'spam', WpFormsSource::refusal() );
		$this->assertStringNotContainsString( 'AI', WpFormsSource::refusal() );
		$this->assertSame( array(), $this->mails() );

		// WPForms stops here: the decision is recorded at once.
		$rows = $this->rows_of( 'wpforms' );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'spam', $rows[0]['applied_action'] );
		$this->assertSame( '0', (string) $rows[0]['object_id'] );
	}

	public function test_a_spam_below_the_automatic_threshold_is_never_refused(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.84 ) );

		$this->submit( 'Is your website for sale? Reply for an offer.' );

		$this->assertSame( array(), $this->errors() );
		$admin = $this->admin_mail();
		$this->assertNotNull( $admin );
		$this->assertStringStartsWith( '[Spam?] ', $admin['subject'] );
		$this->assertSame( Decision::SUGGESTED, $this->rows_of( 'wpforms' )[0]['status'] );
	}

	public function test_an_outage_still_delivers_the_message(): void {
		$this->submit( 'Could you send me a price for 40 chairs?' );

		$this->assertSame( array(), $this->errors() );
		$admin = $this->admin_mail();
		$this->assertNotNull( $admin );
		$this->assertSame( array( get_option( 'admin_email' ) ), $admin['to'] );
		$this->assertSame( 'New Entry: Contact', $admin['subject'] );
		$this->assertSame( Decision::ERROR, $this->rows_of( 'wpforms' )[0]['status'] );
	}

	public function test_personal_fields_are_replaced_before_sending(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'other', 0.9 ) );

		$this->submit( 'Thanks for the great article.' );

		$this->assertSame(
			array(
				'Name'               => PersonalData::PROVIDED,
				'Email'              => PersonalData::PROVIDED,
				'Comment or Message' => 'Thanks for the great article.',
			),
			$this->sent_fields()
		);
	}
}
