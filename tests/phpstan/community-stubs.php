<?php
/**
 * PHPStan stubs: the parts of bbPress 2.6.21 and BuddyPress 14.5.4 the
 * community Sources use, copied from their signatures.
 *
 * Never loaded at runtime (phpstan.neon.dist scanFiles).
 *
 * @package SortCapy
 */

// phpcs:disable -- Third-party signatures, as declared by their plugins.

namespace {
	/** @return string */
	function bbp_get_topic_post_type() {}
	/** @return string */
	function bbp_get_reply_post_type() {}
	/** @return string */
	function bbp_get_topic_tag_tax_id() {}
	/** @return string */
	function bbp_get_spam_status_id() {}
	/** @return string */
	function bbp_get_pending_status_id() {}
	/**
	 * @param array<string, string> $anonymous_data
	 * @return bool
	 */
	function bbp_check_for_moderation( $anonymous_data = array(), $author_id = 0, $title = '', $content = '', $strict = false ) {}
	/** @return int|false|null */
	function bbp_spam_topic( $topic_id = 0 ) {}
	/** @return int|false|null */
	function bbp_unspam_topic( $topic_id = 0 ) {}
	/** @return int|false|null */
	function bbp_approve_topic( $topic_id = 0 ) {}
	/** @return int|false|null */
	function bbp_unapprove_topic( $topic_id = 0 ) {}
	/** @return int|false|null */
	function bbp_spam_reply( $reply_id = 0 ) {}
	/** @return int|false|null */
	function bbp_unspam_reply( $reply_id = 0 ) {}
	/** @return int|false|null */
	function bbp_approve_reply( $reply_id = 0 ) {}
	/** @return int|false|null */
	function bbp_unapprove_reply( $reply_id = 0 ) {}

	class BuddyPress {
		/** @var \stdClass */
		public $activity;
		/** @var \stdClass */
		public $members;
	}

	/** @return BuddyPress */
	function buddypress() {}

	class BP_Activity_Activity {
		/** @var int|null */
		public $id;
		/** @var int */
		public $item_id;
		/** @var int */
		public $secondary_item_id;
		/** @var int */
		public $user_id;
		/** @var string */
		public $primary_link;
		/** @var string|false */
		public $component;
		/** @var string */
		public $type;
		/** @var string */
		public $action;
		/** @var string */
		public $content;
		/** @var string */
		public $date_recorded;
		/** @var int */
		public $hide_sitewide;
		/** @var int */
		public $is_spam;
		/** @var \WP_Error */
		public $errors;
		/** @var string */
		public $error_type;
		/** @param int|false $id */
		public function __construct( $id = false ) {}
		/** @return \WP_Error|bool */
		public function save() {}
	}

	/** @return int|false|\WP_Error */
	function bp_activity_add( $args = '' ) {}
	/** @return void */
	function bp_activity_mark_as_spam( BP_Activity_Activity &$activity, $source = 'by_a_person' ) {}
	/** @return void */
	function bp_activity_mark_as_ham( BP_Activity_Activity &$activity, $source = 'by_a_person' ) {}
	/** @return mixed */
	function bp_activity_get_meta( $activity_id = 0, $meta_key = '', $single = true ) {}
	/** @return int|bool */
	function bp_activity_update_meta( $activity_id, $meta_key, $meta_value, $prev_value = '' ) {}
	/** @return bool */
	function bp_activity_delete_meta( $activity_id, $meta_key = '', $meta_value = '', $delete_all = false ) {}
	/** @return mixed */
	function bp_get_user_meta( $user_id, $key, $single = false ) {}
	/** @return bool */
	function bp_delete_user_meta( $user_id, $key, $value = '' ) {}

	class BP_Groups_Group {
		/** @var int */
		public $id;
		/** @var string */
		public $name;
		/** @var string */
		public $status;
	}

	/** @return BP_Groups_Group */
	function groups_get_group( $group_id ) {}

	class BP_Signup {
		/** @var int */
		public $signup_id;
		/** @var string */
		public $user_login;
		/** @var string */
		public $user_email;
		/** @var string */
		public $registered;
		/** @var int */
		public $active;
		/** @var string */
		public $activation_key;
		/** @var array<string, mixed> */
		public $meta;
		/** @param int $signup_id */
		public function __construct( $signup_id = 0 ) {}
		/**
		 * @param array<string, mixed> $args
		 * @return array{signups: list<BP_Signup>, total: int}
		 */
		public static function get( $args = array() ) {}
		/**
		 * @param array<string, mixed> $args
		 * @return int|false
		 */
		public static function update( $args = array() ) {}
		/**
		 * @param list<int> $signup_ids
		 * @return array<string, mixed>|false
		 */
		public static function resend( $signup_ids = array() ) {}
	}

	class BP_Email {
	}
}
