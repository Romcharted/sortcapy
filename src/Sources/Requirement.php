<?php
/**
 * Something a Source needs on the site.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources;

use InvalidArgumentException;

// Exception messages are plain text built from internal identifiers.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * A class, function or constant that must exist, with the human name of the
 * plugin that provides it. Evaluated by the core, so a missing plugin greys
 * the Source out instead of breaking it.
 */
final class Requirement {

	public const KINDS = array( 'class', 'function', 'constant' );

	/**
	 * Declares a requirement.
	 *
	 * @param string $kind  class, function or constant.
	 * @param string $name  Symbol to look for.
	 * @param string $label Name shown to the site owner, e.g. "WooCommerce".
	 * @throws InvalidArgumentException When the kind is unknown.
	 */
	public function __construct(
		public readonly string $kind,
		public readonly string $name,
		public readonly string $label,
	) {
		if ( ! in_array( $kind, self::KINDS, true ) ) {
			throw new InvalidArgumentException( sprintf( 'Unknown requirement kind "%s".', $kind ) );
		}
	}

	/**
	 * Whether the symbol exists right now.
	 */
	public function is_met(): bool {
		return match ( $this->kind ) {
			'class'    => class_exists( $this->name ),
			'function' => function_exists( $this->name ),
			default    => defined( $this->name ),
		};
	}

	/**
	 * Sentence shown when the requirement is missing.
	 */
	public function message(): string {
		return sprintf(
			/* translators: %s: plugin name, e.g. WooCommerce. */
			__( 'Requires %s. Install and activate it to use this integration.', 'sortcapy' ),
			$this->label
		);
	}
}
