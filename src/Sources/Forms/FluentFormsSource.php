<?php
/**
 * Fluent Forms Source.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\Forms;

use SortCapy\Db\DecisionRepository;
use SortCapy\Pipeline\Decision;
use SortCapy\Sources\Applied;
use SortCapy\Sources\Hook;
use SortCapy\Sources\Item;
use SortCapy\Sources\Preview;
use SortCapy\Sources\Requirement;
use SortCapy\Sources\SourceSettingsStore;

/**
 * Sorts Fluent Forms entries (hooks checked in Fluent Forms 6.2.17, see
 * docs/sources.md). Only the `fluentform/…` hooks are used, never the
 * deprecated `fluentform_…` ones.
 *
 * - Pre: filter `fluentform/filter_insert_data`
 *   (app/Services/Form/SubmissionHandlerService.php l. 235), before the
 *   entry is saved. A spam at or above the automatic threshold is saved with
 *   the status `spam` (Entries > Spam: nothing is lost) and
 *   `fluentform/global_notification_active_types` returns no feed for it, so
 *   no e-mail or integration runs. An entry Fluent Forms already marked
 *   spam is left alone.
 * - Post: `fluentform/submission_inserted` (l. 270), priority 5, before
 *   Fluent Forms queues its notifications (priority 10): the decision row
 *   exists when they run.
 * - Routing: Fluent Forms 6.2.17 sends e-mail notifications during the
 *   submission (EmailNotificationActions.php l. 24), but a site may queue
 *   them for a later request (`fluentform/notifying_async_email_notifications`).
 *   The e-mail filters `fluentform/email_to` and `fluentform/email_subject`
 *   get no entry identifier, so `fluentform/integration_notify_notifications`
 *   (priority 5) notes which entry is being notified and the decision is
 *   read back from the decisions table: routing works on both paths and
 *   SortCapy never forces e-mails to be synchronous. Only notifications sent
 *   to a fixed address ("sendTo.type" email) are rerouted.
 * - Entries live in `{prefix}fluentform_submissions`, which has no
 *   WordPress meta table: decisions are recorded without a meta mirror and
 *   reviewed on SortCapy > Review.
 */
final class FluentFormsSource extends FormSource {

	/**
	 * Entry being notified (set by integration_notify_notifications).
	 *
	 * @var int
	 */
	private int $notifying = 0;

	/**
	 * Builds the Source.
	 *
	 * @param SourceSettingsStore $settings  Source settings.
	 * @param PersonalData        $personal  Personal fields.
	 * @param Webhook             $webhook   Webhook queue.
	 * @param DecisionRepository  $decisions Decisions table (routing in a later request).
	 */
	public function __construct(
		SourceSettingsStore $settings,
		PersonalData $personal,
		Webhook $webhook,
		private DecisionRepository $decisions,
	) {
		parent::__construct( $settings, $personal, $webhook );
	}

