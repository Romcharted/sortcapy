<?php
/**
 * Ninja Forms Source.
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
use WP_Post;

/**
 * Sorts Ninja Forms messages (hooks checked in Ninja Forms 3.16.0, see
 * docs/sources.md).
 *
 * - Pre: the SortCapy action (NinjaFormsAction, timing "normal"), added to
 *   the watched forms by `ninja_forms_submission_actions`
 *   (includes/AJAX/Controllers/Submission.php l. 540), runs before Store
 *   Submission and Email ("late") and fires `sortcapy/ninja_forms/classify`.
 * - Ninja Forms has no spam status. A confident spam, "When a message is
 *   spam":
 *   - keep (default): the submission is stored, the Email actions are
 *     skipped (`ninja_forms_run_action_type_email`, l. 584) and SortCapy's
 *     meta marks it spam; reviewers find it on SortCapy > Review ("Blocked
 *     as spam");
 *   - refuse: `$data['errors']['form']` gets the neutral message and
 *     `maybe_halt()` (l. 725) answers at once: nothing is stored or sent.
 * - Routing: `ninja_forms_run_action_settings` (l. 577), priority 5, before
 *   the merge tags (includes/Abstracts/MergeTags.php l. 80): `to` and
 *   `email_subject` of the Email actions whose raw `to` uses no field merge
 *   tag ({field:email} is the copy sent to the visitor; {wp:admin_email} is
 *   the site).
 * - Post: `ninja_forms_after_submission` (l. 610) with the stored
 *   submission (`actions.save.sub_id`, includes/Actions/Save.php l. 291), a
 *   `nf_sub` post: mirrored in post meta, classified again after an outage.
 */
final class NinjaFormsSource extends FormSource {

	/**
	 * Whether the submission of this request is a kept spam (its Email
	 * actions are skipped; the filter has no form context, and Ninja Forms
	 * handles one submission per request).
	 *
	 * @var bool
	 */
	private bool $blocking = false;

	/**
	 * Identifier.
	 */
	public function id(): string {
		return 'ninja_forms';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return __( 'Ninja Forms', 'sortcapy' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Sorts Ninja Forms messages: spam is stored without notification and marked for review (or refused), the others reach the right inbox.', 'sortcapy' );
	}

	/**
	 * Submissions are nf_sub posts.
	 */
	public function object_type(): string {
		return 'post';
	}

	/**
	 * Ninja Forms.
	 *
	 * @return list<Requirement>
	 */
	public function requires(): array {
		return array( new Requirement( 'class', 'NF_Abstracts_Action', 'Ninja Forms' ) );
	}

	/**
	 * Hooks.
	 *
	 * @return list<Hook>
	 */
	public function hooks(): array {
		return array(
			new Hook( 'sortcapy/ninja_forms/classify', Hook::PRE, 10, 2 ),
			new Hook( 'ninja_forms_after_submission', Hook::POST, 10, 1 ),
		);
	}

	/**
	 * Adds the action to the watched forms and filters the e-mails.
	 */
	public function boot(): void {
		add_filter( 'ninja_forms_submission_actions', array( $this, 'filter_actions' ), 20, 3 );
		add_filter( 'ninja_forms_run_action_type_email', array( $this, 'filter_email_runs' ), 20 );
		add_filter( 'ninja_forms_run_action_settings', array( $this, 'filter_action_settings' ), 5, 4 );
	}

	/**
	 * Registers the SortCapy action type (filter `ninja_forms_register_actions`,
	 * which Ninja Forms applies on plugins_loaded, before the Sources exist).
	 *
	 * @param mixed $actions Action types.
	 * @return mixed
	 */
	public static function register_action( $actions ) {
		if ( is_array( $actions ) && class_exists( 'NF_Abstracts_Action' ) ) {
			$actions[ NinjaFormsAction::TYPE ] = new NinjaFormsAction();
		}
		return $actions;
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
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Ninja Forms' own table, a short list for the settings screen.
		$rows  = $wpdb->get_results( "SELECT id, title FROM {$wpdb->prefix}nf3_forms ORDER BY id ASC LIMIT 100", ARRAY_A );
		$forms = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$forms[ (string) $row['id'] ] = (string) $row['title'];
		}
		return $forms;
	}

