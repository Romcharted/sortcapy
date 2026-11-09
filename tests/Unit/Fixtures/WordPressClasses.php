<?php
/**
 * Minimal stand-ins for the WordPress classes the unit tests touch (no
 * WordPress is loaded in the unit suite).
 *
 * @package SortCapy
 */

declare(strict_types=1);

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public function __construct( public string $code = '', public string $message = '', public mixed $data = '' ) {}
		public function get_error_code(): string {
			return $this->code;
		}
		public function get_error_message(): string {
			return $this->message;
		}
		public function get_error_data(): mixed {
			return $this->data;
		}
	}
}

if ( ! class_exists( 'WP_Comment' ) ) {
	class WP_Comment {
		public string $comment_ID      = '0';
		public string $comment_post_ID = '0';
		public string $comment_parent  = '0';
		public string $comment_type    = 'comment';
		public function __construct( object $comment ) {
			foreach ( get_object_vars( $comment ) as $key => $value ) {
				$this->$key = $value;
			}
		}
	}
}
