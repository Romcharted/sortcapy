<?php
/**
 * What the form Sources share.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\Forms;

use SortCapy\Pipeline\Decision;
use SortCapy\Sources\Category;
use SortCapy\Sources\Field;
use SortCapy\Sources\Images\ImagePreparer;
use SortCapy\Sources\Item;
use SortCapy\Sources\Preview;
use SortCapy\Sources\Source;
use SortCapy\Sources\SourceSettings;
use SortCapy\Sources\SourceSettingsStore;

/**
 * A form Source sorts the messages sent through one form plugin and routes
 * them (Source API 1.4). Losing a genuine message costs more than letting a
 * spam through, so the rules lean towards delivery:
 *
 * | Decision        | Spam category                 | Other category                                    |
 * | --------------- | ----------------------------- | ------------------------------------------------- |
 * | auto (≥ 0.85)   | blocked, no notification      | sent to its addresses, "[Category]", webhook       |
 * | suggested       | delivered, "[Spam?]"          | sent to its addresses, "[Category]", webhook       |
 * | pending_review  | delivered, "[To review]"      | delivered, "[To review]"                           |
 * | error (outage)  | delivered unchanged, logged   | delivered unchanged, logged                        |
 *
 * - Only the notification meant for the site is rerouted: never the copy
 *   sent to the visitor (CF7 "Mail (2)", a WPForms or Fluent Forms
 *   notification sent to an address the visitor typed).
 * - Subject prefixes follow the "Add the category to the e-mail subject"
 *   setting.
 * - The webhook is called after delivery, outside the visitor's request.
 * - Sent to the model: the form title, the site's name and language, and the
 *   fields, personal ones replaced by "[provided]" (PersonalData).
 */
abstract class FormSource extends Source {

	/**
	 * Default characters of all field values together (about 1,000 tokens).
	 */
	public const TEXT_MAX = 4000;

	public const FORMS         = 'forms';
	public const ALL_FORMS     = 'all';
	public const SUBJECT_LABEL = 'subject_label';
	public const ROUTE_TO      = 'route_to';
	public const WEBHOOK       = 'webhook';

	/**
	 * Label actions and fields (Source API 1.8, lot 17).
	 */
	public const FLAG_EMAIL     = 'email';
	public const FLAG_WEBHOOK   = 'webhook';
	public const FLAG_NOTIFY_TO = 'notify_to';

	public const DELIVER = 'deliver';
	public const SPAM    = 'spam';

	/**
	 * Setting of the Sources whose plugin has no reliable spam folder
	 * (Forminator, Ninja Forms): what a confident spam becomes.
	 */
	public const SPAM_MODE = 'spam_mode';
	public const KEEP      = 'keep';
	public const REFUSE    = 'refuse';

	/**
	 * Routing of the entries submitted during this request, by form.
	 *
	 * @var array<string, Routing>
	 */
	private array $current = array();

	/**
	 * Builds the Source.
	 *
	 * @param SourceSettingsStore $settings Source settings.
	 * @param PersonalData        $personal Personal fields.
	 * @param Webhook             $webhook  Webhook queue.
	 */
	public function __construct(
		protected SourceSettingsStore $settings,
		protected PersonalData $personal,
		protected Webhook $webhook,
	) {
	}

	/**
	 * The forms of the plugin: identifier => title.
	 *
	 * @return array<int|string, string>
	 */
	abstract protected function list_forms(): array;

	/**
	 * Needs category fields, logged entries and boot() (Source API 1.4).
	 */
	public function min_core_version(): string {
		return '1.4';
	}

