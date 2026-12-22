<?php
/**
 * Form Sources: category fields, personal data, routing, webhook signature.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Sources;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use InvalidArgumentException;
use SortCapy\Pipeline\Decision;
use SortCapy\Sources\Category;
use SortCapy\Sources\Field;
use SortCapy\Sources\Forms\FormField;
use SortCapy\Sources\Forms\FormSource;
use SortCapy\Sources\Forms\PersonalData;
use SortCapy\Sources\Forms\Routing;
use SortCapy\Sources\Forms\Webhook;
use SortCapy\Sources\Item;
use SortCapy\Sources\SourceSettings;
use SortCapy\Sources\SourceSettingsStore;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * @covers \SortCapy\Sources\Field
 * @covers \SortCapy\Sources\SourceSettings
 * @covers \SortCapy\Sources\Category
 * @covers \SortCapy\Sources\Forms\PersonalData
 * @covers \SortCapy\Sources\Forms\FormField
 * @covers \SortCapy\Sources\Forms\Routing
 * @covers \SortCapy\Sources\Forms\Webhook
 * @covers \SortCapy\Sources\Forms\FormSource
 */
final class FormsTest extends TestCase {

	private string $environment = 'production';

	/**
	 * Stored option values (get_option).
	 *
	 * @var array<string, mixed>
	 */
	private array $options = array();