	/**
	 * Adds the SortCapy action first to the actions of a watched form.
	 *
	 * @param mixed $actions    Actions, sorted by timing.
	 * @param mixed $form_cache Form cache.
	 * @param mixed $form_data  Submission.
	 * @return mixed
	 */
	public function filter_actions( $actions, $form_cache = null, $form_data = null ) {
		$form_id = is_array( $form_data ) && is_numeric( $form_data['form_id'] ?? $form_data['id'] ?? null ) ? (string) (int) ( $form_data['form_id'] ?? $form_data['id'] ) : '';
		if ( ! is_array( $actions ) || '' === $form_id || ! $this->is_enabled() || ! $this->watches( $form_id ) ) {
			return $actions;
		}
		foreach ( $actions as $action ) {
			if ( is_array( $action ) && NinjaFormsAction::TYPE === ( $action['settings']['type'] ?? '' ) ) {
				return $actions;
			}
		}
		array_unshift(
			$actions,
			array(
				'id'       => NinjaFormsAction::TYPE,
				'settings' => array(
					'type'   => NinjaFormsAction::TYPE,
					'label'  => 'SortCapy',
					'active' => 1,
				),
			)
		);
		return $actions;
	}

	/**
	 * Skips the Email actions of a kept spam.
	 *
	 * @param mixed $run Whether Email actions run.
	 * @return mixed
	 */
	public function filter_email_runs( $run ) {
		return $this->blocking && $this->is_enabled() ? false : $run;
	}

	/**
	 * Recipients and subject of an Email action meant for the site, before
	 * the merge tags are replaced.
	 *
	 * @param mixed $settings      Action settings.
	 * @param mixed $form_id       Form identifier.
	 * @param mixed $action_id     Action identifier.
	 * @param mixed $form_settings Form settings.
	 * @return mixed
	 */
	public function filter_action_settings( $settings, $form_id = null, $action_id = null, $form_settings = null ) {
		if ( ! is_array( $settings ) || 'email' !== ( $settings['type'] ?? '' ) || ! is_numeric( $form_id ) ) {
			return $settings;
		}
		$routing = $this->current( (string) (int) $form_id );
		$to      = is_string( $settings['to'] ?? null ) ? $settings['to'] : '';
		// {field:email} is an address the visitor typed; {wp:admin_email} or
		// {system:…} are the site's.
		if ( null === $routing || ! $this->is_enabled() || '' === trim( $to ) || str_contains( $to, '{field:' ) ) {
			return $settings;
		}
		$list = $routing->recipient_list();
		if ( array() !== $list ) {
			$settings['to'] = implode( ',', $list );
		}
		$settings['email_subject'] = $routing->subject( is_string( $settings['email_subject'] ?? null ) ? $settings['email_subject'] : '' );
		return $settings;
	}

	/**
	 * Builds the item.
	 *
	 * @param string       $stage Stage.
	 * @param array<mixed> $args  Hook arguments.
	 */
	public function extract( string $stage, array $args ): ?Item {
		$data = $args[0] ?? null;
		if ( ! is_array( $data ) || ! is_numeric( $data['form_id'] ?? null ) ) {
			return null;
		}
		$form_id = (string) (int) $data['form_id'];
		$title   = is_string( $data['settings']['title'] ?? null ) ? $data['settings']['title'] : '';

		if ( Hook::POST === $stage ) {
			$sub_id = $data['actions']['save']['sub_id'] ?? 0;
			return new Item(
				array(),
				'ninja_forms:' . $form_id,
				is_numeric( $sub_id ) ? (int) $sub_id : 0,
				false,
				array(
					'form_id'    => $form_id,
					'form_title' => $title,
				)
			);
		}

		if ( ! empty( $data['errors'] ) || ! $this->watches( $form_id ) ) {
			return null;
		}
		$fields = array();
		foreach ( is_array( $data['fields'] ?? null ) ? $data['fields'] : array() as $field ) {
			if ( is_array( $field ) ) {
				$fields[] = self::field( $field, $field['value'] ?? '' );
			}
		}
		$state = $this->state( $title, $fields );
		return array() === $state ? null : new Item( $state, 'ninja_forms:' . $form_id, 0, false, array( 'form_id' => $form_id ) );
	}

	/**
	 * Rebuilds the item of a stored submission.
	 *
	 * @param int $object_id Submission (nf_sub post) identifier.
	 */
	public function load( int $object_id ): ?Item {
		$fields = $this->stored_fields( $object_id );
		if ( null === $fields ) {
			return null;
		}
		$state = $this->state( $fields['title'], $fields['fields'] );
		return array() === $state ? null : new Item( $state, 'ninja_forms:' . $fields['form_id'], $object_id );
	}

	/**
	 * Pre stage: the action data, with a form error to refuse a spam.
	 *
	 * @param Decision     $decision Decision.
	 * @param Item         $item     Item.
	 * @param array<mixed> $args     Hook arguments.
	 */
	public function apply( Decision $decision, Item $item, array $args ): Applied {
		$routing = $this->routing( $decision->status, $decision->label );
		$form_id = is_string( $item->context['form_id'] ?? null ) ? $item->context['form_id'] : '';
		$this->remember( $form_id, $routing );
		$this->blocking = $routing->block;
		$data           = is_array( $args[0] ?? null ) ? $args[0] : array();

		if ( $routing->block && $this->refuses_spam() ) {
			$data['errors']['form']['sortcapy'] = self::refusal();
			// Ninja Forms halts here: nothing is stored, no post stage follows.
			return new Applied( $data, self::SPAM, true );
		}
		return new Applied( $data, self::action_of( $routing ) );
	}

