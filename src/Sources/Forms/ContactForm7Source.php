<?php
/**
 * Contact Form 7 Source.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\Forms;

use Flamingo_Inbound_Message;
use SortCapy\Pipeline\Decision;
use SortCapy\Sources\Applied;
use SortCapy\Sources\Hook;
use SortCapy\Sources\Images\ImageRef;
use SortCapy\Sources\Item;
use SortCapy\Sources\Preview;
use SortCapy\Sources\Requirement;
use WPCF7_ContactForm;
use WPCF7_FormTag;
use WPCF7_Mail;
use WPCF7_Submission;

/**
 * Sorts Contact Form 7 messages (hooks checked in CF7 6.2.4.1 and Flamingo
 * 2.6.4, see docs/sources.md).
 *
 * - Pre: `wpcf7_spam` (includes/submission.php l. 666), after validation and
 *   before any e-mail. A spam at or above the automatic threshold returns
 *   true with a spam log line ("sortcapy"): CF7 shows its spam message and
 *   sends nothing; Flamingo, when active, keeps it in its spam folder.
 *   A submission another check already flagged is left alone.
 * - Routing: `wpcf7_mail_components` (includes/mail.php l. 241), on "Mail"
 *   only, never "Mail (2)" (the copy sent to the visitor).
 * - Post: `wpcf7_after_flamingo` (modules/flamingo.php l. 183) gives the
 *   Flamingo message, the object reviewed on SortCapy > To review; without
 *   Flamingo, `wpcf7_submit` (includes/contact-form.php l. 1091) records the
 *   decision as a log row (object 0).
 */
final class ContactForm7Source extends FormSource {

	/**
	 * Post meta: the form a Flamingo message came from.
	 */
	public const FORM_META = '_sortcapy_form_id';

