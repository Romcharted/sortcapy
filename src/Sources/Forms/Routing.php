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
 */
final class Routing {

	/**
	 * Builds a routing.
	 *
	 * @param bool        $block          Stop the entry as spam: no notification.
	 * @param string      $recipients     Addresses replacing the notification's ('' keeps them).
	 * @param string      $subject_prefix Prefix of the notification subject ('' for none).
	 * @param string      $webhook        URL called after delivery ('' for none).
	 * @param string|null $category       Category applied, null when none was.
	 */
	public function __construct(
		public readonly bool $block = false,
		public readonly string $recipients = '',
		public readonly string $subject_prefix = '',
		public readonly string $webhook = '',
		public readonly ?string $category = null,
	) {
	}

	/**
	 * The addresses replacing the notification's, as a list.
	 *
	 * @return list<string>
	 */
	public function recipient_list(): array {
		$list = array();
		foreach ( explode( ',', $this->recipients ) as $address ) {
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