	/**
	 * Nothing to change later: Ninja Forms has no spam status and the e-mail
	 * is gone; the label is recorded (and mirrored on the submission).
	 *
	 * @param Decision $decision Decision.
	 * @param Item     $item     Item.
	 */
	public function apply_later( Decision $decision, Item $item ): string {
		return self::action_of( $this->routing( $decision->status, $decision->label ) );
	}

	/**
	 * Review: recorded only (the submission keeps existing either way).
	 *
	 * @param string $action    deliver or spam.
	 * @param int    $object_id Submission identifier.
	 */
	public function apply_review( string $action, int $object_id ): ?string {
		return in_array( $action, array( self::DELIVER, self::SPAM ), true ) && null !== $this->stored_fields( $object_id ) ? $action : null;
	}

	/**
	 * Review: the reviewer must be allowed to manage options, as for Ninja
	 * Forms' own submissions screen.
	 *
	 * @param int $object_id Submission identifier.
	 */
	public function can_review( int $object_id ): bool {
		return parent::can_review( $object_id ) && current_user_can( 'manage_options' );
	}

	/**
	 * Review: the form and the fields that are not personal.
	 *
	 * @param int $object_id Submission identifier.
	 */
	public function preview( int $object_id ): ?Preview {
		$fields = $this->stored_fields( $object_id );
		if ( null === $fields ) {
			return null;
		}
		return new Preview(
			'' === $fields['title'] ? __( 'Ninja Forms', 'sortcapy' ) : FormField::text( $fields['title'] ),
			$this->excerpt( $fields['fields'] ),
			'',
			admin_url( 'admin.php?page=nf-submissions&form_id=' . $fields['form_id'] ),
			''
		);
	}

	/**
	 * A field of a submission (settings with type, label and key).
	 *
	 * @param array<mixed> $field Field settings.
	 * @param mixed        $value Value.
	 */
	private static function field( array $field, mixed $value ): FormField {
		$key = $field['key'] ?? $field['id'] ?? '';
		return new FormField(
			is_scalar( $key ) ? (string) $key : '',
			is_string( $field['label'] ?? null ) ? $field['label'] : '',
			is_string( $field['type'] ?? null ) ? $field['type'] : 'textbox',
			FormField::text( $value )
		);
	}

	/**
	 * A stored submission: its form, title and fields (meta `_field_{id}`,
	 * typed by `{prefix}nf3_fields`).
	 *
	 * @param int $object_id Submission identifier.
	 * @return array{form_id: int, title: string, fields: list<FormField>}|null
	 */
	private function stored_fields( int $object_id ): ?array {
		global $wpdb;
		$post = get_post( $object_id );
		if ( ! $post instanceof WP_Post || 'nf_sub' !== $post->post_type ) {
			return null;
		}
		$form_id = (int) get_post_meta( $object_id, '_form_id', true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Ninja Forms' own tables.
		$title = (string) $wpdb->get_var( $wpdb->prepare( "SELECT title FROM {$wpdb->prefix}nf3_forms WHERE id = %d", $form_id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Ninja Forms' own tables.
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT id, `key`, label, type FROM {$wpdb->prefix}nf3_fields WHERE parent_id = %d ORDER BY id ASC", $form_id ), ARRAY_A );
		$fields = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$fields[] = self::field( $row, get_post_meta( $object_id, '_field_' . (int) $row['id'], true ) );
		}
		return array(
			'form_id' => $form_id,
			'title'   => $title,
			'fields'  => $fields,
		);
	}

	/**
	 * Privacy: the submissions with a field equal to this e-mail address.
	 *
	 * @param string $email    E-mail address.
	 * @param int    $page     Page, from 1.
	 * @param int    $per_page Most identifiers returned.
	 * @return list<int>
	 */
	public function personal_objects( string $email, int $page, int $per_page ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Searched for the WordPress privacy tools only.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE p.post_type = 'nf_sub' AND m.meta_key LIKE %s AND m.meta_value = %s ORDER BY p.ID ASC LIMIT %d OFFSET %d", $wpdb->esc_like( '_field_' ) . '%', $email, max( 1, $per_page ), max( 0, $page - 1 ) * max( 1, $per_page ) ) );
		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Onboarding: submissions received over the period.
	 *
	 * @param int $days Days counted back from now.
	 */
	public function recent_count( int $days ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One count.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'nf_sub' AND post_date_gmt >= %s", gmdate( 'Y-m-d H:i:s', time() - max( 1, $days ) * DAY_IN_SECONDS ) ) );
	}
}