	/**
	 * Identifier.
	 */
	public function id(): string {
		return 'fluentforms';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return __( 'Fluent Forms', 'sortcapy' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Sorts Fluent Forms entries: spam is kept in the Spam tab without notification, the others reach the right inbox.', 'sortcapy' );
	}

	/**
	 * Fluent Forms entries.
	 */
	public function object_type(): string {
		return 'fluentform';
	}

	/**
	 * Fluent Forms.
	 *
	 * @return list<Requirement>
	 */
	public function requires(): array {
		return array( new Requirement( 'constant', 'FLUENTFORM_VERSION', 'Fluent Forms' ) );
	}

	/**
	 * Hooks.
	 *
	 * @return list<Hook>
	 */
	public function hooks(): array {
		return array(
			new Hook( 'fluentform/filter_insert_data', Hook::PRE, 20, 1 ),
			new Hook( 'fluentform/submission_inserted', Hook::POST, 5, 3 ),
		);
	}

	/**
	 * Notification filters.
	 */
	public function boot(): void {
		add_filter( 'fluentform/global_notification_active_types', array( $this, 'filter_feeds' ), 20, 2 );
		add_action( 'fluentform/integration_notify_notifications', array( $this, 'note_entry' ), 5, 4 );
		add_filter( 'fluentform/email_to', array( $this, 'filter_recipients' ), 20, 4 );
		add_filter( 'fluentform/email_subject', array( $this, 'filter_subject' ), 20, 4 );
	}

	/**
	 * The site's forms.
	 *
	 * @return array<int|string, string>
	 */
	protected function list_forms(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fluent Forms' own table, a short list for the settings screen.
		$rows  = $wpdb->get_results( "SELECT id, title FROM {$wpdb->prefix}fluentform_forms ORDER BY id ASC LIMIT 200", ARRAY_A );
		$forms = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$forms[ (string) $row['id'] ] = (string) $row['title'];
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
			$form = $args[2] ?? null;
			if ( ! is_object( $form ) || ! isset( $form->id ) || ! is_numeric( $args[0] ?? null ) ) {
				return null;
			}
			return new Item(
				array(),
				'fluentforms:' . (int) $form->id,
				(int) $args[0],
				false,
				array(
					'form_id'    => (string) (int) $form->id,
					'form_title' => isset( $form->title ) && is_string( $form->title ) ? $form->title : '',
				)
			);
		}

		$data = $args[0] ?? null;
		if ( ! is_array( $data ) || ! is_numeric( $data['form_id'] ?? null ) || 'spam' === ( $data['status'] ?? '' ) ) {
			return null;
		}
		$form_id = (string) (int) $data['form_id'];
		if ( ! $this->watches( $form_id ) ) {
			return null;
		}
		$values = json_decode( is_string( $data['response'] ?? null ) ? $data['response'] : '', true );
		$form   = self::form( (int) $form_id );
		$state  = $this->state( $form['title'], self::fields( $form['inputs'], is_array( $values ) ? $values : array() ) );
		return array() === $state ? null : new Item( $state, 'fluentforms:' . $form_id, 0, false, array( 'form_id' => $form_id ) );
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
		$values = json_decode( $entry['response'], true );
		$form   = self::form( $entry['form_id'] );
		$state  = $this->state( $form['title'], self::fields( $form['inputs'], is_array( $values ) ? $values : array() ) );
		return array() === $state ? null : new Item( $state, 'fluentforms:' . $entry['form_id'], $object_id );
	}

	/**
	 * Pre stage: the insert data, with the status `spam` for a confident spam.
	 *
	 * @param Decision     $decision Decision.
	 * @param Item         $item     Item.
	 * @param array<mixed> $args     Hook arguments.
	 */
	public function apply( Decision $decision, Item $item, array $args ): Applied {
		$routing = $this->routing( $decision->status, $decision->label );
		$form_id = is_string( $item->context['form_id'] ?? null ) ? $item->context['form_id'] : '';
		$this->remember( $form_id, $routing );

		$data = $args[0] ?? null;
		if ( $routing->block && is_array( $data ) ) {
			$data['status'] = 'spam';
		}
		return new Applied( $data, self::action_of( $routing ) );
	}

	/**
	 * No notification or integration for a blocked entry.
	 *
	 * @param mixed $feeds   Active feed types.
	 * @param mixed $form_id Form identifier.
	 * @return mixed
	 */
	public function filter_feeds( $feeds, $form_id = null ) {
		$routing = is_numeric( $form_id ) ? $this->current( (string) (int) $form_id ) : null;
		return null !== $routing && $routing->block && $this->is_enabled() ? array() : $feeds;
	}

	/**
	 * Notes the entry an e-mail notification is about.
	 *
	 * @param mixed $feed      Notification feed.
	 * @param mixed $form_data Submitted data.
	 * @param mixed $entry     Entry.
	 * @param mixed $form      Form.
	 */
	public function note_entry( $feed = null, $form_data = null, $entry = null, $form = null ): void {
		$this->notifying = is_object( $entry ) && isset( $entry->id ) && is_numeric( $entry->id ) ? (int) $entry->id : 0;
	}

	/**
	 * Recipients of a notification sent to a fixed address.
	 *
	 * @param mixed $addresses    Addresses (list or comma-separated).
	 * @param mixed $notification Notification settings.
	 * @param mixed $data         Submitted data.
	 * @param mixed $form         Form.
	 * @return mixed
	 */
	public function filter_recipients( $addresses, $notification = null, $data = null, $form = null ) {
		$routing = $this->notified_routing( $notification );
		$list    = null === $routing ? array() : $routing->recipient_list();
		if ( array() === $list ) {
			return $addresses;
		}
		return is_array( $addresses ) ? $list : implode( ',', $list );
	}