	/**
	 * Actions.
	 *
	 * @return array<string, string>
	 */
	public function outcomes(): array {
		return array(
			self::DELIVER => __( 'Deliver', 'sortcapy' ),
			self::SPAM    => __( 'Block as spam', 'sortcapy' ),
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
				new Category( 'quote', __( 'Quote request', 'sortcapy' ), 'The sender asks for a price, a quote, an estimate or wants to buy or order something.', self::DELIVER ),
				new Category( 'support', __( 'Support', 'sortcapy' ), 'The sender is a customer or user who needs help: a problem, a bug, a question about an order, a delivery, an account or how something works.', self::DELIVER ),
				new Category( 'complaint', __( 'Complaint', 'sortcapy' ), 'The sender is unhappy and complains about a product, a service, an order, a delivery or a person, or asks for a refund or compensation.', self::DELIVER ),
				new Category( 'job', __( 'Job application', 'sortcapy' ), 'The sender applies for a job or an internship, or offers to work for the company.', self::DELIVER ),
				new Category( 'spam', __( 'Spam', 'sortcapy' ), 'Unsolicited advertising, SEO, marketing or link offers, scams, phishing, crypto, adult content, gibberish or automatically generated text.', self::SPAM ),
				new Category( 'other', __( 'Other', 'sortcapy' ), 'Any other genuine message: a general question, feedback, a partnership or press request, or a message that fits no other category.', self::DELIVER ),
			)
		);
	}

	/**
	 * Instructions of the Choice question.
	 */
	public function instructions(): string {
		return 'Classify this message sent through a contact form on a website.';
	}

	/**
	 * Watched forms, subject label and text length.
	 *
	 * @return list<Field>
	 */
	public function settings_fields(): array {
		$choices = array(
			array(
				'value' => self::ALL_FORMS,
				'label' => __( 'All forms', 'sortcapy' ),
			),
		);
		foreach ( $this->forms() as $id => $title ) {
			$choices[] = array(
				'value' => (string) $id,
				'label' => '' === $title ? sprintf( /* translators: %s: form identifier. */ __( 'Form #%s', 'sortcapy' ), $id ) : $title,
			);
		}

		return array(
			new Field(
				self::FORMS,
				Field::MULTISELECT,
				__( 'Forms', 'sortcapy' ),
				__( 'Messages of these forms are sorted; the others are left alone.', 'sortcapy' ),
				array( self::ALL_FORMS ),
				$choices
			),
			new Field(
				self::SUBJECT_LABEL,
				Field::TOGGLE,
				__( 'Add the category to the e-mail subject', 'sortcapy' ),
				__( 'The notification subject starts with the category, for example "[Quote request]", or "[To review]" when the model is unsure.', 'sortcapy' ),
				true
			),
			Field::text_length( self::TEXT_MAX ),
		);
	}

	/**
	 * Routing address and webhook of each category.
	 *
	 * @return list<Field>
	 */
	public function category_fields(): array {
		return array(
			new Field(
				self::ROUTE_TO,
				Field::EMAIL,
				__( 'Send to', 'sortcapy' ),
				__( 'Addresses that receive the notification instead of the form\'s own, separated by commas. Leave empty to keep the form\'s.', 'sortcapy' ),
				''
			),
			new Field(
				self::WEBHOOK,
				Field::URL,
				__( 'Webhook', 'sortcapy' ),
				__( 'An https:// address called after the message is delivered, with the category and the entry number (never the message itself), signed with the site\'s webhook secret.', 'sortcapy' ),
				''
			),
		);
	}

	/**
	 * Source API 1.8, for form messages (lot 17): a label adds its name to
	 * the notification subject and can add its addresses to the
	 * notification's recipients, or call a webhook.
	 *
	 * @return array<string, string>
	 */
	public function flag_actions(): array {
		return array(
			self::FLAG_EMAIL   => __( 'Also send the notification to its addresses', 'sortcapy' ),
			self::FLAG_WEBHOOK => __( 'Call the webhook', 'sortcapy' ),
		);
	}

	/**
	 * The addresses and the webhook of each label.
	 *
	 * @return list<Field>
	 */
	public function flag_fields(): array {
		return array(
			new Field( self::FLAG_NOTIFY_TO, Field::EMAIL, __( 'Send to', 'sortcapy' ), __( 'Addresses added to the recipients of the notification, separated by commas. Someone who already receives it gets it once.', 'sortcapy' ), '' ),
			new Field( self::FLAG_WEBHOOK, Field::URL, __( 'Webhook', 'sortcapy' ), __( 'An https:// address called with the form, the entry number and the label (never the message itself), signed with the site\'s webhook secret.', 'sortcapy' ), '' ),
		);
	}

	/**
	 * Labels to add in one click.
	 *
	 * @return list<array{label: string, description: string}>
	 */
	public function flag_examples(): array {
		return array(
			array(
				'label'       => __( 'Urgent', 'sortcapy' ),
				'description' => 'The sender says the matter is urgent or time-sensitive: a deadline, an outage, an emergency, or a reply needed today.',
			),
		);
	}

	/**
	 * The routing of a decision, with its labels.
	 *
	 * @param Decision $decision Decision.
	 */
	public function routing_of( Decision $decision ): Routing {
		$flags = null === $decision->result ? array() : $this->flags( $decision->result, $this->settings->get( $this ) );
		return $this->routing( $decision->status, $decision->label, $flags );
	}

	/**
	 * The labels set according to stored answers (the `answers` column of a
	 * decision row, JSON): label id => probability, for those at or above
	 * their threshold. Empty when the answers were purged.
	 *
	 * @param mixed $answers Stored answers.
	 * @return array<string, float>
	 */
	public function stored_flags( mixed $answers ): array {
		$decoded = is_string( $answers ) ? json_decode( $answers, true ) : null;
		if ( ! is_array( $decoded ) ) {
			return array();
		}
		$set = array();
		foreach ( $this->settings->get( $this )->flags as $flag ) {
			$answer = $decoded[ $flag->question_id() ] ?? null;
			$yes    = is_array( $answer ) && 'noul' === ( $answer['type'] ?? null ) && is_numeric( $answer['noul'] ?? null ) ? (float) $answer['noul'] : null;
			if ( null !== $yes && $yes >= $flag->threshold ) {
				$set[ $flag->id ] = round( $yes, 4 );
			}
		}
		return $set;
	}

	/**
	 * What happens to an entry the model classified.
	 *
	 * Labels (lot 17) apply to a delivered message only, never to a message
	 * of the spam category ("URGENT" is a classic of scams): their names go
	 * before the subject prefix, their addresses are added to the
	 * recipients.
	 *
	 * @param string               $status Decision status.
	 * @param string|null          $label  Category chosen, null when none.
	 * @param array<string, float> $flags  Labels set: label id => probability.
	 */
	public function routing( string $status, ?string $label, array $flags = array() ): Routing {
		$settings = $this->settings->get( $this );
		$prefixed = $settings->option_bool( self::SUBJECT_LABEL );

		$category = null === $label ? null : $settings->category( $label );
		$is_spam  = null !== $category && self::SPAM === $category->action;
		$names    = array();
		$also_to  = array();
		$set      = array();
		if ( ! $is_spam && in_array( $status, array( Decision::AUTO, Decision::SUGGESTED, Decision::PENDING_REVIEW ), true ) ) {
			foreach ( $flags as $id => $probability ) {
				$flag = $settings->flag( (string) $id );
				if ( null === $flag ) {
					continue;
				}
				$set[ $flag->id ] = $probability;
				/* translators: %s: label name, e.g. Urgent. */
				$names[] = sprintf( __( '[%s]', 'sortcapy' ), $flag->label );
				if ( $flag->has_action( self::FLAG_EMAIL ) && '' !== $flag->option( self::FLAG_NOTIFY_TO ) ) {
					$also_to[] = $flag->option( self::FLAG_NOTIFY_TO );
				}
			}
		}
		$labels = $prefixed ? $names : array();
		$extra  = implode( ',', $also_to );

		if ( Decision::PENDING_REVIEW === $status ) {
			return new Routing( false, '', implode( ' ', array_merge( $labels, $prefixed ? array( __( '[To review]', 'sortcapy' ) ) : array() ) ), '', null, $set, $extra );
		}

		if ( null === $category || ! in_array( $status, array( Decision::AUTO, Decision::SUGGESTED ), true ) ) {
			// An outage, or a category that no longer exists: delivered as is.
			return new Routing();
		}

		if ( $is_spam ) {
			return Decision::AUTO === $status
				? new Routing( true, '', '', '', $category->id )
				: new Routing( false, '', $prefixed ? __( '[Spam?]', 'sortcapy' ) : '' );
		}

		return new Routing(
			false,
			$category->option( self::ROUTE_TO ),
			/* translators: %s: category name, e.g. Quote request. */
			implode( ' ', array_merge( $labels, $prefixed ? array( sprintf( __( '[%s]', 'sortcapy' ), $category->label ) ) : array() ) ),
			$category->option( self::WEBHOOK ),
			$category->id,
			$set,
			$extra
		);
	}

	/**
	 * Post stage: calls the category's webhook once the entry was delivered,
	 * then the webhook of each label set (lot 17).
	 *
	 * @param Decision    $decision Decision.
	 * @param Item        $target   Post-stage item (form_id, form_title in its context).
	 * @param string|null $action   What the pre stage applied.
	 */
	public function after_store( Decision $decision, Item $target, ?string $action ): void {
		$routing = $this->routing_of( $decision );
		if ( $routing->block ) {
			return;
		}
		$settings = $this->settings->get( $this );
		$form     = array(
			'id'    => is_scalar( $target->context['form_id'] ?? null ) ? (string) $target->context['form_id'] : '',
			'title' => is_string( $target->context['form_title'] ?? null ) ? $target->context['form_title'] : '',
		);

		if ( '' !== $routing->webhook && null !== $routing->category ) {
			$category = $settings->category( $routing->category );
			$this->webhook->queue(
				$routing->webhook,
				array(
					'event'      => Webhook::EVENT,
					'source'     => $this->id(),
					'site'       => home_url( '/' ),
					'form'       => $form,
					'entry_id'   => $target->object_id,
					'category'   => array(
						'id'    => $routing->category,
						'label' => null === $category ? '' : $category->label,
					),
					'confidence' => $decision->confidence,
					'status'     => $decision->status,
					'action'     => $action,
					'created_at' => gmdate( 'c' ),
				)
			);
		}//end if

		foreach ( $routing->flags as $id => $probability ) {
			$flag = $settings->flag( (string) $id );
			if ( null === $flag || ! $flag->has_action( self::FLAG_WEBHOOK ) || '' === $flag->option( self::FLAG_WEBHOOK ) ) {
				continue;
			}
			$this->webhook->queue(
				$flag->option( self::FLAG_WEBHOOK ),
				array(
					'event'       => Webhook::FORM_FLAG_EVENT,
					'source'      => $this->id(),
					'site'        => home_url( '/' ),
					'form'        => $form,
					'entry_id'    => $target->object_id,
					'label'       => array(
						'id'    => $flag->id,
						'label' => $flag->label,
					),
					'probability' => $probability,
					'created_at'  => gmdate( 'c' ),
				)
			);
		}//end foreach
	}

	/**
	 * The forms. Not memoised: a form created during the request (an
	 * import, a test) must be selectable at once; the list is one small query.
	 * None while the form plugin is missing: its classes and tables are not
	 * there, and SortCapy > Sources still describes the Source (lot 20: a
	 * fatal error on every SortCapy screen of a site without Contact Form 7).
	 *
	 * @return array<int|string, string>
	 */
	protected function forms(): array {
		foreach ( $this->requires() as $requirement ) {
			if ( ! $requirement->is_met() ) {
				return array();
			}
		}
		return $this->list_forms();
	}

	/**
	 * Whether entries of this form are sorted.
	 *
	 * @param string $form_id Form identifier.
	 */
	protected function watches( string $form_id ): bool {
		$forms = $this->settings->get( $this )->option_list( self::FORMS );
		return in_array( self::ALL_FORMS, $forms, true ) || in_array( $form_id, $forms, true );
	}

	/**
	 * The state sent to the model. Empty when no field says anything.
	 *
	 * @param string      $form_title Form title.
	 * @param FormField[] $fields     Submitted fields.
	 * @return array<string, mixed>
	 *
	 * @phpstan-param list<FormField> $fields
	 */
	protected function state( string $form_title, array $fields ): array {
		$max    = $this->settings->get( $this )->option_int( Field::TEXT_LENGTH, self::TEXT_MAX );
		$values = $this->personal->state_fields( $fields, $this->id(), $max );
		if ( array() === array_diff( $values, array( PersonalData::PROVIDED ) ) ) {
			return array();
		}

		return array_filter(
			array(
				'type'          => 'contact form message',
				'form'          => FormField::text( $form_title ),
				'site_name'     => FormField::text( get_bloginfo( 'name' ) ),
				'site_language' => str_replace( '_', '-', get_locale() ),
				'fields'        => $values,
			),
			static fn ( $value ): bool => '' !== $value
		);
	}

	/**
	 * Remembers what was decided for a form during this request, for the
	 * notification filters that run afterwards.
	 *
	 * @param string  $form_id Form identifier.
	 * @param Routing $routing Routing.
	 */
	protected function remember( string $form_id, Routing $routing ): void {
		$this->current[ $form_id ] = $routing;
	}

	/**
	 * What was decided for a form during this request, if anything.
	 *
	 * @param string $form_id Form identifier.
	 */
	protected function current( string $form_id ): ?Routing {
		return $this->current[ $form_id ] ?? null;
	}

	/**
	 * Whether the Source sorts anything now (the notification filters check
	 * it, as the core only checks it for the pre stage).
	 */
	protected function is_enabled(): bool {
		return $this->settings->get( $this )->enabled;
	}

	/**
	 * Review excerpt: the fields that are not personal.
	 *
	 * @param FormField[] $fields Fields.
	 *
	 * @phpstan-param list<FormField> $fields
	 */
	protected function excerpt( array $fields ): string {
		$parts = array();
		foreach ( $fields as $field ) {
			if ( '' === $field->value || $this->personal->is_dropped( $field ) || $this->personal->is_personal( $field, $this->id() ) ) {
				continue;
			}
			$parts[] = $field->value;
		}
		return Preview::excerpt( trim( (string) preg_replace( '/\s+/u', ' ', implode( ' — ', $parts ) ) ) );
	}

	/**
	 * Whether a file sent with a form is named as an image SortCapy may send
	 * (lot 20.3): its bytes are checked again before it is read.
	 *
	 * @param string $path File path or name.
	 */
	protected static function is_image_name( string $path ): bool {
		$type = wp_check_filetype( wp_basename( $path ) )['type'];
		return is_string( $type ) && in_array( $type, ImagePreparer::SOURCE_TYPES, true );
	}

	/**
	 * The "When a message is spam" setting (lot 10): keep it without
	 * notification (the default: nothing is lost), or refuse it with the
	 * neutral message.
	 */
	protected static function spam_mode_field(): Field {
		return new Field(
			self::SPAM_MODE,
			Field::SELECT,
			__( 'When a message is spam', 'sortcapy' ),
			__( 'Only messages the model is sure about (the automatic threshold) are concerned. Kept messages stay in the form plugin, without notification, and can be restored by a reviewer; refused ones are not stored and the visitor reads a neutral message.', 'sortcapy' ),
			self::KEEP,
			array(
				array(
					'value' => self::KEEP,
					'label' => __( 'Keep it, without notification', 'sortcapy' ),
				),
				array(
					'value' => self::REFUSE,
					'label' => __( 'Refuse it with a neutral message', 'sortcapy' ),
				),
			)
		);
	}

	/**
	 * Whether a confident spam is refused rather than kept.
	 */
	protected function refuses_spam(): bool {
		return self::REFUSE === $this->settings->get( $this )->option_string( self::SPAM_MODE );
	}

	/**
	 * The message a refused visitor reads: neutral, so that a person wrongly
	 * refused tries again or writes another way, and a spammer learns
	 * nothing.
	 */
	public static function refusal(): string {
		return __( 'Your message could not be sent. Please try again later or contact us another way.', 'sortcapy' );
	}

	/**
	 * Applied action recorded for a routing.
	 *
	 * @param Routing $routing Routing.
	 */
	protected static function action_of( Routing $routing ): string {
		return $routing->block ? self::SPAM : self::DELIVER;
	}
}
