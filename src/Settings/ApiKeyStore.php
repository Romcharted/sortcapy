<?php
/**
 * API key storage.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Settings;

use SortCapy\Jev\ProviderId;
use SortCapy\Jev\ProviderProfile;
use SortCapy\Jev\ProviderProfiles;

// Exception messages are translated plain text, escaped where rendered.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * One API key per provider.
 *
 * 1. A constant in wp-config.php (SORTCAPY_OPENROUTER_API_KEY…) wins: the
 *    key never touches the database and the settings field is read-only.
 *    This is the recommended setup.
 * 2. Otherwise the key entered in the settings is encrypted (Encryptor) and
 *    stored in a non-autoloaded option that no REST route exposes.
 * 3. On a multisite network, a provider without either uses the key a super
 *    admin stored for the network (NetworkKeyStore): a site's own key always
 *    wins over it.
 *
 * Only a fingerprint (first 8 hex digits of SHA-256) is ever shown back. The
 * plaintext leaves this class only through key(), for the HTTP client.
 */
final class ApiKeyStore {

	public const OPTION = 'sortcapy_api_keys';

	/**
	 * Accepted keys: printable ASCII without spaces, 8 to 512 characters.
	 */
	private const KEY_PATTERN = '/^[\x21-\x7E]{8,512}$/';

	/**
	 * Builds the store.
	 *
	 * @param Encryptor        $encryptor Encryption.
	 * @param ProviderProfiles $profiles  Providers.
	 * @param NetworkKeyStore  $network   Keys of the network.
	 */
	public function __construct(
		private Encryptor $encryptor,
		private ProviderProfiles $profiles,
		private NetworkKeyStore $network,
	) {
	}

	/**
	 * The key from the wp-config.php constant, if defined.
	 *
	 * @param ProviderProfile $profile Provider.
	 */
	public function constant_key( ProviderProfile $profile ): ?string {
		return self::constant_value( $profile );
	}

	/**
	 * The key from the wp-config.php constant, if defined (it serves every
	 * site of a network).
	 *
	 * @param ProviderProfile $profile Provider.
	 */
	public static function constant_value( ProviderProfile $profile ): ?string {
		if ( '' === $profile->key_constant || ! defined( $profile->key_constant ) ) {
			return null;
		}
		$value = constant( $profile->key_constant );
		return is_string( $value ) && '' !== trim( $value ) ? trim( $value ) : null;
	}

	/**
	 * Where the key of a provider comes from.
	 *
	 * @param ProviderId $id Provider.
	 */
	public function source( ProviderId $id ): KeySource {
		if ( null !== $this->constant_key( $this->profiles->get( $id ) ) ) {
			return KeySource::Constant;
		}
		if ( null !== $this->entry( $id ) ) {
			return KeySource::Database;
		}
		return $this->network->has( $id ) ? KeySource::Network : KeySource::None;
	}

	/**
	 * Whether the site stores a key of its own for any provider: it then
	 * keeps its own provider choice instead of the network's.
	 */
	public function any_site_key(): bool {
		return array() !== $this->entries();
	}