	/**
	 * Subject of a notification sent to a fixed address.
	 *
	 * @param mixed $subject      Subject.
	 * @param mixed $notification Notification settings.
	 * @param mixed $data         Submitted data.
	 * @param mixed $form         Form.
	 * @return mixed
	 */
	public function filter_subject( $subject, $notification = null, $data = null, $form = null ) {
		$routing = $this->notified_routing( $notification );
		return null === $routing || ! is_string( $subject ) ? $subject : $routing->subject( $subject );
	}

	/**
	 * Routing of the entry being notified, for a notification sent to a
	 * fixed address; null otherwise.
	 *
	 * @param mixed $notification Notification settings.
	 */
	private function notified_routing( $notification ): ?Routing {
		if ( $this->notifying <= 0 || ! is_array( $notification ) || 'email' !== ( $notification['sendTo']['type'] ?? 'email' ) || ! $this->is_enabled() ) {
			return null;
		}
		$rows = $this->decisions->for_object( $this->object_type(), $this->notifying );
		$row  = array() === $rows ? null : $rows[ array_key_last( $rows ) ];
		if ( null === $row || $this->id() !== ( $row['source'] ?? '' ) ) {
			return null;
		}
		return $this->routing( (string) $row['status'], isset( $row['label'] ) && is_string( $row['label'] ) ? $row['label'] : null );
	}

	/**
	 * Later decision (after an outage): the e-mail is long gone, so only a
	 * confident spam is moved to the Spam tab, if nobody handled the entry.
	 *
	 * @param Decision $decision Decision.
	 * @param Item     $item     Item from load().
	 */
	public function apply_later( Decision $decision, Item $item ): ?string {
		$entry = self::entry( $item->object_id );
		if ( null === $entry ) {
			return null;
		}
		if ( $this->routing( $decision->status, $decision->label )->block && 'unread' === $entry['status'] ) {
			self::set_status( $item->object_id, 'spam' );
			return self::SPAM;
		}
		return self::DELIVER;
	}

	/**
	 * Review: spam goes to the Spam tab, anything else out of it.
	 *
	 * @param string $action    deliver or spam.
	 * @param int    $object_id Entry identifier.
	 */
	public function apply_review( string $action, int $object_id ): ?string {
		$entry = self::entry( $object_id );
		if ( null === $entry || ! in_array( $action, array( self::DELIVER, self::SPAM ), true ) ) {
			return null;
		}
		if ( self::SPAM === $action && 'spam' !== $entry['status'] ) {
			self::set_status( $object_id, 'spam' );
		} elseif ( self::DELIVER === $action && 'spam' === $entry['status'] ) {
			self::set_status( $object_id, 'unread' );
		}
		return $action;
	}

