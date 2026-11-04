<?php
/**
 * Plugin settings.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Settings;

use SortCapy\Jev\Connection;
use SortCapy\Jev\ErrorKind;
use SortCapy\Jev\JevException;
use SortCapy\Jev\Privacy;
use SortCapy\Jev\ProviderId;
use SortCapy\Jev\ProviderProfile;
use SortCapy\Jev\ProviderProfiles;

// Exception messages are translated plain text, escaped where rendered.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Provider, model per provider and privacy options, in one small autoloaded
 * option. Keys live in ApiKeyStore, never here.
 */
final class Settings {

	public const OPTION = 'sortcapy_settings';

	/**
	 * Provider used until the site owner picks one: no waitlist, one key.
	 */
	public const DEFAULT_PROVIDER = ProviderId::OpenRouter;

	/**
	 * Builds the settings.
	 *
	 * @param ProviderProfiles $profiles Providers.
	 * @param ApiKeyStore      $keys     Keys.
	 */
	public function __construct(
		private ProviderProfiles $profiles,
		private ApiKeyStore $keys,
	) {
	}

	/**
	 * Selected provider.
	 */
	public function provider(): ProviderId {
		$stored = $this->stored()['provider'] ?? null;
		return ( is_string( $stored ) ? ProviderId::tryFrom( $stored ) : null ) ?? self::DEFAULT_PROVIDER;
	}

	/**
	 * Model selected for a provider (its pinned default when unset or no
	 * longer offered).
	 *
	 * @param ProviderId $id Provider.
	 */
	public function model( ProviderId $id ): string {
		$profile = $this->profiles->get( $id );
		$models  = $this->stored()['models'] ?? array();
		$model   = is_array( $models ) ? ( $models[ $id->value ] ?? null ) : null;
		return is_string( $model ) && $profile->supports_model( $model ) ? $model : $profile->default_model();
	}

	/**
	 * Privacy options.
	 */
	public function privacy(): Privacy {
		$privacy = $this->stored()['privacy'] ?? array();
		return Privacy::from_array( is_array( $privacy ) ? $privacy : array() );
	}

	/**
	 * Applies a partial update. Values are validated before anything is
	 * written.
	 *
	 * @param ProviderId|null          $provider New provider.
	 * @param string|null              $model    New model for that provider.
	 * @param array<string, bool>|null $privacy  Privacy options to change.
	 * @throws \InvalidArgumentException When the model is not offered by the provider.
	 */
	public function update( ?ProviderId $provider = null, ?string $model = null, ?array $privacy = null ): void {
		$stored   = $this->stored();
		$provider = $provider ?? $this->provider();

		$models = array();
		foreach ( ProviderId::cases() as $id ) {
			$models[ $id->value ] = $this->model( $id );
		}
		if ( null !== $model ) {
			if ( ! $this->profiles->get( $provider )->supports_model( $model ) ) {
				throw new \InvalidArgumentException( __( 'This model is not available for the selected provider.', 'sortcapy' ) );
			}
			$models[ $provider->value ] = $model;
		}

		$current = $this->privacy()->to_array();
		foreach ( $privacy ?? array() as $name => $value ) {
			if ( array_key_exists( $name, $current ) ) {
				$current[ $name ] = (bool) $value;
			}
		}

		$stored['provider'] = $provider->value;
		$stored['models']   = $models;
		$stored['privacy']  = $current;
		update_option( self::OPTION, $stored, true );
	}

	/**
	 * Everything needed to call a provider.
	 *
	 * @param ProviderId|null $provider Provider (the selected one by default).
	 * @param string|null     $model    Model (the provider's selected one by default).
	 * @param string|null     $api_key  Key to use instead of the stored one (key test).
	 * @throws JevException             When no usable key exists.
	 * @throws \InvalidArgumentException When the model is not offered by the provider.
	 */
	public function connection( ?ProviderId $provider = null, ?string $model = null, #[\SensitiveParameter] ?string $api_key = null ): Connection {
		$provider = $provider ?? $this->provider();
		$profile  = $this->profiles->get( $provider );

		if ( null !== $model && ! $profile->supports_model( $model ) ) {
			throw new \InvalidArgumentException( __( 'This model is not available for the selected provider.', 'sortcapy' ) );
		}

		if ( null === $api_key ) {
			try {
				$api_key = $this->keys->key( $provider );
			} catch ( DecryptionException ) {
				throw new JevException( ErrorKind::KeyUnreadable, $profile->label );
			}
		}
		if ( null === $api_key || '' === $api_key ) {
			throw new JevException( ErrorKind::NotConfigured, $profile->label );
		}

		return new Connection( $profile, $model ?? $this->model( $provider ), $this->privacy(), $api_key );
	}

	/**
	 * The profile of a provider (the selected one by default).
	 *
	 * @param ProviderId|null $provider Provider.
	 */
	public function connection_profile( ?ProviderId $provider = null ): ProviderProfile {
		return $this->profiles->get( $provider ?? $this->provider() );
	}

	/**
	 * Raw stored array.
	 *
	 * @return array<mixed>
	 */
	private function stored(): array {
		$stored = get_option( self::OPTION, array() );
		return is_array( $stored ) ? $stored : array();
	}
}