	/**
	 * Whether any provider has a key: stored by the site or the network, or
	 * from a constant. The demo mode is refused as soon as one exists.
	 */
	public function any(): bool {
		foreach ( ProviderId::cases() as $id ) {
			if ( KeySource::None !== $this->source( $id ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The plaintext key, for the HTTP client only.
	 *
	 * @param ProviderId $id Provider.
	 * @throws DecryptionException When the stored key cannot be decrypted.
	 */
	public function key( ProviderId $id ): ?string {
		$constant = $this->constant_key( $this->profiles->get( $id ) );
		if ( null !== $constant ) {
			return $constant;
		}

		$entry = $this->entry( $id );
		if ( null !== $entry ) {
			return $this->encryptor->decrypt( $entry['ciphertext'] );
		}
		return $this->network->key( $id );
	}

	/**
	 * Public description of the key: never the key itself.
	 *
	 * @param ProviderId $id Provider.
	 * @return array{has_key: bool, source: string, constant_name: string, constant_defined: bool, fingerprint: string|null, status: string, updated_at: int|null}
	 */
	public function describe( ProviderId $id ): array {
		$profile  = $this->profiles->get( $id );
		$constant = $this->constant_key( $profile );
		$entry    = $this->entry( $id );

		$description = array(
			'has_key'          => false,
			'source'           => KeySource::None->value,
			'constant_name'    => $profile->key_constant,
			'constant_defined' => null !== $constant,
			'fingerprint'      => null,
			'status'           => 'missing',
			'updated_at'       => null,
		);

		if ( null !== $constant ) {
			return array(
				'has_key'     => true,
				'source'      => KeySource::Constant->value,
				'fingerprint' => self::fingerprint( $constant ),
				'status'      => 'ok',
			) + $description;
		}

		if ( null === $entry ) {
			$network = $this->network->describe( $id );
			if ( null === $network ) {
				return $description;
			}
			return array(
				'has_key'     => 'ok' === $network['status'],
				'source'      => KeySource::Network->value,
				'fingerprint' => $network['fingerprint'],
				'status'      => $network['status'],
				'updated_at'  => $network['updated_at'],
			) + $description;
		}

		try {
			$this->encryptor->decrypt( $entry['ciphertext'] );
			$status = 'ok';
		} catch ( DecryptionException ) {
			$status = 'undecryptable';
		}

		return array(
			'has_key'     => 'ok' === $status,
			'source'      => KeySource::Database->value,
			'fingerprint' => $entry['fingerprint'],
			'status'      => $status,
			'updated_at'  => $entry['updated_at'],
		) + $description;
	}

	/**
	 * Encrypts and stores a key.
	 *
	 * @param ProviderId $id  Provider.
	 * @param string     $key Plaintext key.
	 * @throws InvalidKeyException When the key is malformed or a constant defines it.
	 */
	public function save( ProviderId $id, #[\SensitiveParameter] string $key ): void {
		$this->assert_writable( $id );
		$key = self::validate( $key );

		$entries               = $this->entries();
		$entries[ $id->value ] = array(
			'ciphertext'  => $this->encryptor->encrypt( $key ),
			'fingerprint' => self::fingerprint( $key ),
			'updated_at'  => time(),
		);
		$this->write( $entries );
	}

	/**
	 * Refuses to store a key that a wp-config.php constant defines.
	 *
	 * @param ProviderId $id Provider.
	 * @throws InvalidKeyException When a constant defines the key.
	 */
	public function assert_writable( ProviderId $id ): void {
		if ( ProviderId::WpAiClient === $id ) {
			throw new InvalidKeyException( __( 'The WordPress AI connector uses the key saved in Settings > Connectors: SortCapy does not store one.', 'sortcapy' ), 'sortcapy_key_not_used' );
		}
		$profile = $this->profiles->get( $id );
		if ( null !== $this->constant_key( $profile ) ) {
			throw new InvalidKeyException(
				sprintf(
					/* translators: %s: PHP constant name. */
					__( 'This key is defined in wp-config.php (%s). Change it there.', 'sortcapy' ),
					$profile->key_constant
				),
				'sortcapy_key_defined_in_config'
			);
		}
	}

	/**
	 * Removes a key the site stored (neither a constant nor the network key is
	 * affected).
	 *
	 * @param ProviderId $id Provider.
	 */
	public function delete( ProviderId $id ): void {
		$entries = $this->entries();
		if ( isset( $entries[ $id->value ] ) ) {
			unset( $entries[ $id->value ] );
			$this->write( $entries );
		}
	}

	/**
	 * Checks the shape of a key and trims it.
	 *
	 * @param string $key Candidate key.
	 * @throws InvalidKeyException When it cannot be a key.
	 */
	public static function validate( #[\SensitiveParameter] string $key ): string {
		$key = trim( $key );
		if ( 1 !== preg_match( self::KEY_PATTERN, $key ) ) {
			throw new InvalidKeyException(
				__( 'This does not look like an API key: paste the whole key, without spaces.', 'sortcapy' ),
				'sortcapy_invalid_key'
			);
		}
		return $key;
	}

	/**
	 * Short, non-reversible identifier of a key: the first 8 hex digits of
	 * its SHA-256 hash. It reveals none of the key's characters.
	 *
	 * @param string $key Plaintext key.
	 */
	public static function fingerprint( #[\SensitiveParameter] string $key ): string {
		return substr( hash( 'sha256', $key ), 0, 8 );
	}

	/**
	 * The stored entry of a provider.
	 *
	 * @param ProviderId $id Provider.
	 * @return array{ciphertext: string, fingerprint: string, updated_at: int}|null
	 */
	private function entry( ProviderId $id ): ?array {
		return $this->entries()[ $id->value ] ?? null;
	}

	/**
	 * Every well-formed stored entry.
	 *
	 * @return array<string, array{ciphertext: string, fingerprint: string, updated_at: int}>
	 */
	private function entries(): array {
		return self::parse_entries( get_option( self::OPTION, array() ) );
	}

	/**
	 * Every well-formed entry of a stored option.
	 *
	 * @param mixed $stored Stored option.
	 * @return array<string, array{ciphertext: string, fingerprint: string, updated_at: int}>
	 */
	public static function parse_entries( mixed $stored ): array {
		if ( ! is_array( $stored ) ) {
			return array();
		}

		$entries = array();
		foreach ( ProviderId::values() as $provider ) {
			$entry = $stored[ $provider ] ?? null;
			if (
				is_array( $entry )
				&& isset( $entry['ciphertext'], $entry['fingerprint'] )
				&& is_string( $entry['ciphertext'] )
				&& is_string( $entry['fingerprint'] )
			) {
				$entries[ $provider ] = array(
					'ciphertext'  => $entry['ciphertext'],
					'fingerprint' => $entry['fingerprint'],
					'updated_at'  => isset( $entry['updated_at'] ) && is_int( $entry['updated_at'] ) ? $entry['updated_at'] : 0,
				);
			}
		}
		return $entries;
	}

	/**
	 * Writes the entries, never autoloaded.
	 *
	 * @param array<string, array{ciphertext: string, fingerprint: string, updated_at: int}> $entries Entries.
	 */
	private function write( array $entries ): void {
		if ( array() === $entries ) {
			delete_option( self::OPTION );
			return;
		}
		if ( false === get_option( self::OPTION, false ) ) {
			add_option( self::OPTION, $entries, '', false );
			return;
		}
		update_option( self::OPTION, $entries, false );
	}
}
