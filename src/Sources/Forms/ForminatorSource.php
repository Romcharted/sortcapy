<?php
/**
 * Forminator Source.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\Forms;

use SortCapy\Pipeline\Decision;
use SortCapy\Sources\Applied;
use SortCapy\Sources\Field;
use SortCapy\Sources\Hook;
use SortCapy\Sources\Images\ImageRef;
use SortCapy\Sources\Item;
use SortCapy\Sources\Preview;
use SortCapy\Sources\Requirement;

/**
 * Sorts Forminator form messages (hooks checked in Forminator 1.58.4, see
 * docs/sources.md).
 *
 * - Pre: filter `forminator_custom_form_submit_errors`
 *   (library/modules/custom-forms/front/front-action.php l. 1373), once
 *   Forminator validated the fields and the captcha, before its honeypot and
 *   spam checks. A submission that already has errors is left alone.
 * - A confident spam, "When a message is spam":
 *   - keep (default): every notification is dropped
 *     (`forminator_form_get_admin_email_recipients` returns none) and the
 *     entry is moved to Forminator's own spam status once saved
 *     (`is_spam` 1, `status` spam), where a reviewer can restore it;
 *   - refuse: an error is added and `forminator_custom_form_invalid_form_message`
 *     returns the neutral message: nothing is stored or sent.
 *   Forminator's `forminator_spam_protection` is not used: with the form's
 *   default "spam behaviour" it refuses with the form's own message, so the
 *   result would depend on a setting SortCapy does not own.
 * - Routing: `forminator_form_get_admin_email_recipients`
 *   (library/abstracts/abstract-class-mail.php l. 254, called for every
 *   notification), then `forminator_custom_form_mail_admin_subject`
 *   (front-mail.php l. 368) in the same loop. A notification whose raw
 *   recipients use a field ({email-1}) goes to the visitor: left alone.
 * - Post: `forminator_form_after_save_entry`
 *   (abstract-class-front-action.php l. 553, AJAX submissions, save_entry())
 *   or `forminator_form_after_handle_submit` (l. 361, submissions without
 *   JavaScript, handle_submit()), after the entry and the e-mails; the entry
 *   ID is 0 when the form stores nothing.
 * - Entries live in `{prefix}frmt_form_entry` (no WordPress meta table):
 *   object type `forminator`, reviewed on SortCapy > To review.
 */
final class ForminatorSource extends FormSource {

	/**
	 * Form being notified, and whether the current notification is meant
	 * for the site (set by the recipients filter, read by the subject one).
	 *
	 * @var array{form: string, site: bool}|null
	 */
	private ?array $notifying = null;

	/**
	 * Forms whose current submission is refused (invalid form message).
	 *
	 * @var array<string, true>
	 */
	private array $refused = array();