	/**
	 * Identifier.
	 */
	public function id(): string {
		return 'cf7';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return __( 'Contact Form 7', 'sortcapy' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Sorts Contact Form 7 messages: spam is blocked, the others reach the right inbox. Install Flamingo to review them on SortCapy > To review.', 'sortcapy' );
	}

	/**
	 * Flamingo messages are posts.
	 */
	public function object_type(): string {
		return 'post';
	}

	/**
	 * Contact Form 7.
	 *
	 * @return list<Requirement>
	 */
	public function requires(): array {
		return array( new Requirement( 'class', 'WPCF7_ContactForm', 'Contact Form 7' ) );
	}

	/**
	 * Hooks.
	 *
	 * @return list<Hook>
	 */
	public function hooks(): array {
		return array(
			new Hook( 'wpcf7_spam', Hook::PRE, 20, 2 ),
			new Hook( 'wpcf7_after_flamingo', Hook::POST, 10, 1 ),
			// After Flamingo (priority 10): records the entries it did not keep.
			new Hook( 'wpcf7_submit', Hook::POST, 20, 2 ),
		);
	}

	/**
	 * Routes the notification e-mail.
	 */
	public function boot(): void {
		add_filter( 'wpcf7_mail_components', array( $this, 'filter_mail' ), 20, 3 );
	}

	/**
	 * The site's forms.
	 *
	 * @return array<int|string, string>
	 */
	protected function list_forms(): array {
		$forms = array();
		foreach ( WPCF7_ContactForm::find( array( 'posts_per_page' => 100 ) ) as $form ) {
			$forms[ (string) $form->id() ] = (string) $form->title();
		}
		return $forms;
	}

	/**
	 * Builds the item.
	 *
	 * @param string       $stage Stage.
	 * @param array<mixed> $args  Hook arguments.
	 */
	public function extract( string $stage, array $args ): ?Item {
		if ( Hook::POST === $stage ) {
			return $this->extract_post( $args );
		}

		$submission = $args[1] ?? null;
		if ( true === ( $args[0] ?? false ) || ! $submission instanceof WPCF7_Submission ) {
			return null;
		}
		$form = $submission->get_contact_form();
		if ( ! $form instanceof WPCF7_ContactForm || ! $this->watches( (string) $form->id() ) ) {
			return null;
		}

		$posted = $submission->get_posted_data();
		$state  = $this->state( (string) $form->title(), self::fields( $form, is_array( $posted ) ? $posted : array() ) );
		if ( array() === $state ) {
			return null;
		}
		return new Item( $state, self::correlation( $form, $submission ), 0, false, array( 'form_id' => (string) $form->id() ) );
	}

	/**
	 * Files sent with a form can be images (Source API 1.10).
	 */
	public function supports_images(): bool {
		return true;
	}

	/**
	 * Contact Form 7 deletes its uploads once the mail is sent: the images go
	 * with the real-time call or not at all.
	 */
	public function images_in_realtime(): bool {
		return true;
	}

	/**
	 * The images of the submission's [file] fields, from Contact Form 7's
	 * temporary folder (they are never kept). Other files are left out.
	 *
	 * @param Item $item Item from extract().
	 * @return list<ImageRef>
	 */
	public function images( Item $item ): array {
		$submission = WPCF7_Submission::get_instance();
		if ( 0 !== $item->object_id || ! $submission instanceof WPCF7_Submission || ! function_exists( 'wpcf7_upload_tmp_dir' ) ) {
			return array();
		}
		$root = (string) wpcf7_upload_tmp_dir();
		$refs = array();
		foreach ( (array) $submission->uploaded_files() as $paths ) {
			foreach ( (array) $paths as $path ) {
				$ref = is_string( $path ) && self::is_image_name( $path ) ? ImageRef::from_file( $path, $root ) : null;
				if ( null !== $ref ) {
					$refs[] = $ref;
				}
			}
		}
		return $refs;
	}

	/**
	 * Post-stage item: the Flamingo message, or object 0 without Flamingo.
	 *
	 * @param array<mixed> $args Hook arguments.
	 */
	private function extract_post( array $args ): ?Item {
		$submission = WPCF7_Submission::get_instance();
		if ( ! $submission instanceof WPCF7_Submission ) {
			return null;
		}
		$form = $submission->get_contact_form();
		if ( ! $form instanceof WPCF7_ContactForm ) {
			return null;
		}

		// wpcf7_after_flamingo passes the result array; wpcf7_submit passes the form first.
		$result    = $args[0] instanceof WPCF7_ContactForm ? ( $args[1] ?? array() ) : ( $args[0] ?? array() );
		$result    = is_array( $result ) ? $result : array();
		$object_id = isset( $result['flamingo_inbound_id'] ) && is_numeric( $result['flamingo_inbound_id'] ) ? (int) $result['flamingo_inbound_id'] : 0;

		return new Item(
			array(),
			self::correlation( $form, $submission ),
			$object_id,
			false,
			array(
				'form_id'    => (string) $form->id(),
				'form_title' => (string) $form->title(),
			)
		);
	}

	/**
	 * Rebuilds the item of a Flamingo message.
	 *
	 * @param int $object_id Flamingo message (post) identifier.
	 */
	public function load( int $object_id ): ?Item {
		$message = self::message( $object_id );
		if ( null === $message ) {
			return null;
		}
		$form   = WPCF7_ContactForm::get_instance( (int) get_post_meta( $object_id, self::FORM_META, true ) );
		$fields = is_array( $message->fields ) ? $message->fields : array();
		$state  = $this->state( $form instanceof WPCF7_ContactForm ? (string) $form->title() : '', self::fields( $form instanceof WPCF7_ContactForm ? $form : null, $fields ) );
		return array() === $state ? null : new Item( $state, 'flamingo:' . $object_id, $object_id );
	}

	/**
	 * Pre stage: true blocks the message as spam.
	 *
	 * @param Decision     $decision Decision.
	 * @param Item         $item     Item.
	 * @param array<mixed> $args     Hook arguments.
	 */
	public function apply( Decision $decision, Item $item, array $args ): Applied {
		$routing = $this->routing_of( $decision );
		$form_id = is_string( $item->context['form_id'] ?? null ) ? $item->context['form_id'] : '';
		$this->remember( $form_id, $routing );

		$submission = $args[1] ?? null;
		if ( $routing->block && $submission instanceof WPCF7_Submission ) {
			$submission->add_spam_log(
				array(
					'agent'  => 'sortcapy',
					'reason' => sprintf(
						/* translators: 1: category name, 2: confidence in percent. */
						__( 'SortCapy sorted this message as %1$s (confidence %2$s%%).', 'sortcapy' ),
						(string) $decision->label,
						number_format_i18n( 100 * (float) $decision->confidence )
					),
				)
			);
		}
		return new Applied( $routing->block ? true : ( $args[0] ?? false ), self::action_of( $routing ) );
	}

	/**
	 * The notification e-mail ("Mail", not "Mail (2)"): recipients and subject.
	 *
	 * @param mixed $components Mail components.
	 * @param mixed $form       Contact form.
	 * @param mixed $mail       Mail template being sent.
	 * @return mixed
	 */
	public function filter_mail( $components, $form = null, $mail = null ) {
		if ( ! is_array( $components ) || ! $form instanceof WPCF7_ContactForm || ! $mail instanceof WPCF7_Mail || 'mail' !== $mail->name() ) {
			return $components;
		}
		$routing = $this->current( (string) $form->id() );
		if ( null === $routing || ! $this->is_enabled() ) {
			return $components;
		}
		$components['recipient'] = $routing->recipients( is_string( $components['recipient'] ?? null ) ? $components['recipient'] : '' );
		$components['subject']   = $routing->subject( is_string( $components['subject'] ?? null ) ? $components['subject'] : '' );
		return $components;
	}

	/**
	 * Post stage: remembers the form of a Flamingo message, then calls the
	 * webhook.
	 *
	 * @param Decision    $decision Decision.
	 * @param Item        $target   Post-stage item.
	 * @param string|null $action   Pre-stage action.
	 */
	public function after_store( Decision $decision, Item $target, ?string $action ): void {
		if ( $target->object_id > 0 && is_string( $target->context['form_id'] ?? null ) ) {
			update_post_meta( $target->object_id, self::FORM_META, $target->context['form_id'] );
		}
		parent::after_store( $decision, $target, $action );
	}

	/**
	 * Later decision (after an outage): the e-mail is long gone, so only a
	 * confident spam is moved to Flamingo's spam folder, if nobody moved the
	 * message since.
	 *
	 * @param Decision $decision Decision.
	 * @param Item     $item     Item from load().
	 */
	public function apply_later( Decision $decision, Item $item ): ?string {
		$message = self::message( $item->object_id );
		if ( null === $message ) {
			return null;
		}
		$routing = $this->routing_of( $decision );
		if ( $routing->block && ! $message->spam ) {
			$message->spam();
			return self::SPAM;
		}
		return self::DELIVER;
	}

	/**
	 * Review: spam goes to Flamingo's spam folder, anything else out of it.
	 *
	 * @param string $action    deliver or spam.
	 * @param int    $object_id Flamingo message identifier.
	 */
	public function apply_review( string $action, int $object_id ): ?string {
		$message = self::message( $object_id );
		if ( null === $message || ! in_array( $action, array( self::DELIVER, self::SPAM ), true ) ) {
			return null;
		}
		if ( self::SPAM === $action && ! $message->spam ) {
			$message->spam();
		} elseif ( self::DELIVER === $action && $message->spam ) {
			$message->unspam();
		}
		return $action;
	}

	/**
	 * Review: the reviewer must be allowed to edit Flamingo messages.
	 *
	 * @param int $object_id Flamingo message identifier.
	 */
	public function can_review( int $object_id ): bool {
		return parent::can_review( $object_id ) && current_user_can( 'flamingo_edit_inbound_message', $object_id ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Mapped by Flamingo (includes/capabilities.php) to edit_users.
	}

	/**
	 * Review: the form, the fields that are not personal, the folder.
	 *
	 * @param int $object_id Flamingo message identifier.
	 */
	public function preview( int $object_id ): ?Preview {
		$message = self::message( $object_id );
		if ( null === $message ) {
			return null;
		}
		$form   = WPCF7_ContactForm::get_instance( (int) get_post_meta( $object_id, self::FORM_META, true ) );
		$fields = self::fields( $form instanceof WPCF7_ContactForm ? $form : null, is_array( $message->fields ) ? $message->fields : array() );

		return new Preview(
			$form instanceof WPCF7_ContactForm ? FormField::text( (string) $form->title() ) : __( 'Contact Form 7', 'sortcapy' ),
			$this->excerpt( $fields ),
			FormField::text( is_string( $message->from_name ) ? $message->from_name : '' ),
			admin_url( 'admin.php?page=flamingo_inbound&post=' . $object_id . '&action=edit' ),
			$message->spam ? __( 'Spam', 'sortcapy' ) : __( 'Inbox', 'sortcapy' )
		);
	}

	/**
	 * The fields of a submission, typed by the form's tags.
	 *
	 * @param WPCF7_ContactForm|null $form   Form (null: types unknown).
	 * @param array<mixed>           $posted Posted data: name => value.
	 * @return list<FormField>
	 */
	private static function fields( ?WPCF7_ContactForm $form, array $posted ): array {
		$types = array();
		if ( null !== $form ) {
			foreach ( $form->scan_form_tags() as $tag ) {
				if ( $tag instanceof WPCF7_FormTag && '' !== $tag->name ) {
					$types[ $tag->name ] = (string) $tag->basetype;
				}
			}
		}

		$fields = array();
		foreach ( $posted as $name => $value ) {
			$name     = (string) $name;
			$fields[] = new FormField( $name, '', $types[ $name ] ?? 'text', FormField::text( $value ) );
		}
		return $fields;
	}

	/**
	 * The Flamingo message, if Flamingo is active and it exists.
	 *
	 * @param int $object_id Post identifier.
	 */
	private static function message( int $object_id ): ?Flamingo_Inbound_Message {
		if ( $object_id <= 0 || ! class_exists( 'Flamingo_Inbound_Message' ) || Flamingo_Inbound_Message::post_type !== get_post_type( $object_id ) ) {
			return null;
		}
		$message = new Flamingo_Inbound_Message( $object_id );
		return $message->id() > 0 ? $message : null;
	}

	/**
	 * Matching key between the pre and post stages.
	 *
	 * @param WPCF7_ContactForm $form       Form.
	 * @param WPCF7_Submission  $submission Submission.
	 */
	private static function correlation( WPCF7_ContactForm $form, WPCF7_Submission $submission ): string {
		return 'cf7:' . $form->id() . ':' . (string) $submission->get_posted_data_hash();
	}

	/**
	 * Privacy: the Flamingo messages sent from this e-mail address (Flamingo
	 * keeps the sender in `_from_email`). Without Flamingo, decisions have no
	 * object and nothing ties them to a person.
	 *
	 * @param string $email    E-mail address.
	 * @param int    $page     Page, from 1.
	 * @param int    $per_page Most identifiers returned.
	 * @return list<int>
	 */
	public function personal_objects( string $email, int $page, int $per_page ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Searched for the WordPress privacy tools only.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_from_email' AND meta_value = %s ORDER BY post_id ASC LIMIT %d OFFSET %d", $email, max( 1, $per_page ), max( 0, $page - 1 ) * max( 1, $per_page ) ) );
		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Onboarding: Flamingo messages received over the period, or null
	 * without Flamingo (Contact Form 7 keeps nothing).
	 *
	 * @param int $days Days counted back from now.
	 */
	public function recent_count( int $days ): ?int {
		global $wpdb;
		if ( ! class_exists( 'Flamingo_Inbound_Message' ) ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One count.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_date_gmt >= %s", Flamingo_Inbound_Message::post_type, gmdate( 'Y-m-d H:i:s', time() - max( 1, $days ) * DAY_IN_SECONDS ) ) );
	}
}
