<?php
/**
 * Provider and model of the network key.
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
 * What a super admin chose for the whole network: the provider, the model
 * of each provider and the account identifier of a provider that needs one,
 * in the network option `sortcapy_network_settings`.
 *
 * A site without a key of its own follows this provider and its model
 * (Settings::provider()), as long as the network has a key for it: stored
 * for the network or defined in wp-config.php.
 */
final class NetworkSettings {

	public const OPTION = 'sortcapy_network_settings';

	/**
	 * Builds the settings.
	 *
	 * @param ProviderProfiles $profiles Providers.
	 * @param NetworkKeyStore  $keys     Keys of the network.
	 */
	public function __construct(
		private ProviderProfiles $profiles,
		private NetworkKeyStore $keys,
	) {
	}

	/**
	 * The provider the super admin selected (the default one until then).
	 */
	public function selected(): ProviderId {
		$provider = $this->stored()['provider'] ?? null;
		$id       = is_string( $provider ) ? ProviderId::tryFrom( $provider ) : null;
		return null === $id || ProviderId::WpAiClient === $id ? Settings::DEFAULT_PROVIDER : $id;
	}

	/**
	 * The provider sites without a key of their own follow: the selected one,
	 * on a network that has a key for it. Null otherwise.
	 */
	public function provider(): ?ProviderId {
		if ( ! is_multisite() ) {
			return null;
		}
		$id = $this->selected();
		if ( $this->keys->has( $id ) || null !== ApiKeyStore::constant_value( $this->profiles->get( $id ) ) ) {
			return $id;
		}
		return null;
	}

	/**
	 * The model selected for a provider (its pinned default when unset).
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
	 * The account identifier stored for a provider (a wp-config.php
	 * constant is read first by Settings and connection()).
	 *
	 * @param ProviderId $id Provider.
	 */
	public function account_id( ProviderId $id ): ?string {
		$accounts = $this->stored()['accounts'] ?? array();
		$account  = is_array( $accounts ) ? ( $accounts[ $id->value ] ?? null ) : null;
		return is_string( $account ) && ProviderProfile::is_account_id( $account ) ? $account : null;
	}

	/**
	 * The account identifier from a wp-config.php constant, if valid.
	 *
	 * @param ProviderProfile $profile Provider.
	 */
	public static function constant_account( ProviderProfile $profile ): ?string {
		if ( null === $profile->account_constant || ! defined( $profile->account_constant ) ) {
			return null;
		}
		$value = constant( $profile->account_constant );
		$value = is_string( $value ) ? strtolower( trim( $value ) ) : '';
		return ProviderProfile::is_account_id( $value ) ? $value : null;
	}

	/**
	 * The connection of the network key, for its test: the default privacy
	 * options, without the gateway's zero data retention routing for a model
	 * served outside it, as sites that follow the network send it.
	 *
	 * @param ProviderId|null $provider Provider (the selected one by default).
	 * @param string|null     $model    Model (the provider's network model by default).
	 * @param string|null     $api_key  Key to use instead of the stored one.
	 * @param string|null     $account  Account identifier to use instead of the stored one.
	 * @throws JevException             When no usable key or account identifier exists.
	 * @throws \InvalidArgumentException When the provider takes no key, the model is not offered, or the account identifier is malformed.
	 */
	public function connection( ?ProviderId $provider = null, ?string $model = null, #[\SensitiveParameter] ?string $api_key = null, ?string $account = null ): Connection {
		$provider = $provider ?? $this->selected();
		if ( ProviderId::WpAiClient === $provider ) {
			throw new \InvalidArgumentException( __( 'The WordPress AI connector is chosen on each site: it cannot serve the network.', 'sortcapy' ) );
		}
		$profile = $this->profiles->get( $provider );
		$model   = $model ?? $this->model( $provider );
		if ( ! $profile->supports_model( $model ) ) {
			throw new \InvalidArgumentException( __( 'This model is not available for the selected provider.', 'sortcapy' ) );
		}

		if ( null === $api_key ) {
			try {
				$api_key = ApiKeyStore::constant_value( $profile ) ?? $this->keys->key( $provider );
			} catch ( DecryptionException ) {
				throw new JevException( ErrorKind::KeyUnreadable, $profile->label );
			}
		}
		if ( null === $api_key || '' === $api_key ) {
			throw new JevException( ErrorKind::NotConfigured, $profile->label );
		}

		if ( null !== $account ) {
			$account = strtolower( trim( $account ) );
			if ( ! ProviderProfile::is_account_id( $account ) ) {
				throw new \InvalidArgumentException( __( 'The account ID is the 32 characters (0-9, a-f) shown in the Cloudflare dashboard.', 'sortcapy' ) );
			}
		}
		$account = $account ?? self::constant_account( $profile ) ?? $this->account_id( $provider );
		if ( $profile->needs_account() && null === $account ) {
			throw new JevException( ErrorKind::NotConfigured, $profile->label, 0, JevException::ACCOUNT_MISSING );
		}

		$privacy = Settings::privacy_for( new Privacy(), $profile, $profile->model( $model ) );
		return new Connection( $profile, $model, $privacy, $api_key, $account ?? '' );
	}

