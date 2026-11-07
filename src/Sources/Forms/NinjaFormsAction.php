<?php
/**
 * The SortCapy action of Ninja Forms.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\Forms;

/**
 * A Ninja Forms action in the "normal" timing: it runs after the fields are
 * processed and before the core "late" actions, Store Submission and Email
 * (includes/Actions/Save.php, Email.php). NinjaFormsSource adds it to the
 * watched forms itself (`ninja_forms_submission_actions`), so nothing has to
 * be set up in the form builder.
 *
 * Its only job is to hand the submission to the pipeline: the filter
 * `sortcapy/ninja_forms/classify` is the pre-stage hook of the Source, whose
 * return value (with an error to refuse a spam) becomes the action's data.
 *
 * Loaded only when Ninja Forms defines NF_Abstracts_Action.
 */
final class NinjaFormsAction extends \NF_Abstracts_Action {

	public const TYPE = 'sortcapy';

	/**
	 * Builds the action. Ninja Forms registers action types on
	 * plugins_loaded; the parent constructor loads translated settings, so
	 * it runs on init, as for Ninja Forms' own Email action.
	 */
	public function __construct() {
		$this->_name     = self::TYPE;
		$this->_nicename = 'SortCapy';
		$this->_timing   = 'normal';
		$this->_priority = '1';
		$this->_section  = 'hidden';
		add_action( 'init', array( $this, 'load_settings_on_init' ) );
	}

	/**
	 * Loads the settings every action has (label, active).
	 */
	public function load_settings_on_init(): void {
		parent::__construct();
	}

	/**
	 * Classifies the submission.
	 *
	 * @param mixed $action_settings Action settings.
	 * @param mixed $form_id         Form identifier.
	 * @param mixed $data            Submission data.
	 * @return mixed
	 */
	public function process( $action_settings, $form_id, $data ) {
		/**
		 * Pre stage of the Ninja Forms Source (see NinjaFormsSource).
		 *
		 * @param array<mixed> $data    Submission data.
		 * @param int          $form_id Form identifier.
		 */
		return apply_filters( 'sortcapy/ninja_forms/classify', $data, (int) $form_id );
	}
}
