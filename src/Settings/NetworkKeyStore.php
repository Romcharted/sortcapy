<?php
/**
 * API keys of the network.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Settings;

use SortCapy\Jev\ProviderId;
use SortCapy\Jev\ProviderProfiles;

// Exception messages are translated plain text, escaped where rendered.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * One API key per provider for the whole network, entered by a super admin.
 *
 * Stored like a site's keys (ApiKeyStore), but in a network option and
 * encrypted with the network's subkey (Encryptor::SUBKEY_NETWORK): a value
 * copied into a site's option cannot be opened there. A site uses it only for
 * a provider it has no key of its own for (ApiKeyStore::source()).
 */
final class NetworkKeyStore {

	public const OPTION = 'sortcapy_network_api_keys';

	/**
	 * Encryption with the network's subkey. Built here, never taken from the
	 * container, whose Encryptor uses the sites' subkey.
	 *
	 * @var Encryptor
	 */
	private Encryptor $encryptor;

	/**
	 * Builds the store.
	 *
	 * @param ProviderProfiles $profiles Providers.
	 */
	public function __construct( private ProviderProfiles $profiles ) {
		$this->encryptor = new Encryptor( Encryptor::SUBKEY_NETWORK );
	}

	/**
	 * Whether the network stores a key for a provider (always false outside
	 * a multisite network).
	 *
	 * @param ProviderId $id Provider.
	 */
	public function has( ProviderId $id ): bool {
		return null !== $this->entry( $id );
	}

	/**
	 * Whether the network stores any key.
	 */
	public function any(): bool {
		return array() !== $this->entries();
	}

	/**
	 * The plaintext key, for the HTTP client only.
	 *
	 * @param ProviderId $id Provider.
	 * @throws DecryptionException When the stored key cannot be decrypted.
	 */
	public function key( ProviderId $id ): ?string {
		$entry = $this->entry( $id );
		return null === $entry ? null : $this->encryptor->decrypt( $entry['ciphertext'] );
	}

	/**
	 * Public description of the stored key: never the key itself.
	 *
	 * @param ProviderId $id Provider.
	 * @return array{fingerprint: string, status: string, updated_at: int}|null Null without a stored key.
	 */
	public function describe( ProviderId $id ): ?array {
		$entry = $this->entry( $id );
		if ( null === $entry ) {
			return null;
		}
		try {
			$this->encryptor->decrypt( $entry['ciphertext'] );
			$status = 'ok';
		} catch ( DecryptionException ) {
			$status = 'undecryptable';
		}
		return array(
			'fingerprint' => $entry['fingerprint'],
			'status'      => $status,
			'updated_at'  => $entry['updated_at'],
		);
	}

	/**
	 * Encrypts and stores a key for the network.
	 *
	 * @param ProviderId $id  Provider.
	 * @param string     $key Plaintext key.
	 * @throws InvalidKeyException When the key is malformed, the provider takes no key or a constant defines it.
	 */
	public function save( ProviderId $id, #[\SensitiveParameter] string $key ): void {
		$this->assert_writable( $id );
		$key = ApiKeyStore::validate( $key );

		$entries               = $this->entries();
		$entries[ $id->value ] = array(
			'ciphertext'  => $this->encryptor->encrypt( $key ),
			'fingerprint' => ApiKeyStore::fingerprint( $key ),
			'updated_at'  => time(),
		);
		update_site_option( self::OPTION, $entries );
	}

	/**
	 * Refuses a network key that could never be used: outside a network, for
	 * the WordPress AI connector, or when a wp-config.php constant already
	 * defines the key for every site.
	 *
	 * @param ProviderId $id Provider.
	 * @throws InvalidKeyException When the key cannot be stored for the network.
	 */
	public function assert_writable( ProviderId $id ): void {
		if ( ! is_multisite() ) {
			throw new InvalidKeyException( __( 'A network key needs WordPress Multisite.', 'sortcapy' ), 'sortcapy_not_multisite' );
		}
		if ( ProviderId::WpAiClient === $id ) {
			throw new InvalidKeyException( __( 'The WordPress AI connector uses the key saved in Settings > Connectors: SortCapy does not store one.', 'sortcapy' ), 'sortcapy_key_not_used' );
		}
		$profile = $this->profiles->get( $id );
		if ( null !== ApiKeyStore::constant_value( $profile ) ) {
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
	 * Removes the network key of a provider.
	 *
	 * @param ProviderId $id Provider.
	 */
	public function delete( ProviderId $id ): void {
		$entries = $this->entries();
		if ( ! isset( $entries[ $id->value ] ) ) {
			return;
		}
		unset( $entries[ $id->value ] );
		if ( array() === $entries ) {
			delete_site_option( self::OPTION );
			return;
		}
		update_site_option( self::OPTION, $entries );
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
	 * Every well-formed stored entry (none outside a network).
	 *
	 * @return array<string, array{ciphertext: string, fingerprint: string, updated_at: int}>
	 */
	private function entries(): array {
		if ( ! is_multisite() ) {
			return array();
		}
		return ApiKeyStore::parse_entries( get_site_option( self::OPTION, array() ) );
	}
}
