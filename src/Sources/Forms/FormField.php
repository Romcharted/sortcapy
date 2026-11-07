<?php
/**
 * One submitted form field.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\Forms;

/**
 * A field of a form entry, whatever the form plugin: its name, the label the
 * site owner gave it, its type in that plugin (email, tel, textarea,
 * input_email…) and its value as plain text (lists joined with commas).
 */
final class FormField {

	/**
	 * Builds a field.
	 *
	 * @param string $name  Field name or identifier in the form plugin.
	 * @param string $label Label shown to visitors ('' when the plugin has none).
	 * @param string $type  Field type in the form plugin.
	 * @param string $value Submitted value, plain text.
	 */
	public function __construct(
		public readonly string $name,
		public readonly string $label,
		public readonly string $type,
		public readonly string $value,
	) {
	}

	/**
	 * Plain text of a submitted value: arrays (checkboxes, name parts) are
	 * flattened and joined, markup and extra spaces removed.
	 *
	 * @param mixed $value Submitted value.
	 */
	public static function text( mixed $value ): string {
		if ( is_array( $value ) ) {
			$parts = array();
			array_walk_recursive(
				$value,
				static function ( $item ) use ( &$parts ): void {
					if ( is_scalar( $item ) && '' !== trim( (string) $item ) ) {
						$parts[] = (string) $item;
					}
				}
			);
			$value = implode( ', ', $parts );
		}
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$text = wp_strip_all_tags( html_entity_decode( (string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		return trim( (string) preg_replace( '/[ \t]+/u', ' ', $text ) );
	}
}
