<?php
/**
 * Authenticated encryption of secrets.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Settings;

use SodiumException;

// Exception messages are plain text for logs and WP-CLI, built from internal
// identifiers; they are never rendered as HTML.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Encrypts secrets stored in the database with libsodium's secretbox
 * (XSalsa20-Poly1305: confidential and authenticated, so any alteration is
 * detected), with a fresh random nonce for every value.
 *
 * The 32-byte key is derived, never stored:
 * 1. secret = SORTCAPY_ENCRYPTION_KEY when defined in wp-config.php,
 *    otherwise wp_salt( 'logged_in' ) (LOGGED_IN_KEY . LOGGED_IN_SALT);
 * 2. master = BLAKE2b-256( secret );
 * 3. key = crypto_kdf_derive_from_key( 32, subkey, context "sortcapy", master ),
 *    subkey 1 for the keys a site stores and 2 for the network's, so a value
 *    copied from one option to the other cannot be opened.
 *
 * Stored format: "sc1:" . base64( nonce ‖ ciphertext ). The version prefix
 * leaves room for a future format. Changing the salts makes stored values
 * unreadable: the site owner then enters the key again.
 */
final class Encryptor {

	public const PREFIX = 'sc1:';

	private const KDF_CONTEXT = 'sortcapy';

	/**
	 * Subkey of the keys a site stores.
	 */
	public const SUBKEY_SITE = 1;

	/**
	 * Subkey of the keys stored for the whole network.
	 */
	public const SUBKEY_NETWORK = 2;

	/**
	 * Builds the encryptor.
	 *
	 * @param int $subkey Subkey of the derived key: SUBKEY_SITE or SUBKEY_NETWORK.
	 */
	public function __construct( private int $subkey = self::SUBKEY_SITE ) {
	}

	/**
	 * Encrypts a value.
	 *
	 * @param string $plaintext Secret.
	 * @throws SodiumException When libsodium fails.
	 */
	public function encrypt( #[\SensitiveParameter] string $plaintext ): string {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$key   = $this->key();
		$box   = sodium_crypto_secretbox( $plaintext, $nonce, $key );
		self::wipe( $key );

		return self::PREFIX . base64_encode( $nonce . $box ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary ciphertext stored as text.
	}

	/**
	 * Decrypts a value produced by encrypt().
	 *
	 * @param string $payload Stored value.
	 * @throws DecryptionException When the value cannot be opened.
	 */
	public function decrypt( string $payload ): string {
		if ( ! str_starts_with( $payload, self::PREFIX ) ) {
			throw new DecryptionException( 'Unknown encrypted value format.' );
		}

		$raw = base64_decode( substr( $payload, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary ciphertext stored as text.
		if ( false === $raw || strlen( $raw ) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			throw new DecryptionException( 'Truncated encrypted value.' );
		}

		$nonce = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$box   = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );

		try {
			$key   = $this->key();
			$plain = sodium_crypto_secretbox_open( $box, $nonce, $key );
			self::wipe( $key );
		} catch ( SodiumException $e ) {
			throw new DecryptionException( 'The encrypted value could not be opened.', 0, $e );
		}

		if ( false === $plain ) {
			throw new DecryptionException( 'The encrypted value could not be opened: the security keys changed or the value was altered.' );
		}
		return $plain;
	}

	/**
	 * Whether the key comes from SORTCAPY_ENCRYPTION_KEY.
	 */
	public function uses_dedicated_key(): bool {
		return defined( 'SORTCAPY_ENCRYPTION_KEY' ) && is_string( SORTCAPY_ENCRYPTION_KEY ) && '' !== SORTCAPY_ENCRYPTION_KEY;
	}

	/**
	 * Derives the encryption key.
	 *
	 * @throws SodiumException When libsodium fails.
	 */
	private function key(): string {
		$secret = $this->uses_dedicated_key() ? (string) constant( 'SORTCAPY_ENCRYPTION_KEY' ) : wp_salt( 'logged_in' );
		$master = sodium_crypto_generichash( $secret, '', SODIUM_CRYPTO_KDF_KEYBYTES );
		$key    = sodium_crypto_kdf_derive_from_key( SODIUM_CRYPTO_SECRETBOX_KEYBYTES, $this->subkey, self::KDF_CONTEXT, $master );
		self::wipe( $master );
		return $key;
	}

	/**
	 * Erases a secret from memory when the sodium extension is loaded. The
	 * sodium_compat polyfill shipped with WordPress cannot do it and throws:
	 * the value is then simply released.
	 *
	 * @param string $secret Secret, overwritten in place.
	 * @param-out string|null $secret
	 */
	private static function wipe( string &$secret ): void {
		if ( ! extension_loaded( 'sodium' ) ) {
			return;
		}
		try {
			sodium_memzero( $secret );
		} catch ( SodiumException ) {
			return;
		}
	}
}
