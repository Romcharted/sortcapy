<?php
/**
 * What happens to one form entry.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\Forms;

/**
 * The outcome of a decision for a form entry: blocked as spam or delivered,
 * to which addresses, with which subject prefix, and the webhook to call.
 * Built by FormSource::routing(); the form Sources apply it to the plugin's
 * own notification e-mail.
 *
 * Labels (lot 17) add their name to the subject prefix ("[Urgent]
 * [Quote request]") and their addresses to the recipients, without
 * duplicates.
 */
final class Routing {

	/**
	 * Builds a routing.
	 *
	 * @param bool                 $block          Stop the entry as spam: no notification.
	 * @param string               $recipients     Addresses replacing the notification's ('' keeps them).
	 * @param string               $subject_prefix Prefix of the notification subject ('' for none).
	 * @param string               $webhook        URL called after delivery ('' for none).
	 * @param string|null          $category       Category applied, null when none was.
	 * @param array<string, float> $flags          Labels set: label id => probability.
	 * @param string               $also_to        Addresses added to the recipients by the labels.
	 */
	public function __construct(
		public readonly bool $block = false,
		public readonly string $recipients = '',
		public readonly string $subject_prefix = '',
		public readonly string $webhook = '',
		public readonly ?string $category = null,
		public readonly array $flags = array(),
		public readonly string $also_to = '',
	) {
	}

	/**
	 * The recipients of the notification meant for the site: the category's
	 * addresses instead of the form's own when it has some, then the labels'
	 * addresses, each one once (case-insensitive). The value keeps its shape
	 * (a list, or a comma-separated string) and is returned unchanged when
	 * nothing changes it; entries that are not addresses (a mail tag such as
	 * "{wp:admin_email}") are kept as they are.
	 *
	 * @param mixed $current Recipients set in the form plugin.
	 * @return mixed
	 */
	public function recipients( mixed $current ): mixed {
		$replace = $this->recipient_list();
		$extra   = self::addresses( $this->also_to );
		if ( array() === $replace && array() === $extra ) {
			return $current;
		}

		$list = $replace;
		if ( array() === $list ) {
			$raw  = is_array( $current ) ? $current : explode( ',', is_string( $current ) ? $current : '' );
			$list = array_values( array_filter( array_map( static fn ( $entry ): string => is_string( $entry ) ? trim( $entry ) : '', $raw ), static fn ( string $entry ): bool => '' !== $entry ) );
		}
		$seen = array_map( 'strtolower', $list );
		foreach ( $extra as $address ) {
			if ( ! in_array( strtolower( $address ), $seen, true ) ) {
				$list[] = $address;
				$seen[] = strtolower( $address );
			}
		}
		return is_array( $current ) ? $list : implode( ', ', $list );
	}

	/**
	 * The addresses replacing the notification's, as a list.
	 *
	 * @return list<string>
	 */
	public function recipient_list(): array {
		return self::addresses( $this->recipients );
	}

	/**
	 * Valid addresses of a comma-separated list.
	 *
	 * @param string $addresses Addresses.
	 * @return list<string>
	 */
	private static function addresses( string $addresses ): array {
		$list = array();
		foreach ( explode( ',', $addresses ) as $address ) {
			$address = sanitize_email( trim( $address ) );
			if ( '' !== $address && false !== is_email( $address ) ) {
				$list[] = $address;
			}
		}
		return $list;
	}

	/**
	 * The notification subject with the prefix, on one line: a line break
	 * in a subject would let a header be injected.
	 *
	 * @param string $subject Subject set in the form plugin.
	 */
	public function subject( string $subject ): string {
		$subject = '' === $this->subject_prefix ? $subject : $this->subject_prefix . ' ' . $subject;
		return trim( (string) preg_replace( '/[\r\n\t]+/', ' ', $subject ) );
	}
}
