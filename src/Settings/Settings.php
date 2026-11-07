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
use SortCapy\Privacy\Retention;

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
	 * Jev's list price, in USD per million input tokens (output is free).
	 */
	public const DEFAULT_PRICE = 0.042;

	/**
	 * Highest price accepted, in USD per million input tokens.
	 */
	public const MAX_PRICE = 100.0;

	/**
	 * Key of the uninstall choice in the option (read by uninstall.php).
	 */
	public const ERASE_ON_UNINSTALL = 'erase_on_uninstall';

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
	 * Unit price used for estimates, and for the cost of a request when the
	 * provider does not return one: USD per million input tokens.
	 */
	public function price(): float {
		return self::stored_price( $this->stored() );
	}

	/**
	 * Unit price in nanodollars per input token (0.042 $/M = 42).
	 */
	public static function nanos_per_token(): float {
		$stored = get_option( self::OPTION, array() );
		return self::stored_price( is_array( $stored ) ? $stored : array() ) * 1000;
	}

	/**
	 * Applies a partial update. Values are validated before anything is
	 * written.
	 *
	 * @param ProviderId|null          $provider New provider.
	 * @param string|null              $model    New model for that provider.
	 * @param array<string, bool>|null $privacy  Privacy options to change.
	 * @param float|null               $price    New unit price, USD per million input tokens.
	 * @throws \InvalidArgumentException When the model is not offered by the provider, or the price is out of range.
	 */
	public function update( ?ProviderId $provider = null, ?string $model = null, ?array $privacy = null, ?float $price = null ): void {
		$stored   = $this->stored();
		$provider = $provider ?? $this->provider();

		if ( null !== $price ) {
			if ( ! is_finite( $price ) || $price < 0 || $price > self::MAX_PRICE ) {
				throw new \InvalidArgumentException( __( 'The price must be a number between 0 and 100 dollars per million tokens.', 'sortcapy' ) );
			}
			$stored['price'] = round( $price, 6 );
		}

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
	 * Retention periods of the stored data.
	 */
	public function retention(): Retention {
		$retention = $this->stored()['retention'] ?? array();
		return Retention::from_array( is_array( $retention ) ? $retention : array() );
	}

	/**
	 * Whether the admin shows simulated data. Never true while a key exists,
	 * even if the option says so (a constant added in wp-config.php later).
	 */
	public function demo(): bool {
		return true === ( $this->stored()['demo'] ?? false ) && ! $this->keys->any();
	}

	/**
	 * Whether deleting the plugin erases everything it stored (the default).
	 * uninstall.php reads the same key without loading this class.
	 */
	public function erase_on_uninstall(): bool {
		return false !== ( $this->stored()[ self::ERASE_ON_UNINSTALL ] ?? true );
	}

	/**
	 * Applies a partial update of the data settings: retention, demo mode and
	 * uninstall behaviour. Values are validated before anything is written;
	 * an out-of-range period raises InvalidArgumentException (Retention).
	 *
	 * @param array<mixed>|null $retention Retention periods to change (raw_days, decision_days, feedback_days).
	 * @param bool|null         $demo      Turn the demo mode on or off.
	 * @param bool|null         $erase     Erase everything when the plugin is deleted.
	 * @throws DemoRefusedException When the demo mode is turned on while a key exists.
	 */
	public function update_data( ?array $retention = null, ?bool $demo = null, ?bool $erase = null ): void {
		$stored = $this->stored();
		if ( null !== $retention ) {
			$stored['retention'] = Retention::from_input( $retention, $this->retention() )->to_array();
		}
		if ( true === $demo && $this->keys->any() ) {
			throw new DemoRefusedException( __( 'The demo mode is only available while no API key is set. Delete the key first, or keep using SortCapy with real results.', 'sortcapy' ) );
		}
		if ( null !== $demo ) {
			$stored['demo'] = $demo;
		}
		if ( null !== $erase ) {
			$stored[ self::ERASE_ON_UNINSTALL ] = $erase;
		}
		update_option( self::OPTION, $stored, true );
	}

	/**
	 * Turns the demo mode off: called when a key is saved.
	 */
	public function leave_demo(): void {
		$stored = $this->stored();
		if ( ! empty( $stored['demo'] ) ) {
			$stored['demo'] = false;
			update_option( self::OPTION, $stored, true );
		}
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
	 * The stored unit price, or the list price.
	 *
	 * @param array<mixed> $stored Stored settings.
	 */
	private static function stored_price( array $stored ): float {
		$price = $stored['price'] ?? null;
		return is_numeric( $price ) && (float) $price >= 0 && (float) $price <= self::MAX_PRICE ? (float) $price : self::DEFAULT_PRICE;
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