	/**
	 * Review: the reviewer must be allowed to see Fluent Forms entries.
	 *
	 * @param int $object_id Entry identifier.
	 */
	public function can_review( int $object_id ): bool {
		return parent::can_review( $object_id ) && ( current_user_can( 'fluentform_entries_viewer' ) || current_user_can( 'manage_options' ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Fluent Forms grants it to the roles allowed to see entries.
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
		$values = json_decode( $entry['response'], true );
		$form   = self::form( $entry['form_id'] );
		$states = array(
			'unread'  => __( 'Unread', 'sortcapy' ),
			'read'    => __( 'Read', 'sortcapy' ),
			'spam'    => __( 'Spam', 'sortcapy' ),
			'trashed' => __( 'Trash', 'sortcapy' ),
		);

		return new Preview(
			'' === $form['title'] ? __( 'Fluent Forms', 'sortcapy' ) : FormField::text( $form['title'] ),
			$this->excerpt( self::fields( $form['inputs'], is_array( $values ) ? $values : array() ) ),
			'',
			admin_url( 'admin.php?page=fluent_forms&route=entries&form_id=' . $entry['form_id'] . '#/entries/' . $object_id ),
			$states[ $entry['status'] ] ?? $entry['status']
		);
	}

	/**
	 * The fields of an entry, typed by the form's definition.
	 *
	 * @param array<string, array{element: string, label: string}> $inputs Inputs by name.
	 * @param array<mixed>                                         $values Submitted values by name.
	 * @return list<FormField>
	 */
	private static function fields( array $inputs, array $values ): array {
		$fields = array();
		foreach ( $values as $name => $value ) {
			$name     = (string) $name;
			$input    = $inputs[ $name ] ?? array(
				'element' => 'text',
				'label'   => '',
			);
			$fields[] = new FormField( $name, $input['label'], $input['element'], FormField::text( $value ) );
		}
		return $fields;
	}

	/**
	 * A form's title and inputs (name => element, label), read from its JSON
	 * definition: containers (columns, repeaters) are walked.
	 *
	 * @param int $form_id Form identifier.
	 * @return array{title: string, inputs: array<string, array{element: string, label: string}>}
	 */
	private static function form( int $form_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fluent Forms' own table, one row.
		$row    = $wpdb->get_row( $wpdb->prepare( "SELECT title, form_fields FROM {$wpdb->prefix}fluentform_forms WHERE id = %d", $form_id ), ARRAY_A );
		$row    = is_array( $row ) ? $row : array();
		$schema = json_decode( is_string( $row['form_fields'] ?? null ) ? $row['form_fields'] : '', true );
		$inputs = array();
		self::walk( is_array( $schema ) ? ( $schema['fields'] ?? array() ) : array(), $inputs );
		return array(
			'title'  => is_string( $row['title'] ?? null ) ? $row['title'] : '',
			'inputs' => $inputs,
		);
	}

	/**
	 * Collects the named inputs of a list of field definitions.
	 *
	 * @param mixed                                                $fields Field definitions.
	 * @param array<string, array{element: string, label: string}> $inputs Collected inputs.
	 */
	private static function walk( mixed $fields, array &$inputs ): void {
		if ( ! is_array( $fields ) ) {
			return;
		}
		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$name = $field['attributes']['name'] ?? null;
			if ( is_string( $name ) && '' !== $name ) {
				$label           = $field['settings']['admin_field_label'] ?? '';
				$label           = is_string( $label ) && '' !== $label ? $label : ( $field['settings']['label'] ?? '' );
				$inputs[ $name ] = array(
					'element' => is_string( $field['element'] ?? null ) ? $field['element'] : 'text',
					'label'   => is_string( $label ) ? $label : '',
				);
			}
			foreach ( (array) ( $field['columns'] ?? array() ) as $column ) {
				self::walk( is_array( $column ) ? ( $column['fields'] ?? array() ) : array(), $inputs );
			}
		}
	}

	/**
	 * A stored entry.
	 *
	 * @param int $object_id Entry identifier.
	 * @return array{form_id: int, status: string, response: string}|null
	 */
	private static function entry( int $object_id ): ?array {
		global $wpdb;
		if ( $object_id <= 0 ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fluent Forms' own table, one row.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT form_id, status, response FROM {$wpdb->prefix}fluentform_submissions WHERE id = %d", $object_id ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return null;
		}
		return array(
			'form_id'  => (int) $row['form_id'],
			'status'   => (string) $row['status'],
			'response' => (string) $row['response'],
		);
	}

	/**
	 * Changes an entry's status, as Fluent Forms' Entries screen does.
	 *
	 * @param int    $object_id Entry identifier.
	 * @param string $status    unread or spam.
	 */
	private static function set_status( int $object_id, string $status ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fluent Forms' own table; it has no API for this outside its admin controller.
		$wpdb->update(
			$wpdb->prefix . 'fluentform_submissions',
			array(
				'status'     => $status,
				'updated_at' => current_time( 'mysql' ),
			),
			array( 'id' => $object_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Privacy: the entries whose JSON response holds this e-mail address as a
	 * whole value (quoted, so a longer address does not match).
	 *
	 * @param string $email    E-mail address.
	 * @param int    $page     Page, from 1.
	 * @param int    $per_page Most identifiers returned.
	 * @return list<int>
	 */
	public function personal_objects( string $email, int $page, int $per_page ): array {
		global $wpdb;
		$quoted = (string) wp_json_encode( $email );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fluent Forms' own table, searched for the WordPress privacy tools only.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}fluentform_submissions WHERE response LIKE %s ORDER BY id ASC LIMIT %d OFFSET %d", '%' . $wpdb->esc_like( $quoted ) . '%', max( 1, $per_page ), max( 0, $page - 1 ) * max( 1, $per_page ) ) );
		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Onboarding: entries received over the period (created_at is local time).
	 *
	 * @param int $days Days counted back from now.
	 */
	public function recent_count( int $days ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fluent Forms' own table, one count.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}fluentform_submissions WHERE created_at >= %s", wp_date( 'Y-m-d H:i:s', time() - max( 1, $days ) * DAY_IN_SECONDS ) ) );
	}
}
