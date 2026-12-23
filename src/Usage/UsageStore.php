<?php
/**
 * Consent to the anonymous usage statistics.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Usage;

/**
 * The choice of this site (`sortcapy_usage`): off until a person who manages
 * SortCapy turns it on. Each site of a network has its own.
 */
final class UsageStore {

	public const OPTION = 'sortcapy_usage';

	/**
	 * Answers to "How did you hear about SortCapy?"; '' is no answer.
	 */
	public const HEARD = array( '', 'wordpress_org', 'search', 'ai_assistant', 'article', 'social', 'video', 'friend', 'other' );

	/**
	 * Whether this site agreed to share its statistics.
	 */
	public function enabled(): bool {
		return true === ( $this->stored()['enabled'] ?? false );
	}

	/**
	 * How the person heard about SortCapy, '' without an answer.
	 */
	public function heard(): string {
		$heard = $this->stored()['heard'] ?? '';
		return is_string( $heard ) && in_array( $heard, self::HEARD, true ) ? $heard : '';
	}

	/**
	 * Stores the choice; null keeps a value.
	 *
	 * @param bool|null   $enabled Consent.
	 * @param string|null $heard   One of HEARD.
	 */
	public function save( ?bool $enabled, ?string $heard ): void {
		update_option(
			self::OPTION,
			array(
				'enabled' => $enabled ?? $this->enabled(),
				'heard'   => $heard ?? $this->heard(),
			),
			true
		);
	}

	/**
	 * The stored option.
	 *
	 * @return array<mixed>
	 */
	private function stored(): array {
		$stored = get_option( self::OPTION, array() );
		return is_array( $stored ) ? $stored : array();
	}
}
