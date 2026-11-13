<?php
/**
 * PHPStan stubs: the parts of Contact Form 7 6.2.4.1, Flamingo 2.6.4, Ninja Forms 3.16.0 and
 * WPForms Lite 2.0.4 the form Sources use, copied from their signatures.
 * Fluent Forms is read through its tables and hooks only.
 *
 * Never loaded at runtime (phpstan.neon.dist scanFiles).
 *
 * @package SortCapy
 */

// phpcs:disable -- Third-party signatures, as declared by their plugins.

namespace {
	class WPCF7_ContactForm {
		/** @return list<WPCF7_ContactForm> */
		public static function find( $args = '' ) {}
		/** @return WPCF7_ContactForm|null */
		public static function get_instance( $post ) {}
		/** @return int */
		public function id() {}
		/** @return string */
		public function title() {}
		/** @return list<WPCF7_FormTag> */
		public function scan_form_tags( $cond = null ) {}
	}

	class WPCF7_FormTag {
		/** @var string */
		public $type = '';
		/** @var string */
		public $basetype = '';
		/** @var string */
		public $name = '';
	}

	class WPCF7_Submission {
		/** @return WPCF7_Submission|null */
		public static function get_instance( $contact_form = null, $options = '' ) {}
		/** @return WPCF7_ContactForm */
		public function get_contact_form() {}
		/** @return array<string, mixed>|mixed */
		public function get_posted_data( $name = '' ) {}
		/** @return string|null */
		public function get_posted_data_hash() {}
		/** @return void */
		public function add_spam_log( $data = '' ) {}
		/** @return array<string, mixed> */
		public function get_result() {}
		/** @return array<string, list<string>|string> */
		public function uploaded_files() {}
	}

	class WPCF7_Mail {
		/** @return string */
		public function name() {}
	}

	class Flamingo_Inbound_Message {
		const post_type   = 'flamingo_inbound';
		const spam_status = 'flamingo-spam';
		/** @var string */
		public $from_name = '';
		/** @var array<string, mixed>|string */
		public $fields = array();
		/** @var bool */
		public $spam = false;
		public function __construct( $post = null ) {}
		/** @return int */
		public function id() {}
		/** @return bool|null */
		public function spam() {}
		/** @return bool|null */
		public function unspam() {}
	}

	class WPForms_Process {
		/** @var array<int|string, array<string, string>> */
		public $errors = array();
	}

	function wpforms(): \WPForms\WPForms {}

	// Ninja Forms 3.16.0, includes/Abstracts/Action.php.
	abstract class NF_Abstracts_Action {
		/** @var string */
		protected $_name = '';
		/** @var string */
		protected $_nicename = '';
		/** @var string */
		protected $_section = 'installed';
		/** @var string */
		protected $_timing = 'normal';
		/** @var string */
		protected $_priority = '10';
		public function __construct() {}
		/**
		 * @param mixed $action_id
		 * @param mixed $form_id
		 * @param mixed $data
		 * @return mixed
		 */
		abstract public function process( $action_id, $form_id, $data );
	}
}

namespace WPForms {
	class WPForms {
		public function obj( string $name ): ?object {}
	}
}

// Formidable Forms 7.0.
namespace {
	class FrmForm {
		/** @return list<object>|object|null */
		public static function getAll( $where = array(), $order_by = '', $limit = '' ) {}
		/** @return object|null */
		public static function getOne( $id, $blog_id = false ) {}
	}

	class FrmField {
		/** @return list<object> */
		public static function get_all_for_form( $form_id, $limit = '', $inc_embed = 'exclude', $inc_repeat = 'include' ) {}
	}

	class FrmEntry {
		/** @return object|null */
		public static function getOne( $id, $meta = false ) {}
		/** @return void */
		public static function clear_cache() {}
	}

	class FrmSpamEntriesHelper {
		/** @return bool */
		public static function maybe_flag_submission( $form_id, $source, $reason = '' ) {}
		/** @return string */
		public static function get_flagged_source( $values ) {}
		/** @return bool */
		public static function try_set_status( $entry_id, $status ) {}
		/** @return false|int */
		public static function restore_from_spam( $entry_id ) {}
	}
}
