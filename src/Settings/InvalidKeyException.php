<?php
/**
 * Rejected API key.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Settings;

use InvalidArgumentException;

/**
 * The key cannot be stored: wrong format, or a wp-config.php constant
 * already defines it. The message is translated and safe to display (it
 * never contains the key).
 */
final class InvalidKeyException extends InvalidArgumentException {

	/**
	 * Builds the exception.
	 *
	 * @param string $message    Translated message.
	 * @param string $error_code Machine-readable code.
	 */
	public function __construct( string $message, public readonly string $error_code ) {
		parent::__construct( $message );
	}
}
