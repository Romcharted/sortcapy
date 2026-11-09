<?php
/**
 * Formidable Forms Source.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\Forms;

use SortCapy\Pipeline\Decision;
use SortCapy\Sources\Applied;
use SortCapy\Sources\Field;
use SortCapy\Sources\Hook;
use SortCapy\Sources\Item;
use SortCapy\Sources\Preview;
use SortCapy\Sources\Requirement;

/**
 * Sorts Formidable Forms messages (free version, hooks checked in Formidable
 * Forms 7.0, see docs/sources.md).
 *
 * - Pre: filter `frm_validate_entry` (classes/models/FrmEntryValidate.php
 *   l. 78), after the field validation and Formidable's own spam checks. A
 *   submission with errors, already flagged as spam, a draft or an edit is
 *   left alone.
 * - A confident spam, "When a message is spam":
 *   - keep (default): the submission is flagged with
 *     `FrmSpamEntriesHelper::maybe_flag_submission( $form_id, 'sortcapy' )`,
 *     so Formidable stores the entry in its Spam tab and runs none of its
 *     actions (no e-mail: FrmFormActionsController.php l. 957). The filter
 *     `frm_save_spam_entry` lets the SortCapy source save its spam: the
 *     "save or block" choices of Formidable's global settings are not used,
 *     and SortCapy adds no line there.
 *   - refuse: an error with the neutral message; nothing is stored or sent.
 * - Routing: `frm_to_email` (classes/models/FrmEmail.php l. 175) and
 *   `frm_email_subject` (l. 377), for e-mail actions whose raw "To" holds no
 *   field shortcode ([25], [email]): `[admin_email]` is the site.
 * - Post: `frm_after_create_entry` (FrmEntry.php l. 1242), priority 5,
 *   before Formidable runs the form's actions at 20 (FrmHooksController.php
 *   l. 74).
 * - Entries live in `{prefix}frm_items` and `{prefix}frm_item_metas`, without
 *   a WordPress meta table: object type `formidable`, reviewed on SortCapy >
 *   Review (spam: Formidable's spam status; deliver: restored from it).
 */
final class FormidableSource extends FormSource {

	/**
	 * Name of the spam source SortCapy flags submissions with.
	 */
	public const SPAM_SOURCE = 'sortcapy';

	/**
	 * Formidable's entry statuses (FrmEntriesHelper, `is_draft` column).
	 */
	private const SUBMITTED_STATUS = 0;
	private const SPAM_STATUS      = 4;

	/**
	 * Forms whose current submission SortCapy flagged as spam (keep mode).
	 *
	 * @var array<string, true>
	 */
	private array $flagging = array();

	/**
	 * Identifier.
	 */
	public function id(): string {
		return 'formidable';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return __( 'Formidable Forms', 'sortcapy' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Sorts Formidable Forms messages: spam goes to Formidable\'s Spam tab without notification (or is refused), the others reach the right inbox.', 'sortcapy' );
	}

	/**
	 * Formidable entries.
	 */
	public function object_type(): string {
		return 'formidable';
	}

	/**
	 * Formidable Forms 7.0 or later (its spam entries).
	 *
	 * @return list<Requirement>
	 */
	public function requires(): array {
		return array( new Requirement( 'class', 'FrmSpamEntriesHelper', 'Formidable Forms 7.0' ) );
	}

	/**
	 * Hooks.
	 *
	 * @return list<Hook>
	 */
	public function hooks(): array {
		return array(
			new Hook( 'frm_validate_entry', Hook::PRE, 20, 3 ),
			new Hook( 'frm_after_create_entry', Hook::POST, 5, 3 ),
		);
	}