	public function set_up(): void {
		parent::set_up();
		Functions\stubTranslationFunctions();
		Functions\when( 'is_email' )->alias( static fn ( $email ) => false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : false );
		Functions\when( 'sanitize_email' )->alias( static fn ( $email ) => trim( (string) $email ) );
		Functions\when( 'sanitize_text_field' )->alias( static fn ( $text ) => trim( (string) $text ) );
		Functions\when( 'sanitize_textarea_field' )->alias( static fn ( $text ) => trim( (string) $text ) );
		Functions\when( 'wp_parse_url' )->alias( static fn ( $url, $component = -1 ) => parse_url( (string) $url, $component ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- The stub of wp_parse_url().
		Functions\when( 'esc_url_raw' )->alias( static fn ( $url, $protocols = null ) => in_array( parse_url( (string) $url, PHP_URL_SCHEME ), (array) $protocols, true ) ? (string) $url : '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Test stub.
		Functions\when( 'wp_get_environment_type' )->alias( fn () => $this->environment );
		Functions\when( 'wp_strip_all_tags' )->alias( static fn ( $text ) => strip_tags( (string) $text ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- The stub of wp_strip_all_tags().
		Functions\when( 'number_format_i18n' )->alias( static fn ( $number ) => (string) $number );
		Functions\when( 'get_bloginfo' )->justReturn( 'Capy & Co' );
		Functions\when( 'get_locale' )->justReturn( 'fr_FR' );
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'get_option' )->alias( fn ( $name, $fallback = false ) => $this->options[ $name ] ?? $fallback );
	}

	// Field::EMAIL and Field::URL (Source API 1.4).

	public function test_an_email_field_accepts_a_list_and_normalises_it(): void {
		$field = new Field( 'route_to', Field::EMAIL, 'Send to', '', '' );

		$this->assertSame( '', $field->sanitize( '' ) );
		$this->assertSame( 'sales@example.org, boss@example.org', $field->sanitize( ' sales@example.org ,boss@example.org,, ' ) );
	}

	/**
	 * @return array<string, array{0: mixed}>
	 */
	public static function invalid_emails(): array {
		return array(
			'not an address'    => array( 'sales' ),
			'header injection'  => array( "sales@example.org\nBcc: victim@example.org" ),
			'one bad among two' => array( 'sales@example.org, nope' ),
			'not a string'      => array( array( 'sales@example.org' ) ),
			'too many'          => array( implode( ',', array_map( static fn ( int $i ): string => "a{$i}@example.org", range( 1, 11 ) ) ) ),
		);
	}

	/**
	 * @dataProvider invalid_emails
	 */
	public function test_an_email_field_refuses_invalid_addresses( mixed $value ): void {
		$this->expectException( InvalidArgumentException::class );
		( new Field( 'route_to', Field::EMAIL, 'Send to', '', '' ) )->sanitize( $value );
	}

	public function test_a_url_field_requires_https_on_a_live_site(): void {
		$field = new Field( 'webhook', Field::URL, 'Webhook', '', '' );

		$this->assertSame( '', $field->sanitize( '' ) );
		$this->assertSame( 'https://hooks.example.com/in?x=1', $field->sanitize( 'https://hooks.example.com/in?x=1' ) );

		$this->expectException( InvalidArgumentException::class );
		$field->sanitize( 'http://hooks.example.com/in' );
	}

	public function test_a_url_field_accepts_http_on_a_development_site(): void {
		$this->environment = 'local';
		$field             = new Field( 'webhook', Field::URL, 'Webhook', '', '' );

		$this->assertSame( 'http://localhost:9000/hook', $field->sanitize( 'http://localhost:9000/hook' ) );
	}

	public function test_a_url_field_refuses_other_schemes(): void {
		$this->environment = 'local';
		$this->expectException( InvalidArgumentException::class );
		( new Field( 'webhook', Field::URL, 'Webhook', '', '' ) )->sanitize( 'ftp://example.com/x' );
	}

	// Category fields in SourceSettings.

	public function test_category_fields_are_validated_and_only_declared_ones_kept(): void {
		$fields   = array(
			new Field( 'route_to', Field::EMAIL, 'Send to', '', '' ),
			new Field( 'webhook', Field::URL, 'Webhook', '', '' ),
		);
		$settings = SourceSettings::from_array(
			array(
				'categories' => array(
					array(
						'id'          => 'quote',
						'label'       => 'Quote',
						'description' => 'Asks for a price.',
						'action'      => 'deliver',
						'options'     => array(
							'route_to' => 'sales@example.org',
							'webhook'  => '',
							'unknown'  => 'dropped',
						),
					),
					array(
						'id'          => 'spam',
						'label'       => 'Spam',
						'description' => 'Ads.',
						'action'      => 'spam',
					),
				),
			),
			new SourceSettings( true, 0.85, 0.6, array() ),
			array(
				'deliver' => 'Deliver',
				'spam'    => 'Spam',
			),
			array(),
			$fields
		);

		$this->assertSame( array( 'route_to' => 'sales@example.org' ), $settings->categories[0]->options );
		$this->assertSame( 'sales@example.org', $settings->category( 'quote' )?->option( 'route_to' ) );
		$this->assertSame( '', $settings->category( 'spam' )?->option( 'route_to' ) );
	}

	public function test_an_invalid_category_field_is_refused(): void {
		$this->expectException( InvalidArgumentException::class );
		SourceSettings::from_array(
			array(
				'categories' => array(
					array(
						'id'          => 'a',
						'label'       => 'A',
						'description' => 'A.',
						'action'      => 'deliver',
						'options'     => array( 'route_to' => 'not an address' ),
					),
					array(
						'id'          => 'b',
						'label'       => 'B',
						'description' => 'B.',
						'action'      => 'deliver',
					),
				),
			),
			new SourceSettings( true, 0.85, 0.6, array() ),
			array( 'deliver' => 'Deliver' ),
			array(),
			array( new Field( 'route_to', Field::EMAIL, 'Send to', '', '' ) )
		);
	}

	// PersonalData.

	/**
	 * @return array<string, array{0: FormField, 1: bool}>
	 */
	public static function personal_fields(): array {
		return array(
			'email type'        => array( new FormField( 'contact', '', 'email', 'a@b.c' ), true ),
			'fluent email type' => array( new FormField( 'x', '', 'input_email', 'a@b.c' ), true ),
			'phone type'        => array( new FormField( 'x', '', 'tel', '0600000000' ), true ),
			'name by name'      => array( new FormField( 'your-name', '', 'text', 'Jane' ), true ),
			'name by label'     => array( new FormField( 'field_1', 'Full name', 'text', 'Jane' ), true ),
			'french label'      => array( new FormField( 'field_2', 'Prénom', 'text', 'Jeanne' ), true ),
			'french phone'      => array( new FormField( 'field_3', 'Téléphone portable', 'text', '06' ), true ),
			'address'           => array( new FormField( 'field_4', 'Adresse postale', 'textarea', '1 rue' ), true ),
			'zip code'          => array( new FormField( 'zip', '', 'text', '75001' ), true ),
			'message'           => array( new FormField( 'your-message', '', 'textarea', 'Hello' ), false ),
			'subject'           => array( new FormField( 'your-subject', 'Subject', 'text', 'Hello' ), false ),
			'select'            => array( new FormField( 'field_5', 'Budget', 'select', '1k' ), false ),
		);
	}

	/**
	 * @dataProvider personal_fields
	 */
	public function test_personal_fields_are_recognised( FormField $field, bool $personal ): void {
		$this->assertSame( $personal, ( new PersonalData() )->is_personal( $field, 'cf7' ) );
	}

	public function test_the_personal_lists_are_filterable(): void {
		Filters\expectApplied( 'sortcapy/forms/personal_patterns' )->andReturnUsing( static fn ( array $patterns ): array => array_merge( $patterns, array( '/\bcompany\b/u' ) ) );
		Filters\expectApplied( 'sortcapy/forms/is_personal' )->andReturnUsing( static fn ( bool $personal, FormField $field ): bool => $personal || 'order-ref' === $field->name );

		$data = new PersonalData();
		$this->assertTrue( $data->is_personal( new FormField( 'company', '', 'text', 'Capy' ), 'wpforms' ) );
		$this->assertTrue( $data->is_personal( new FormField( 'order-ref', '', 'text', 'A-12' ), 'wpforms' ) );
		$this->assertFalse( $data->is_personal( new FormField( 'your-message', '', 'textarea', 'Hi' ), 'wpforms' ) );
	}

	public function test_the_state_drops_hidden_fields_and_caps_the_text(): void {
		$state = ( new PersonalData() )->state_fields(
			array(
				new FormField( 'your-email', '', 'email', 'jane@example.org' ),
				new FormField( '_wpcf7_unit_tag', '', 'hidden', 'wpcf7-f10' ),
				new FormField( 'token', '', 'hidden', 'abc' ),
				new FormField( 'consent', '', 'acceptance', '1' ),
				new FormField( 'your-subject', 'Subject', 'text', 'Hello there' ),
				new FormField( 'your-message', 'Message', 'textarea', 'A long message' ),
				new FormField( 'empty', '', 'text', '' ),
			),
			'cf7',
			15
		);

		$this->assertSame(
			array(
				'your-email' => PersonalData::PROVIDED,
				'Subject'    => 'Hello there',
				'Message'    => 'A lo',
			),
			$state
		);
	}

	public function test_submitted_values_become_plain_text(): void {
		$this->assertSame( 'Red, Blue', FormField::text( array( 'Red', array( 'Blue' ), '' ) ) );
		$this->assertSame( 'Tom & Jerry', FormField::text( '<b>Tom</b> &amp; Jerry' ) );
	}

	// Routing.

	public function test_a_subject_never_carries_a_line_break(): void {
		$routing = new Routing( false, '', "[Quote]\r\nBcc: x@example.org" );

		$this->assertSame( '[Quote] Bcc: x@example.org Price', $routing->subject( "Price\n" ) );
		$this->assertSame( 'Price', ( new Routing() )->subject( 'Price' ) );
	}

	public function test_recipients_are_checked_again_when_sending(): void {
		$routing = new Routing( false, 'sales@example.org, nope, boss@example.org' );

		$this->assertSame( array( 'sales@example.org', 'boss@example.org' ), $routing->recipient_list() );
	}

	public function test_label_addresses_are_added_to_the_recipients_once(): void {
		$labels = new Routing( false, '', '', '', 'quote', array( 'urgent' => 0.9 ), 'Boss@example.org, sales@example.org, nope' );

		$this->assertSame( 'sales@example.org, {wp:admin_email}, Boss@example.org', $labels->recipients( 'sales@example.org, {wp:admin_email}' ) );
		$this->assertSame( array( 'boss@example.org', 'sales@example.org' ), $labels->recipients( array( 'boss@example.org' ) ), 'Someone who already receives it gets it once, whatever the case.' );

		$both = new Routing( false, 'sales@example.org', '', '', 'quote', array(), 'SALES@example.org, ceo@example.org' );
		$this->assertSame( array( 'sales@example.org', 'ceo@example.org' ), $both->recipients( array( 'contact@example.org' ) ), 'The category replaces the form\'s addresses, the labels add to them.' );
		$this->assertSame( 'sales@example.org, ceo@example.org', $both->recipients( 'contact@example.org' ) );

		$this->assertSame( 'contact@example.org', ( new Routing() )->recipients( 'contact@example.org' ), 'Nothing to change: the value is kept as it is.' );
		$this->assertSame( array( 'a@example.org' ), ( new Routing() )->recipients( array( 'a@example.org' ) ) );
	}

	// Webhook.

	public function test_the_signature_covers_the_timestamp_and_the_body(): void {
		$signature = Webhook::signature( '1762500000', '{"a":1}', 'secret' );

		$this->assertSame( hash_hmac( 'sha256', '1762500000.{"a":1}', 'secret' ), $signature );
		$this->assertNotSame( $signature, Webhook::signature( '1762500001', '{"a":1}', 'secret' ) );
	}

	public function test_webhook_urls_need_https_outside_development(): void {
		$this->assertTrue( Webhook::is_allowed_url( 'https://hooks.example.com/x' ) );
		$this->assertFalse( Webhook::is_allowed_url( 'http://hooks.example.com/x' ) );
		$this->assertFalse( Webhook::is_allowed_url( 'file:///etc/passwd' ) );

		$this->environment = 'development';
		$this->assertTrue( Webhook::is_allowed_url( 'http://hooks.example.com/x' ) );
	}

	// FormSource policy.

	/**
	 * A form Source with the default categories; quote routed and hooked.
	 */
	private function source( bool $subject_label = true ): FormSource {
		$this->options['sortcapy_sources'] = array(
			'test_forms' => array(
				'enabled'    => true,
				'options'    => array(
					'forms'         => array( 'all' ),
					'subject_label' => $subject_label,
				),
				'categories' => array(
					array(
						'id'          => 'quote',
						'label'       => 'Quote request',
						'description' => 'Asks for a price.',
						'action'      => 'deliver',
						'options'     => array(
							'route_to' => 'sales@example.org',
							'webhook'  => 'https://hooks.example.com/q',
						),
					),
					array(
						'id'          => 'spam',
						'label'       => 'Spam',
						'description' => 'Ads.',
						'action'      => 'spam',
						'options'     => array( 'webhook' => 'https://hooks.example.com/s' ),
					),
				),
				'flags'      => array(
					array(
						'id'          => 'urgent',
						'label'       => 'Urgent',
						'description' => 'The sender says it is urgent.',
						'threshold'   => 0.8,
						'actions'     => array( 'email', 'webhook' ),
						'options'     => array(
							'notify_to' => 'boss@example.org',
							'webhook'   => 'https://hooks.example.com/u',
						),
					),
				),
			),
		);

		return new class( new SourceSettingsStore(), new PersonalData(), new Webhook( new \SortCapy\Settings\Encryptor() ) ) extends FormSource {
			public function id(): string {
				return 'test_forms';
			}
			public function label(): string {
				return 'Test forms';
			}
			public function description(): string {
				return '';
			}
			public function hooks(): array {
				return array();
			}
			protected function list_forms(): array {
				return array( '7' => 'Contact' );
			}
			public function extract( string $stage, array $args ): ?Item {
				return null;
			}
			public function load( int $object_id ): ?Item {
				return null;
			}
			public function apply( Decision $decision, Item $item, array $args ): \SortCapy\Sources\Applied {
				return new \SortCapy\Sources\Applied( null, null );
			}
			public function apply_later( Decision $decision, Item $item ): ?string {
				return null;
			}
		};
	}

	public function test_a_confident_spam_is_blocked_without_webhook(): void {
		$routing = $this->source()->routing( Decision::AUTO, 'spam' );

		$this->assertTrue( $routing->block );
		$this->assertSame( '', $routing->webhook );
	}

	public function test_an_unsure_spam_is_delivered_with_a_question_mark(): void {
		$routing = $this->source()->routing( Decision::SUGGESTED, 'spam' );

		$this->assertFalse( $routing->block );
		$this->assertSame( '[Spam?]', $routing->subject_prefix );
		$this->assertSame( '', $routing->recipients );
	}

	public function test_a_category_is_routed_labelled_and_hooked(): void {
		foreach ( array( Decision::AUTO, Decision::SUGGESTED ) as $status ) {
			$routing = $this->source()->routing( $status, 'quote' );

			$this->assertFalse( $routing->block );
			$this->assertSame( 'sales@example.org', $routing->recipients );
			$this->assertSame( '[Quote request]', $routing->subject_prefix );
			$this->assertSame( 'https://hooks.example.com/q', $routing->webhook );
		}
	}

	public function test_a_low_confidence_entry_goes_to_the_usual_inbox_marked_to_review(): void {
		$routing = $this->source()->routing( Decision::PENDING_REVIEW, 'spam' );

		$this->assertFalse( $routing->block );
		$this->assertSame( '', $routing->recipients );
		$this->assertSame( '[To review]', $routing->subject_prefix );
		$this->assertSame( '', $routing->webhook );
	}

	public function test_an_outage_changes_nothing(): void {
		$routing = $this->source()->routing( Decision::ERROR, null );

		$this->assertEquals( new Routing(), $routing );
	}

	public function test_prefixes_follow_the_setting(): void {
		$this->assertSame( '', $this->source( false )->routing( Decision::AUTO, 'quote' )->subject_prefix );
		$this->assertSame( '', $this->source( false )->routing( Decision::PENDING_REVIEW, 'quote' )->subject_prefix );
	}

	// Labels.

	public function test_a_label_goes_before_the_category_and_adds_its_addresses(): void {
		$routing = $this->source()->routing( Decision::AUTO, 'quote', array( 'urgent' => 0.93 ) );

		$this->assertSame( '[Urgent] [Quote request]', $routing->subject_prefix );
		$this->assertSame( 'sales@example.org', $routing->recipients );
		$this->assertSame( 'boss@example.org', $routing->also_to );
		$this->assertSame( array( 'urgent' => 0.93 ), $routing->flags );

		$review = $this->source()->routing( Decision::PENDING_REVIEW, 'quote', array( 'urgent' => 0.93 ) );
		$this->assertSame( '[Urgent] [To review]', $review->subject_prefix );
		$this->assertSame( 'boss@example.org', $review->also_to, 'An urgent message reaches its person even when the category is unsure.' );
	}

	public function test_labels_never_apply_to_spam_outages_or_unknown_labels(): void {
		$unsure = $this->source()->routing( Decision::SUGGESTED, 'spam', array( 'urgent' => 0.99 ) );
		$this->assertSame( '[Spam?]', $unsure->subject_prefix );
		$this->assertSame( array(), $unsure->flags );
		$this->assertSame( '', $unsure->also_to );

		$this->assertTrue( $this->source()->routing( Decision::AUTO, 'spam', array( 'urgent' => 0.99 ) )->block );
		$this->assertEquals( new Routing(), $this->source()->routing( Decision::ERROR, null, array( 'urgent' => 0.99 ) ) );
		$this->assertSame( array(), $this->source()->routing( Decision::AUTO, 'quote', array( 'gone' => 0.99 ) )->flags );
	}

	public function test_label_names_follow_the_subject_setting_but_not_their_addresses(): void {
		$routing = $this->source( false )->routing( Decision::AUTO, 'quote', array( 'urgent' => 0.93 ) );

		$this->assertSame( '', $routing->subject_prefix );
		$this->assertSame( 'boss@example.org', $routing->also_to );
	}

	public function test_labels_are_read_again_from_stored_answers(): void {
		$source = $this->source();

		$this->assertSame( array( 'urgent' => 0.91 ), $source->stored_flags( '{"category":{"type":"choice","choice":"quote"},"flag_urgent":{"type":"noul","noul":0.91,"confidence":0.82}}' ) );
		$this->assertSame( array(), $source->stored_flags( '{"flag_urgent":{"type":"noul","noul":0.6,"confidence":0.2}}' ), 'Under the threshold of the label.' );
		$this->assertSame( array(), $source->stored_flags( null ), 'Purged answers.' );
		$this->assertSame( array(), $source->stored_flags( 'not json' ) );
	}

	public function test_form_sources_take_labels_with_an_urgent_example(): void {
		$source = $this->source();

		$this->assertSame( array( 'email', 'webhook' ), array_keys( $source->flag_actions() ) );
		$this->assertSame( array( 'notify_to', 'webhook' ), array_map( static fn ( Field $field ): string => $field->id, $source->flag_fields() ) );
		$this->assertSame( array( 'Urgent' ), array_column( $source->flag_examples(), 'label' ) );
		$this->assertArrayHasKey( 'flag_urgent', $source->questions( ( new SourceSettingsStore() )->get( $source ) )->all() );
	}

	public function test_forminator_and_ninja_forms_choose_what_a_spam_becomes(): void {
		Functions\when( 'get_posts' )->justReturn( array() );
		$source = new \SortCapy\Sources\Forms\ForminatorSource( new SourceSettingsStore(), new PersonalData(), new Webhook( new \SortCapy\Settings\Encryptor() ) );

		$mode = $source->settings_fields()[1];

		$this->assertSame( FormSource::SPAM_MODE, $mode->id );
		$this->assertSame( array( FormSource::KEEP, FormSource::REFUSE ), $mode->allowed() );
		$this->assertSame( FormSource::KEEP, $mode->initial, 'Nothing is lost by default.' );
		$this->assertStringNotContainsStringIgnoringCase( 'spam', FormSource::refusal() );
	}

	public function test_ninja_forms_and_forminator_field_types_are_known(): void {
		$data = new PersonalData();

		$this->assertTrue( $data->is_personal( new FormField( 'first', '', 'firstname', 'Jane' ), 'ninja_forms' ) );
		$this->assertTrue( $data->is_personal( new FormField( 'upload-1', '', 'upload', 'cv.pdf' ), 'forminator' ) );
		$this->assertTrue( $data->is_dropped( new FormField( 'spam', 'What is 2+2?', 'spam', '4' ) ) );
		$this->assertTrue( $data->is_dropped( new FormField( 'consent-1', '', 'consent', 'yes' ) ) );
	}

	public function test_a_source_whose_form_plugin_is_missing_lists_no_forms(): void {
		// Contact Form 7 is not loaded in unit tests: listing its forms used
		// to call WPCF7_ContactForm::find() anyway (a fatal error).
		$this->assertFalse( class_exists( 'WPCF7_ContactForm' ) );
		$source = new \SortCapy\Sources\Forms\ContactForm7Source( new SourceSettingsStore(), new PersonalData(), new Webhook( new \SortCapy\Settings\Encryptor() ) );

		$this->assertSame( array( 'all' ), $source->settings_fields()[0]->allowed() );
	}

	public function test_form_sources_declare_their_fields(): void {
		$source = $this->source();

		$this->assertSame( '1.4', $source->min_core_version() );
		$this->assertSame( array( 'route_to', 'webhook' ), array_map( static fn ( Field $field ): string => $field->id, $source->category_fields() ) );
		$this->assertSame( array( Field::EMAIL, Field::URL ), array_map( static fn ( Field $field ): string => $field->type, $source->category_fields() ) );
		$forms = $source->settings_fields()[0];
		$this->assertSame( array( 'all', '7' ), $forms->allowed() );
		$this->assertSame( array( 'deliver', 'spam' ), array_keys( $source->outcomes() ) );
		$this->assertSame(
			array( 'quote', 'support', 'complaint', 'job', 'spam', 'other' ),
			array_map( static fn ( Category $category ): string => $category->id, $source->default_settings()->categories )
		);
		$this->assertSame( 'deliver', $source->default_settings()->category( 'complaint' )?->action );
		$this->assertInstanceOf( Category::class, $source->default_settings()->category( 'spam' ) );
	}
}
