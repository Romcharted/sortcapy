<?php
/**
 * Decryption failure.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Settings;

use RuntimeException;

/**
 * The stored ciphertext cannot be opened: the WordPress salts (or
 * SORTCAPY_ENCRYPTION_KEY) changed, or the value was altered.
 */
final class DecryptionException extends RuntimeException {
}