	/**
	 * Saves the provider, its model and its account identifier.
	 *
	 * @param ProviderId|null $provider   New provider (the selected one by default).
	 * @param string|null     $model      New model of that provider.
	 * @param string|null     $account_id New account identifier of that provider ('' removes it).
	 * @throws \InvalidArgumentException When the provider takes no key, the model is not offered or the account identifier is malformed.
	 */
	public function update( ?ProviderId $provider = null, ?string $model = null, ?string $account_id = null ): void {
		$provider = $provider ?? $this->selected();
		if ( ProviderId::WpAiClient === $provider ) {
			throw new \InvalidArgumentException( __( 'The WordPress AI connector is chosen on each site: it cannot serve the network.', 'sortcapy' ) );
		}
		$profile = $this->profiles->get( $provider );
		$stored  = $this->stored();

		$models = isset( $stored['models'] ) && is_array( $stored['models'] ) ? $stored['models'] : array();
		if ( null !== $model ) {
			if ( ! $profile->supports_model( $model ) ) {
				throw new \InvalidArgumentException( __( 'This model is not available for the selected provider.', 'sortcapy' ) );
			}
			$models[ $provider->value ] = $model;
		}
		// Saved with the provider: a new default never changes it later.
		$models[ $provider->value ] ??= $profile->default_model();

		$accounts = isset( $stored['accounts'] ) && is_array( $stored['accounts'] ) ? $stored['accounts'] : array();
		if ( null !== $account_id ) {
			$account_id = strtolower( trim( $account_id ) );
			if ( '' === $account_id ) {
				unset( $accounts[ $provider->value ] );
			} elseif ( ! $profile->needs_account() || ! ProviderProfile::is_account_id( $account_id ) ) {
				throw new \InvalidArgumentException( __( 'The account ID is the 32 characters (0-9, a-f) shown in the Cloudflare dashboard.', 'sortcapy' ) );
			} else {
				$accounts[ $provider->value ] = $account_id;
			}
		}

		update_site_option(
			self::OPTION,
			array(
				'provider' => $provider->value,
				'models'   => $models,
				'accounts' => $accounts,
			)
		);
	}

	/**
	 * Stores models for a network that has a key but never stored the model
	 * of its provider, so that it does not follow a new default.
	 *
	 * @param array<string, string> $models Model per provider.
	 */
	public function pin_models( array $models ): void {
		$provider = $this->provider();
		$stored   = $this->stored();
		$own      = isset( $stored['models'] ) && is_array( $stored['models'] ) ? $stored['models'] : array();
		if ( null === $provider || isset( $own[ $provider->value ] ) ) {
			return;
		}
		$stored['provider'] = $provider->value;
		$stored['models']   = $own + $models;
		update_site_option( self::OPTION, $stored );
	}

	/**
	 * Raw stored array (empty outside a network).
	 *
	 * @return array<mixed>
	 */
	private function stored(): array {
		if ( ! is_multisite() ) {
			return array();
		}
		$stored = get_site_option( self::OPTION, array() );
		return is_array( $stored ) ? $stored : array();
	}
}