	/**
	 * Identifier.
	 */
	public function id(): string {
		return 'forminator';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return __( 'Forminator', 'sortcapy' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Sorts Forminator form messages: spam is kept as spam without notification (or refused), the others reach the right inbox.', 'sortcapy' );
	}

	/**
	 * Forminator entries.
	 */
	public function object_type(): string {
		return 'forminator';
	}

	/**
	 * Forminator.
	 *
	 * @return list<Requirement>
	 */
	public function requires(): array {
		return array( new Requirement( 'constant', 'FORMINATOR_VERSION', 'Forminator' ) );
	}

	/**
	 * Hooks.
	 *
	 * @return list<Hook>
	 */
	public function hooks(): array {
		return array(
			new Hook( 'forminator_custom_form_submit_errors', Hook::PRE, 20, 3 ),
			// AJAX submissions (save_entry()), then the others (handle_submit()).
			new Hook( 'forminator_form_after_save_entry', Hook::POST, 10, 3 ),
			new Hook( 'forminator_form_after_handle_submit', Hook::POST, 10, 2 ),
		);
	}

	/**
	 * Refusal message and notification filters.
	 */
	public function boot(): void {
		add_filter( 'forminator_custom_form_invalid_form_message', array( $this, 'filter_invalid_message' ), 20, 2 );
		add_filter( 'forminator_form_get_admin_email_recipients', array( $this, 'filter_recipients' ), 20, 5 );
		add_filter( 'forminator_custom_form_mail_admin_subject', array( $this, 'filter_subject' ), 20, 5 );
	}

	/**
	 * Watched forms, spam mode, subject label and text length.
	 *
	 * @return list<Field>
	 */
	public function settings_fields(): array {
		$fields = parent::settings_fields();
		array_splice( $fields, 1, 0, array( self::spam_mode_field() ) );
		return $fields;
	}

	/**
	 * The site's forms.
	 *
	 * @return array<int|string, string>
	 */
	protected function list_forms(): array {
		$forms = array();
		$posts = get_posts(
			array(
				'post_type'   => 'forminator_forms',
				'post_status' => 'publish',
				'numberposts' => 100,
				'orderby'     => 'ID',
				'order'       => 'ASC',
			)
		);
		foreach ( $posts as $post ) {
			$forms[ (string) $post->ID ] = self::form_title( $post->ID );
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
			if ( ! is_numeric( $args[0] ?? null ) ) {
				return null;
			}
			$form_id  = (string) (int) $args[0];
			$response = is_array( $args[1] ?? null ) ? $args[1] : array();
			$entry_id = $args[2] ?? $response['entry_id'] ?? 0;
			return new Item(
				array(),
				'forminator:' . $form_id,
				is_numeric( $entry_id ) ? (int) $entry_id : 0,
				false,
				array(
					'form_id'    => $form_id,
					'form_title' => self::form_title( (int) $form_id ),
				)
			);
		}

		$errors = $args[0] ?? null;
		$data   = $args[2] ?? null;
		if ( ! empty( $errors ) || ! is_numeric( $args[1] ?? null ) || ! is_array( $data ) ) {
			return null;
		}
		$form_id = (string) (int) $args[1];
		if ( ! $this->watches( $form_id ) ) {
			return null;
		}

		$values = array();
		foreach ( $data as $field ) {
			if ( is_array( $field ) && is_string( $field['name'] ?? null ) ) {
				$values[ $field['name'] ] = $field['value'] ?? '';
			}
		}
		$state = $this->state( self::form_title( (int) $form_id ), self::fields( (int) $form_id, $values ) );
		return array() === $state ? null : new Item( $state, 'forminator:' . $form_id, 0, false, array( 'form_id' => $form_id ) );
	}

	/**
	 * Rebuilds the item of a stored entry.
	 *
	 * @param int $object_id Entry identifier.
	 */
	public function load( int $object_id ): ?Item {
		$entry = self::entry( $object_id );
		if ( null === $entry ) {
			return null;
		}
		$state = $this->state( self::form_title( $entry['form_id'] ), self::fields( $entry['form_id'], $entry['values'] ) );
		return array() === $state ? null : new Item( $state, 'forminator:' . $entry['form_id'], $object_id );
	}

	/**
	 * Files sent with a form can be images (Source API 1.10).
	 */
	public function supports_images(): bool {
		return true;
	}

	/**
	 * The images of a stored entry's upload fields. Forminator keeps each
	 * file below the uploads folder and records its path with the entry
	 * (`file.file_path`, a list for a multiple upload); the path is read, the
	 * URL never is, so a form folder Forminator protects stays private.
	 *
	 * @param Item $item Item from load().
	 * @return list<ImageRef>
	 */
	public function images( Item $item ): array {
		$entry = $item->object_id > 0 ? self::entry( $item->object_id ) : null;
		if ( null === $entry ) {
			return array();
		}
		$root = ImageRef::uploads_root();
		$refs = array();
		foreach ( $entry['values'] as $name => $value ) {
			if ( ! str_starts_with( (string) $name, 'upload-' ) || ! is_array( $value ) || ! is_array( $value['file'] ?? null ) ) {
				continue;
			}
			foreach ( (array) ( $value['file']['file_path'] ?? array() ) as $path ) {
				$ref = is_string( $path ) && self::is_image_name( $path ) ? ImageRef::from_file( $path, $root ) : null;
				if ( null !== $ref ) {
					$refs[] = $ref;
				}
			}
		}
		return $refs;
	}

	/**
	 * Pre stage: the submission errors, with one more to refuse a spam.
	 *
	 * @param Decision     $decision Decision.
	 * @param Item         $item     Item.
	 * @param array<mixed> $args     Hook arguments.
	 */
	public function apply( Decision $decision, Item $item, array $args ): Applied {
		$routing = $this->routing_of( $decision );
		$form_id = is_string( $item->context['form_id'] ?? null ) ? $item->context['form_id'] : '';
		$this->remember( $form_id, $routing );
		$errors = is_array( $args[0] ?? null ) ? $args[0] : array();

		if ( $routing->block && $this->refuses_spam() ) {
			$this->refused[ $form_id ] = true;
			$errors[]                  = array( 'sortcapy' => self::refusal() );
			// Forminator stops here: nothing is stored, no post stage follows.
			return new Applied( $errors, self::SPAM, true );
		}
		return new Applied( $errors, self::action_of( $routing ) );
	}

	/**
	 * The message of a refused submission: the neutral one.
	 *
	 * @param mixed $message Forminator's invalid form message.
	 * @param mixed $form_id Form identifier.
	 * @return mixed
	 */
	public function filter_invalid_message( $message, $form_id = null ) {
		return is_numeric( $form_id ) && isset( $this->refused[ (string) (int) $form_id ] ) ? self::refusal() : $message;
	}

	/**
	 * Recipients of each notification: none for a kept spam, the category's
	 * for a notification meant for the site.
	 *
	 * @param mixed $emails       Addresses Forminator resolved.
	 * @param mixed $notification Notification settings.
	 * @param mixed $data         Submitted data.
	 * @param mixed $module       Form model.
	 * @param mixed $entry        Entry.
	 * @return mixed
	 */
	public function filter_recipients( $emails, $notification = null, $data = null, $module = null, $entry = null ) {
		$this->notifying = null;
		$form_id         = is_object( $module ) && isset( $module->id ) && is_numeric( $module->id ) ? (string) (int) $module->id : '';
		$routing         = '' === $form_id ? null : $this->current( $form_id );
		if ( null === $routing || ! $this->is_enabled() ) {
			return $emails;
		}
		if ( $routing->block ) {
			return array();
		}

		$this->notifying = array(
			'form' => $form_id,
			'site' => self::is_site_notification( $notification ),
		);
		return $this->notifying['site'] ? $routing->recipients( $emails ) : $emails;
	}

	/**
	 * Subject of a notification meant for the site.
	 *
	 * @param mixed $subject Subject.
	 * @param mixed $form    Form model.
	 * @param mixed $data    Submitted data.
	 * @param mixed $entry   Entry.
	 * @param mixed $mail    Mail sender.
	 * @return mixed
	 */
	public function filter_subject( $subject, $form = null, $data = null, $entry = null, $mail = null ) {
		if ( null === $this->notifying || ! $this->notifying['site'] || ! is_string( $subject ) ) {
			return $subject;
		}
		$routing = $this->current( $this->notifying['form'] );
		return null === $routing ? $subject : $routing->subject( $subject );
	}

	/**
	 * Post stage: a kept spam goes to Forminator's spam status, then the
	 * webhook is queued for delivered entries.
	 *
	 * @param Decision    $decision Decision.
	 * @param Item        $target   Post-stage item.
	 * @param string|null $action   Pre-stage action.
	 */
	public function after_store( Decision $decision, Item $target, ?string $action ): void {
		if ( $target->object_id > 0 && $this->routing_of( $decision )->block ) {
			self::set_spam( $target->object_id, true );
		}
		parent::after_store( $decision, $target, $action );
	}

	/**
	 * Later decision (after an outage): a confident spam moves to the spam
	 * status if the entry is still active.
	 *
	 * @param Decision $decision Decision.
	 * @param Item     $item     Item from load().
	 */
	public function apply_later( Decision $decision, Item $item ): ?string {
		$entry = self::entry( $item->object_id );
		if ( null === $entry ) {
			return null;
		}
		if ( $this->routing_of( $decision )->block && 'active' === $entry['status'] ) {
			self::set_spam( $item->object_id, true );
			return self::SPAM;
		}
		return self::DELIVER;
	}

	/**
	 * Review: spam goes to the spam status, anything else back to active.
	 *
	 * @param string $action    deliver or spam.
	 * @param int    $object_id Entry identifier.
	 */
	public function apply_review( string $action, int $object_id ): ?string {
		$entry = self::entry( $object_id );
		if ( null === $entry || ! in_array( $action, array( self::DELIVER, self::SPAM ), true ) ) {
			return null;
		}
		if ( ( self::SPAM === $action ) !== $entry['spam'] ) {
			self::set_spam( $object_id, self::SPAM === $action );
		}
		return $action;
	}

	/**
	 * Review: the reviewer must be allowed to manage Forminator.
	 *
	 * @param int $object_id Entry identifier.
	 */
	public function can_review( int $object_id ): bool {
		return parent::can_review( $object_id ) && ( current_user_can( 'manage_forminator' ) || current_user_can( 'manage_options' ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Forminator's own capability (library/helpers/helper-core.php).
	}

	/**
	 * Review: the form, the fields that are not personal, the status.
	 *
	 * @param int $object_id Entry identifier.
	 */
	public function preview( int $object_id ): ?Preview {
		$entry = self::entry( $object_id );
		if ( null === $entry ) {
			return null;
		}
		$title = self::form_title( $entry['form_id'] );
		return new Preview(
			'' === $title ? __( 'Forminator', 'sortcapy' ) : FormField::text( $title ),
			$this->excerpt( self::fields( $entry['form_id'], $entry['values'] ) ),
			'',
			admin_url( 'admin.php?page=forminator-entries&form_type=forminator_forms&form_id=' . $entry['form_id'] ),
			$entry['spam'] ? __( 'Spam', 'sortcapy' ) : __( 'Active', 'sortcapy' )
		);
	}

	/**
	 * Whether a notification goes to a fixed address (the site) rather than
	 * to an address the visitor typed ({email-1}).
	 *
	 * @param mixed $notification Notification settings.
	 */
	private static function is_site_notification( mixed $notification ): bool {
		if ( ! is_array( $notification ) ) {
			return false;
		}
		$raw = is_string( $notification['recipients'] ?? null ) ? $notification['recipients'] : '';
		if ( 'routing' === ( $notification['email-recipients'] ?? '' ) ) {
			foreach ( (array) ( $notification['routing'] ?? array() ) as $route ) {
				$raw .= is_array( $route ) && is_string( $route['email'] ?? null ) ? ',' . $route['email'] : '';
			}
		}
		// Field placeholders are element IDs ({email-1}); {admin_email} is the site.
		return '' !== trim( $raw, ', ' ) && 1 !== preg_match( '/\{[a-z_]+-\d+[^}]*\}/', $raw );
	}

	/**
	 * The fields of a submission, typed and labelled by the form's
	 * definition (post meta `forminator_form_meta`). Element IDs are
	 * "{type}-{n}": the type is also read from them.
	 *
	 * @param int          $form_id Form identifier.
	 * @param array<mixed> $values  Submitted values by element ID.
	 * @return list<FormField>
	 */
	private static function fields( int $form_id, array $values ): array {
		$meta        = get_post_meta( $form_id, 'forminator_form_meta', true );
		$definitions = array();
		foreach ( is_array( $meta ) && is_array( $meta['fields'] ?? null ) ? $meta['fields'] : array() as $definition ) {
			if ( ! is_array( $definition ) ) {
				continue;
			}
			$id = $definition['element_id'] ?? $definition['id'] ?? null;
			if ( is_string( $id ) ) {
				$definitions[ $id ] = $definition;
			}
		}

		$fields = array();
		foreach ( $values as $name => $value ) {
			$name       = (string) $name;
			$definition = $definitions[ $name ] ?? array();
			$type       = is_string( $definition['type'] ?? null ) ? $definition['type'] : (string) preg_replace( '/-\d+$/', '', $name );
			$label      = is_string( $definition['field_label'] ?? null ) ? $definition['field_label'] : '';
			$fields[]   = new FormField( $name, $label, $type, FormField::text( $value ) );
		}
		return $fields;
	}

	/**
	 * A form's name: Forminator keeps it in the form settings (formName);
	 * its post title is a slug.
	 *
	 * @param int $form_id Form identifier.
	 */
	private static function form_title( int $form_id ): string {
		$meta = get_post_meta( $form_id, 'forminator_form_meta', true );
		$name = is_array( $meta ) ? ( $meta['settings']['formName'] ?? '' ) : '';
		return is_string( $name ) && '' !== $name ? $name : (string) get_the_title( $form_id );
	}

	/**
	 * A stored entry and its values.
	 *
	 * @param int $object_id Entry identifier.
	 * @return array{form_id: int, status: string, spam: bool, values: array<string, mixed>}|null
	 */
	private static function entry( int $object_id ): ?array {
		global $wpdb;
		if ( $object_id <= 0 ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Forminator's own table, one row.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT form_id, status, is_spam FROM {$wpdb->prefix}frmt_form_entry WHERE entry_id = %d", $object_id ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Forminator's own table.
		$meta   = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->prefix}frmt_form_entry_meta WHERE entry_id = %d ORDER BY meta_id ASC", $object_id ), ARRAY_A );
		$values = array();
		foreach ( is_array( $meta ) ? $meta : array() as $item ) {
			$key = (string) $item['meta_key'];
			if ( 1 === preg_match( '/^[a-z][a-z0-9_]*-\d+$/', $key ) ) {
				$values[ $key ] = maybe_unserialize( (string) $item['meta_value'] );
			}
		}
		return array(
			'form_id' => (int) $row['form_id'],
			'status'  => (string) $row['status'],
			'spam'    => '1' === (string) $row['is_spam'],
			'values'  => $values,
		);
	}

	/**
	 * Moves an entry in or out of Forminator's spam status.
	 *
	 * @param int  $object_id Entry identifier.
	 * @param bool $spam      Spam or not.
	 */
	private static function set_spam( int $object_id, bool $spam ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Forminator's own table; it has no public API for this.
		$wpdb->update(
			$wpdb->prefix . 'frmt_form_entry',
			array(
				'is_spam' => $spam ? 1 : 0,
				'status'  => $spam ? 'spam' : 'active',
			),
			array( 'entry_id' => $object_id ),
			array( '%d', '%s' ),
			array( '%d' )
		);
		wp_cache_delete( $object_id, 'Forminator_Form_Entry_Model' );
	}

	/**
	 * Privacy: the entries with a field equal to this e-mail address.
	 *
	 * @param string $email    E-mail address.
	 * @param int    $page     Page, from 1.
	 * @param int    $per_page Most identifiers returned.
	 * @return list<int>
	 */
	public function personal_objects( string $email, int $page, int $per_page ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Forminator's own table, searched for the WordPress privacy tools only.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT entry_id FROM {$wpdb->prefix}frmt_form_entry_meta WHERE meta_value = %s ORDER BY entry_id ASC LIMIT %d OFFSET %d", $email, max( 1, $per_page ), max( 0, $page - 1 ) * max( 1, $per_page ) ) );
		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Onboarding: entries received over the period.
	 *
	 * @param int $days Days counted back from now.
	 */
	public function recent_count( int $days ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Forminator's own table, one count.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}frmt_form_entry WHERE date_created >= %s", gmdate( 'Y-m-d H:i:s', time() - max( 1, $days ) * DAY_IN_SECONDS ) ) );
	}
}
