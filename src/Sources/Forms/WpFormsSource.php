<?php
/**
 * WPForms Source.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\Forms;

use SortCapy\Pipeline\Decision;
use SortCapy\Sources\Applied;
use SortCapy\Sources\Hook;
use SortCapy\Sources\Item;
use SortCapy\Sources\Requirement;

/**
 * Sorts WPForms messages (hooks checked in WPForms Lite 2.0.4,
 * includes/class-process.php, see docs/sources.md).
 *
 * - Pre: `wpforms_process` (l. 586), after WPForms' own checks. A spam at or
 *   above the automatic threshold gets a form error, as WPForms Lite does for
 *   its own anti-spam (it stores no spam entries): nothing is saved or sent,
 *   and the visitor reads a neutral message that names neither spam nor AI.
 *   The decision is recorded at once (Applied::$final), since WPForms stops
 *   there. A form that already has an error is left alone.
 * - Routing: `wpforms_entry_email_atts` (l. 2035), on notifications sent to
 *   a fixed address only: a notification whose "Send To" uses a field (the
 *   confirmation sent to the visitor) is left alone.
 * - Post: `wpforms_process_complete` (l. 1041), after the e-mails. WPForms
 *   Lite keeps no entries: the decision is a log row (object 0).
 */
final class WpFormsSource extends FormSource {

	/**
	 * Identifier.
	 */
	public function id(): string {
		return 'wpforms';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return __( 'WPForms', 'sortcapy' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Sorts WPForms messages: spam is refused with a neutral message, the others reach the right inbox. WPForms Lite keeps no entries, so decisions are logged but not reviewed.', 'sortcapy' );
	}

	/**
	 * WPForms Pro entries; WPForms Lite stores none.
	 */
	public function object_type(): string {
		return 'wpforms_entry';
	}

	/**
	 * WPForms (Lite or Pro).
	 *
	 * @return list<Requirement>
	 */
	public function requires(): array {
		return array( new Requirement( 'function', 'wpforms', 'WPForms' ) );
	}

	/**
	 * Hooks.
	 *
	 * @return list<Hook>
	 */
	public function hooks(): array {
		return array(
			new Hook( 'wpforms_process', Hook::PRE, 20, 3 ),
			new Hook( 'wpforms_process_complete', Hook::POST, 20, 4 ),
		);
	}

	/**
	 * Routes the notification e-mails.
	 */
	public function boot(): void {
		add_filter( 'wpforms_entry_email_atts', array( $this, 'filter_email' ), 20, 5 );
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
				'post_type'   => 'wpforms',
				'post_status' => 'publish',
				'numberposts' => 100,
				'orderby'     => 'ID',
				'order'       => 'ASC',
			)
		);
		foreach ( $posts as $post ) {
			$forms[ (string) $post->ID ] = $post->post_title;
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
		$fields    = $args[0] ?? null;
		$form_data = $args[2] ?? null;
		if ( ! is_array( $fields ) || ! is_array( $form_data ) || ! is_numeric( $form_data['id'] ?? null ) ) {
			return null;
		}
		$form_id = (string) (int) $form_data['id'];
		$title   = is_string( $form_data['settings']['form_title'] ?? null ) ? $form_data['settings']['form_title'] : '';

		if ( Hook::POST === $stage ) {
			return new Item(
				array(),
				'wpforms:' . $form_id,
				0,
				false,
				array(
					'form_id'    => $form_id,
					'form_title' => $title,
				)
			);
		}

		if ( ! $this->watches( $form_id ) || array() !== self::errors( $form_id ) ) {
			return null;
		}
		$state = $this->state( $title, self::fields( $fields ) );
		return array() === $state ? null : new Item( $state, 'wpforms:' . $form_id, 0, false, array( 'form_id' => $form_id ) );
	}

	/**
	 * Nothing is stored by WPForms Lite.
	 *
	 * @param int $object_id Entry identifier.
	 */
	public function load( int $object_id ): ?Item {
		return null;
	}

	/**
	 * Pre stage: a confident spam gets a neutral form error.
	 *
	 * @param Decision     $decision Decision.
	 * @param Item         $item     Item.
	 * @param array<mixed> $args     Hook arguments.
	 */
	public function apply( Decision $decision, Item $item, array $args ): Applied {
		$routing = $this->routing( $decision->status, $decision->label );
		$form_id = is_string( $item->context['form_id'] ?? null ) ? $item->context['form_id'] : '';
		$this->remember( $form_id, $routing );

		if ( ! $routing->block ) {
			return new Applied( null, self::DELIVER );
		}

		$process = self::process();
		if ( null !== $process ) {
			$process->errors[ (int) $form_id ]['header'] = self::refusal();
		}
		return new Applied( null, self::SPAM, true );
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
	 * Nothing to act on later: WPForms Lite keeps no entries.
	 *
	 * @param Decision $decision Decision.
	 * @param Item     $item     Item.
	 */
	public function apply_later( Decision $decision, Item $item ): ?string {
		return null;
	}

	/**
	 * A notification sent to a fixed address: recipients and subject.
	 *
	 * @param mixed $email           E-mail attributes (address, subject…).
	 * @param mixed $fields          Fields.
	 * @param mixed $entry           Raw submission.
	 * @param mixed $form_data       Form data and settings.
	 * @param mixed $notification_id Notification identifier.
	 * @return mixed
	 */
	public function filter_email( $email, $fields = null, $entry = null, $form_data = null, $notification_id = null ) {
		if ( ! is_array( $email ) || ! is_array( $form_data ) || ! is_numeric( $form_data['id'] ?? null ) ) {
			return $email;
		}
		$routing = $this->current( (string) (int) $form_data['id'] );
		if ( null === $routing || ! $this->is_enabled() ) {
			return $email;
		}

		// "Send To" built from a field ({field_id="2"}) goes to the visitor.
		$id     = is_scalar( $notification_id ) ? (string) $notification_id : '';
		$sendto = $form_data['settings']['notifications'][ $id ]['email'] ?? '';
		if ( ! is_string( $sendto ) || str_contains( $sendto, '{field_id' ) ) {
			return $email;
		}

		$recipients = $routing->recipient_list();
		if ( array() !== $recipients ) {
			$email['address'] = $recipients;
		}
		$email['subject'] = $routing->subject( is_string( $email['subject'] ?? null ) ? $email['subject'] : '' );
		return $email;
	}

	/**
	 * The fields of a submission (WPForms: id => {name, value, type}).
	 *
	 * @param array<mixed> $fields Processed fields.
	 * @return list<FormField>
	 */
	private static function fields( array $fields ): array {
		$list = array();
		foreach ( $fields as $id => $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$list[] = new FormField(
				'field_' . $id,
				is_string( $field['name'] ?? null ) ? $field['name'] : '',
				is_string( $field['type'] ?? null ) ? $field['type'] : 'text',
				FormField::text( $field['value'] ?? '' )
			);
		}
		return $list;
	}

	/**
	 * WPForms' form processor, whose public $errors stop a submission.
	 */
	private static function process(): ?\WPForms_Process {
		if ( ! function_exists( 'wpforms' ) ) {
			return null;
		}
		$process = wpforms()->obj( 'process' );
		return $process instanceof \WPForms_Process ? $process : null;
	}

	/**
	 * Errors already set on a form.
	 *
	 * @param string $form_id Form identifier.
	 * @return array<mixed>
	 */
	private static function errors( string $form_id ): array {
		$process = self::process();
		$errors  = null === $process ? null : ( $process->errors[ (int) $form_id ] ?? null );
		return is_array( $errors ) ? $errors : array();
	}
}