	/**
	 * Spam saving and notification filters.
	 */
	public function boot(): void {
		add_filter( 'frm_save_spam_entry', array( $this, 'filter_save_spam' ), 20, 2 );
		add_filter( 'frm_to_email', array( $this, 'filter_recipients' ), 20, 4 );
		add_filter( 'frm_email_subject', array( $this, 'filter_subject' ), 20, 2 );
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
	 * The site's published forms.
	 *
	 * @return array<int|string, string>
	 */
	protected function list_forms(): array {
		$forms = array();
		if ( ! class_exists( 'FrmForm' ) ) {
			return $forms;
		}
		$rows = \FrmForm::getAll(
			array(
				'is_template' => 0,
				'status'      => 'published',
			),
			'id',
			100
		);
		foreach ( is_array( $rows ) ? $rows : array() as $form ) {
			if ( is_object( $form ) && isset( $form->id ) && empty( $form->parent_form_id ) ) {
				$forms[ (string) $form->id ] = isset( $form->name ) ? (string) $form->name : '';
			}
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
			$extra = is_array( $args[2] ?? null ) ? $args[2] : array();
			if ( ! is_numeric( $args[0] ?? null ) || ! is_numeric( $args[1] ?? null ) || ! empty( $extra['is_child'] ) ) {
				return null;
			}
			$form_id = (string) (int) $args[1];
			return new Item(
				array(),
				'formidable:' . $form_id,
				(int) $args[0],
				false,
				array(
					'form_id'    => $form_id,
					'form_title' => self::form_title( (int) $form_id ),
				)
			);
		}

		$errors = $args[0] ?? null;
		$values = $args[1] ?? null;
		if ( ! empty( $errors ) || ! is_array( $values ) || ! is_numeric( $values['form_id'] ?? null ) || ! self::is_new_submission( $values ) ) {
			return null;
		}
		if ( '' !== (string) \FrmSpamEntriesHelper::get_flagged_source( $values ) ) {
			// Formidable's own checks already flagged it.
			return null;
		}
		$form_id = (string) (int) $values['form_id'];
		if ( ! $this->watches( $form_id ) ) {
			return null;
		}

		$meta  = is_array( $values['item_meta'] ?? null ) ? $values['item_meta'] : array();
		$state = $this->state( self::form_title( (int) $form_id ), self::fields( (int) $form_id, $meta ) );
		return array() === $state ? null : new Item( $state, 'formidable:' . $form_id, 0, false, array( 'form_id' => $form_id ) );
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
		return array() === $state ? null : new Item( $state, 'formidable:' . $entry['form_id'], $object_id );
	}

	/**
	 * Pre stage: the validation errors, flagged as spam (keep) or with one
	 * more error (refuse) for a confident spam.
	 *
	 * @param Decision     $decision Decision.
	 * @param Item         $item     Item.
	 * @param array<mixed> $args     Hook arguments.
	 */
	public function apply( Decision $decision, Item $item, array $args ): Applied {
		$routing = $this->routing_of( $decision );
		$form_id = is_string( $item->context['form_id'] ?? null ) ? $item->context['form_id'] : '';
		$errors  = is_array( $args[0] ?? null ) ? $args[0] : array();

		if ( $routing->block && $this->refuses_spam() ) {
			$this->remember( $form_id, $routing );
			$errors['form'] = self::refusal();
			// Formidable stops here: nothing is stored, no post stage follows.
			return new Applied( $errors, self::SPAM, true );
		}
		if ( $routing->block ) {
			$this->flagging[ $form_id ] = true;
			if ( ! \FrmSpamEntriesHelper::maybe_flag_submission( (int) $form_id, self::SPAM_SOURCE, __( 'Classified as spam by SortCapy', 'sortcapy' ) ) ) {
				// Formidable cannot store spam (an add-on too old for it):
				// deliver, marked, rather than lose the message.
				unset( $this->flagging[ $form_id ] );
				$routing = $this->routing( Decision::SUGGESTED, $decision->label, null === $decision->result ? array() : $this->flags( $decision->result, $this->settings->get( $this ) ) );
			}
		}
		$this->remember( $form_id, $routing );
		return new Applied( $errors, self::action_of( $routing ) );
	}

	/**
	 * Lets the SortCapy spam source save its spam: the "When a message is
	 * spam" setting already chose to keep it.
	 *
	 * @param mixed $should_save Formidable's decision.
	 * @param mixed $source      Spam source.
	 * @return mixed
	 */
	public function filter_save_spam( mixed $should_save, mixed $source = '' ): mixed {
		return self::SPAM_SOURCE === $source && array() !== $this->flagging ? true : $should_save;
	}

	/**
	 * Recipients of an e-mail action meant for the site: the category's.
	 *
	 * @param mixed $to      Addresses Formidable resolved.
	 * @param mixed $values  Entry values.
	 * @param mixed $form_id Form identifier.
	 * @param mixed $args    email_key (the action ID), entry, form.
	 * @return mixed
	 */
	public function filter_recipients( mixed $to, mixed $values = null, mixed $form_id = null, mixed $args = array() ): mixed {
		$routing = is_numeric( $form_id ) && $this->is_enabled() ? $this->current( (string) (int) $form_id ) : null;
		if ( null === $routing || ! is_array( $args ) || ! self::is_site_notification( $args['email_key'] ?? null ) ) {
			return $to;
		}
		return $routing->recipients( $to );
	}

	/**
	 * Subject of an e-mail action meant for the site.
	 *
	 * @param mixed $subject Subject.
	 * @param mixed $args    form, entry, email_key.
	 * @return mixed
	 */
	public function filter_subject( mixed $subject, mixed $args = array() ): mixed {
		if ( ! is_string( $subject ) || ! is_array( $args ) || ! $this->is_enabled() || ! self::is_site_notification( $args['email_key'] ?? null ) ) {
			return $subject;
		}
		$form    = $args['form'] ?? null;
		$routing = is_object( $form ) && isset( $form->id ) && is_numeric( $form->id ) ? $this->current( (string) (int) $form->id ) : null;
		return null === $routing ? $subject : $routing->subject( $subject );
	}

	/**
	 * Later decision (after an outage): a confident spam moves to the spam
	 * status if the entry is still a submitted one.
	 *
	 * @param Decision $decision Decision.
	 * @param Item     $item     Item from load().
	 */
	public function apply_later( Decision $decision, Item $item ): ?string {
		$entry = self::entry( $item->object_id );
		if ( null === $entry ) {
			return null;
		}
		if ( $this->routing_of( $decision )->block && self::SUBMITTED_STATUS === $entry['status'] ) {
			\FrmSpamEntriesHelper::try_set_status( $item->object_id, self::SPAM_STATUS );
			return self::SPAM;
		}
		return self::DELIVER;
	}

	/**
	 * Review: spam goes to the spam status, anything else back to submitted.
	 * Restoring sends nothing: the form's actions do not run again.
	 *
	 * @param string $action    deliver or spam.
	 * @param int    $object_id Entry identifier.
	 */
	public function apply_review( string $action, int $object_id ): ?string {
		$entry = self::entry( $object_id );
		if ( null === $entry || ! in_array( $action, array( self::DELIVER, self::SPAM ), true ) ) {
			return null;
		}
		if ( self::SPAM === $action && self::SUBMITTED_STATUS === $entry['status'] ) {
			\FrmSpamEntriesHelper::try_set_status( $object_id, self::SPAM_STATUS );
		} elseif ( self::DELIVER === $action && self::SPAM_STATUS === $entry['status'] ) {
			\FrmSpamEntriesHelper::restore_from_spam( $object_id );
		}
		return $action;
	}

	/**
	 * Review: the reviewer must be allowed to see Formidable's entries.
	 *
	 * @param int $object_id Entry identifier.
	 */
	public function can_review( int $object_id ): bool {
		return parent::can_review( $object_id ) && ( current_user_can( 'frm_view_entries' ) || current_user_can( 'manage_options' ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Formidable's own capability (FrmAppHelper::get_frm_capabilities()).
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
			'' === $title ? __( 'Formidable Forms', 'sortcapy' ) : FormField::text( $title ),
			$this->excerpt( self::fields( $entry['form_id'], $entry['values'] ) ),
			'',
			admin_url( 'admin.php?page=formidable-entries&frm_action=show&id=' . $object_id ),
			self::SPAM_STATUS === $entry['status'] ? __( 'Spam', 'sortcapy' ) : __( 'Submitted', 'sortcapy' )
		);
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
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Formidable's own table, searched for the WordPress privacy tools only.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT item_id FROM {$wpdb->prefix}frm_item_metas WHERE meta_value = %s ORDER BY item_id ASC LIMIT %d OFFSET %d", $email, max( 1, $per_page ), max( 0, $page - 1 ) * max( 1, $per_page ) ) );
		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Onboarding: entries received over the period.
	 *
	 * @param int $days Days counted back from now.
	 */
	public function recent_count( int $days ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Formidable's own table, one count.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}frm_items WHERE created_at >= %s", gmdate( 'Y-m-d H:i:s', time() - max( 1, $days ) * DAY_IN_SECONDS ) ) );
	}

	/**
	 * Whether a submission creates an entry (not a draft, not an edit):
	 * Formidable's own test (FrmEntryValidate::is_new_submission()).
	 *
	 * @param array<mixed> $values Submitted values.
	 */
	private static function is_new_submission( array $values ): bool {
		return empty( $values['id'] ) && 'update' !== ( $values['frm_action'] ?? '' ) && empty( $values['frm_saving_draft'] );
	}

	/**
	 * Whether an e-mail action goes to a fixed address (the site) rather than
	 * to an address the visitor typed: its raw "To" holds no shortcode but
	 * `[admin_email]`.
	 *
	 * @param mixed $action_id E-mail action identifier (email_key).
	 */
	private static function is_site_notification( mixed $action_id ): bool {
		$action = is_numeric( $action_id ) ? get_post( (int) $action_id ) : null;
		if ( ! $action instanceof \WP_Post ) {
			return false;
		}
		// Formidable stores an action's settings as JSON (older ones serialized).
		$settings = json_decode( $action->post_content, true );
		$settings = is_array( $settings ) ? $settings : maybe_unserialize( $action->post_content );
		$raw      = is_array( $settings ) && is_string( $settings['email_to'] ?? null ) ? $settings['email_to'] : '';
		// A field shortcode is a field ID or key between square brackets.
		return '' !== trim( $raw ) && 1 !== preg_match( '/\[[^\]]+\]/', str_replace( array( '[admin_email]', '[sitename]' ), '', $raw ) );
	}

	/**
	 * The fields of a submission, typed and labelled by the form's fields.
	 *
	 * @param int          $form_id Form identifier.
	 * @param array<mixed> $values  Values by field ID.
	 * @return list<FormField>
	 */
	private static function fields( int $form_id, array $values ): array {
		$fields = array();
		foreach ( \FrmField::get_all_for_form( $form_id ) as $field ) {
			if ( ! is_object( $field ) || ! isset( $field->id ) || ! array_key_exists( (int) $field->id, $values ) ) {
				continue;
			}
			$fields[] = new FormField(
				isset( $field->field_key ) ? (string) $field->field_key : (string) $field->id,
				isset( $field->name ) ? (string) $field->name : '',
				isset( $field->type ) ? (string) $field->type : 'text',
				FormField::text( $values[ (int) $field->id ] )
			);
		}
		return $fields;
	}

	/**
	 * A form's name.
	 *
	 * @param int $form_id Form identifier.
	 */
	private static function form_title( int $form_id ): string {
		$form = \FrmForm::getOne( $form_id );
		return is_object( $form ) && isset( $form->name ) ? (string) $form->name : '';
	}

	/**
	 * A stored entry, its status and values.
	 *
	 * @param int $object_id Entry identifier.
	 * @return array{form_id: int, status: int, values: array<int, mixed>}|null
	 */
	private static function entry( int $object_id ): ?array {
		if ( $object_id <= 0 ) {
			return null;
		}
		\FrmEntry::clear_cache();
		$entry = \FrmEntry::getOne( $object_id, true );
		if ( ! is_object( $entry ) || ! isset( $entry->form_id ) ) {
			return null;
		}
		$values = array();
		foreach ( isset( $entry->metas ) && is_array( $entry->metas ) ? $entry->metas : array() as $field_id => $value ) {
			$values[ (int) $field_id ] = $value;
		}
		return array(
			'form_id' => (int) $entry->form_id,
			'status'  => isset( $entry->is_draft ) ? (int) $entry->is_draft : self::SUBMITTED_STATUS,
			'values'  => $values,
		);
	}
}
