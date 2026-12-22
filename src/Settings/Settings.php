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
use SortCapy\Jev\Model;
use SortCapy\Jev\ModelFamily;
use SortCapy\Jev\Privacy;
use SortCapy\Jev\ProviderId;
use SortCapy\Jev\ProviderProfile;
use SortCapy\Jev\ProviderProfiles;
use SortCapy\Providers\WpAiClientProvider;
use SortCapy\Privacy\Retention;

// Exception messages are translated plain text, escaped where rendered.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Provider, model per provider, account identifiers, prices per model and
 * privacy options, in one small autoloaded option. Keys live in ApiKeyStore,
 * never here.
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
	public const DEFAULT_PRICE = ProviderProfiles::JEV_PRICE;

	/**
	 * Highest price accepted, in USD per million input tokens.
	 */
	public const MAX_PRICE = 100.0;

	/**
	 * Key of the uninstall choice in the option (read by uninstall.php).
	 */
	public const ERASE_ON_UNINSTALL = 'erase_on_uninstall';

	/**
	 * Setting that lets the WordPress AI connector act on its own:
	 * off by default, its decisions stay suggestions (DecisionPolicy::cap()).
	 */
	public const CONNECTOR_ACTS_ALONE = 'connector_acts_alone';

	/**
	 * Builds the settings.
	 *
	 * @param ProviderProfiles   $profiles  Providers.
	 * @param ApiKeyStore        $keys      Keys.
	 * @param WpAiClientProvider $connector The WordPress AI connector.
	 * @param NetworkSettings    $network   Provider and models of the network key.
	 */
	public function __construct(
		private ProviderProfiles $profiles,
		private ApiKeyStore $keys,
		private WpAiClientProvider $connector,
		private NetworkSettings $network,
	) {
	}

	/**
	 * Selected provider.
	 *
	 * - A key of the site's own always wins over the WordPress AI connector:
	 *   one added later (a wp-config.php constant, WP-CLI) is used instead.
	 *   The network key does not: choosing the connector is the site's call.
	 * - On a network, a site that stores no key of its own follows the
	 *   network's provider, unless a constant defines the key of the
	 *   provider it selected.
	 */
	public function provider(): ProviderId {
		$provider = self::stored_provider( $this->stored() );
		if ( ProviderId::WpAiClient === $provider ) {
			foreach ( ProviderId::cases() as $id ) {
				$source = $this->keys->source( $id );
				if ( KeySource::Constant === $source || KeySource::Database === $source ) {
					return $id;
				}
			}
			return $provider;
		}
		if ( $this->uses_network_provider( $provider ) ) {
			return $this->network->provider() ?? $provider;
		}
		return $provider;
	}

	/**
	 * Whether the site follows the network's provider and model.
	 */
	public function follows_network(): bool {
		$provider = self::stored_provider( $this->stored() );
		return ProviderId::WpAiClient !== $provider && $this->uses_network_provider( $provider );
	}

	/**
	 * Whether a site that selected a provider follows the network's.
	 *
	 * @param ProviderId $selected Provider the site selected.
	 */
	private function uses_network_provider( ProviderId $selected ): bool {
		return null !== $this->network->provider()
			&& ! $this->keys->any_site_key()
			&& KeySource::Constant !== $this->keys->source( $selected );
	}

	/**
	 * Whether the owner chose the WordPress AI connector (read without the
	 * container, like text_limit()).
	 */
	public static function connector_selected(): bool {
		return ProviderId::WpAiClient === self::stored_provider( self::stored_option() );
	}

	/**
	 * Whether the WordPress AI connector may act on its own: spam, trash,
	 * block or labels without a human.
	 */
	public static function connector_acts_alone(): bool {
		return true === ( self::stored_option()[ self::CONNECTOR_ACTS_ALONE ] ?? false );
	}

	/**
	 * Lets the WordPress AI connector act on its own, or not.
	 *
	 * @param bool $acts_alone New value.
	 */
	public function update_connector( bool $acts_alone ): void {
		$stored                               = $this->stored();
		$stored[ self::CONNECTOR_ACTS_ALONE ] = $acts_alone;
		update_option( self::OPTION, $stored, true );
	}

	/**
	 * Model selected for a provider (its pinned default when unset or no
	 * longer offered): the network's for the provider a site follows from
	 * the network.
	 *
	 * @param ProviderId $id Provider.
	 */
	public function model( ProviderId $id ): string {
		if ( $this->follows_network() && $this->network->provider() === $id ) {
			return $this->network->model( $id );
		}
		return self::stored_model( $this->stored(), $this->profiles->get( $id ) );
	}

	/**
	 * Catalogue entry of the model selected for a provider (the selected
	 * provider by default).
	 *
	 * @param ProviderId|null $id Provider.
	 */
	public function model_profile( ?ProviderId $id = null ): Model {
		$id = $id ?? $this->provider();
		return $this->profiles->get( $id )->model( $this->model( $id ) );
	}

	/**
	 * Privacy options.
	 */
	public function privacy(): Privacy {
		$privacy = $this->stored()['privacy'] ?? array();
		return Privacy::from_array( is_array( $privacy ) ? $privacy : array() );
	}

	/**
	 * Account identifier of a provider that puts one in its URL: the
	 * wp-config.php constant wins over the setting; the network's goes with
	 * the network key.
	 *
	 * @param ProviderId $id Provider.
	 */
	public function account_id( ProviderId $id ): ?string {
		$profile  = $this->profiles->get( $id );
		$constant = $this->constant_account( $profile );
		if ( null !== $constant ) {
			return $constant;
		}
		if ( KeySource::Network === $this->keys->source( $id ) ) {
			return $this->network->account_id( $id );
		}
		$accounts = $this->stored()['accounts'] ?? array();
		$account  = is_array( $accounts ) ? ( $accounts[ $id->value ] ?? null ) : null;
		return is_string( $account ) && ProviderProfile::is_account_id( $account ) ? $account : null;
	}

	/**
	 * Public description of the account identifier (it is not a secret).
	 *
	 * @param ProviderId $id Provider.
	 * @return array{required: bool, account_id: string|null, source: string, constant_name: string|null, constant_defined: bool}
	 */
	public function describe_account( ProviderId $id ): array {
		$profile  = $this->profiles->get( $id );
		$constant = $this->constant_account( $profile );
		$account  = $this->account_id( $id );

		return array(
			'required'         => $profile->needs_account(),
			'account_id'       => $account,
			'source'           => match ( true ) {
				null !== $constant => KeySource::Constant->value,
				null === $account => KeySource::None->value,
				KeySource::Network === $this->keys->source( $id ) => KeySource::Network->value,
				default => KeySource::Database->value,
			},
			'constant_name'    => $profile->account_constant,
			'constant_defined' => null !== $constant,
		);
	}

	/**
	 * Unit price of a model (the selected provider's selected model by
	 * default), used for estimates and for the cost of a request when the
	 * provider does not return one: USD per million input tokens.
	 *
	 * @param ProviderId|null $provider Provider.
	 * @param string|null     $model    Model identifier.
	 */
	public function price( ?ProviderId $provider = null, ?string $model = null ): float {
		$provider = $provider ?? $this->provider();
		$profile  = $this->profiles->get( $provider );
		return self::stored_price( $this->stored(), $provider, $profile->model( $model ?? $this->model( $provider ) ) );
	}

	/**
	 * Unit price of the selected model, in nanodollars per input token
	 * (0.042 $/M = 42).
	 */
	public static function nanos_per_token(): float {
		return self::current()->price() * 1000;
	}

	/**
	 * Most characters of text the selected model reads in every language:
	 * Sources never send more, whatever their "Maximum text length".
	 */
	public static function text_limit(): int {
		return self::current()->model_profile()->text_limit;
	}

	/**
	 * The settings of the current site, for the static readers above: they
	 * follow the network's provider and model like the rest of the plugin.
	 */
	private static function current(): self {
		$profiles = new ProviderProfiles();
		$network  = new NetworkKeyStore( $profiles );
		return new self( $profiles, new ApiKeyStore( new Encryptor(), $profiles, $network ), new WpAiClientProvider(), new NetworkSettings( $profiles, $network ) );
	}

	/**
	 * Applies a partial update. Values are validated before anything is
	 * written.
	 *
	 * @param ProviderId|null          $provider   New provider.
	 * @param string|null              $model      New model for that provider.
	 * @param array<string, bool>|null $privacy    Privacy options to change.
	 * @param float|null               $price      New unit price of that provider's model, USD per million input tokens.
	 * @param string|null              $account_id New account identifier of that provider ('' removes it).
	 * @throws \InvalidArgumentException When the model is not offered by the provider, or the price or the account identifier is invalid.
	 */
	public function update( ?ProviderId $provider = null, ?string $model = null, ?array $privacy = null, ?float $price = null, ?string $account_id = null ): void {
		$stored = $this->stored();
		// A site that follows the network keeps its own choice stored: the
		// network's never becomes the site's.
		$provider = $provider ?? ( $this->follows_network() ? self::stored_provider( $stored ) : $this->provider() );
		$profile  = $this->profiles->get( $provider );

		$models = array();
		foreach ( ProviderId::cases() as $id ) {
			$models[ $id->value ] = self::stored_model( $stored, $this->profiles->get( $id ) );
		}
		if ( null !== $model ) {
			if ( ! $profile->supports_model( $model ) ) {
				throw new \InvalidArgumentException( __( 'This model is not available for the selected provider.', 'sortcapy' ) );
			}
			$models[ $provider->value ] = $model;
		}

		if ( null !== $price ) {
			if ( ! is_finite( $price ) || $price < 0 || $price > self::MAX_PRICE ) {
				throw new \InvalidArgumentException( __( 'The price must be a number between 0 and 100 dollars per million tokens.', 'sortcapy' ) );
			}
			$prices = isset( $stored['prices'] ) && is_array( $stored['prices'] ) ? $stored['prices'] : array();
			$own    = isset( $prices[ $provider->value ] ) && is_array( $prices[ $provider->value ] ) ? $prices[ $provider->value ] : array();

			$own[ $models[ $provider->value ] ] = round( $price, 6 );
			$prices[ $provider->value ]         = $own;
			$stored['prices']                   = $prices;
		}

		if ( null !== $account_id ) {
			$stored['accounts'] = $this->accounts_with( $stored, $profile, $account_id );
		}

		$current = $this->privacy()->to_array();
		foreach ( $privacy ?? array() as $name => $value ) {
			if ( array_key_exists( $name, $current ) ) {
				$current[ $name ] = (bool) $value;
			}
		}
		$this->assert_privacy_fits( $models, $current );
		$this->assert_shadow_fits( $this->shadow(), $current );

		$stored['provider'] = $provider->value;
		$stored['models']   = $models;
		$stored['privacy']  = $current;
		update_option( self::OPTION, $stored, true );
	}

	/**
	 * Stores models for the providers without one, so that a site that uses
	 * them does not follow a new default. A stored model is never changed.
	 *
	 * @param array<string, string> $models Model per provider.
	 */
	public function pin_models( array $models ): void {
		$stored = $this->stored();
		$own    = isset( $stored['models'] ) && is_array( $stored['models'] ) ? $stored['models'] : array();
		if ( array() === array_diff_key( $models, $own ) ) {
			return;
		}
		$stored['models'] = $own + $models;
		update_option( self::OPTION, $stored, true );
	}

	/**
	 * The shadow model setting.
	 */
	public function shadow(): ShadowSettings {
		$shadow = $this->stored()['shadow'] ?? array();
		return ShadowSettings::from_array( is_array( $shadow ) ? $shadow : array() );
	}

	/**
	 * Changes the shadow model setting. Refused: a model the provider does
	 * not serve, the active model itself, and a model outside the zero data
	 * retention routing the owner asked for (never turned off for them: it
	 * would also apply to the active model's calls).
	 *
	 * @param array<string, mixed> $input Fields to change (enabled, provider, model, sample_rate, monthly_cap).
	 * @throws \InvalidArgumentException When the setting is not valid.
	 */
	public function update_shadow( array $input ): ShadowSettings {
		$shadow = $this->shadow()->with_input( $input );
		if ( null !== $shadow->provider && null !== $shadow->model ) {
			if ( ! $this->profiles->get( $shadow->provider )->supports_model( $shadow->model ) ) {
				throw new \InvalidArgumentException( __( 'This model is not available for the selected provider.', 'sortcapy' ) );
			}
			if ( $shadow->enabled && $this->is_active( $shadow->provider, $shadow->model ) ) {
				throw new \InvalidArgumentException( __( 'The shadow model is compared with the active model: choose another model, or the same model at another provider.', 'sortcapy' ) );
			}
		}
		$this->assert_shadow_fits( $shadow, $this->privacy()->to_array() );

		$stored           = $this->stored();
		$stored['shadow'] = $shadow->to_array();
		update_option( self::OPTION, $stored, true );
		return $shadow;
	}

	/**
	 * "Switch to this model": the shadow model becomes the active one, and
	 * the active one becomes the shadow model with the same share and cap,
	 * so the comparison goes on and going back is one more switch. The
	 * WordPress AI connector cannot be a shadow model: switching away from
	 * it turns the shadow model off.
	 *
	 * @throws \InvalidArgumentException When no shadow model is set, or the privacy options refuse it.
	 */
	public function switch_to_shadow(): void {
		$shadow = $this->shadow();
		if ( null === $shadow->provider || null === $shadow->model ) {
			throw new \InvalidArgumentException( __( 'No shadow model is set.', 'sortcapy' ) );
		}
		$old_provider = $this->provider();
		$old_model    = $this->model( $old_provider );

		$this->update( $shadow->provider, $shadow->model );

		$next             = ProviderId::WpAiClient === $old_provider
			? new ShadowSettings( false, null, null, $shadow->sample_rate, $shadow->monthly_cap )
			: $shadow->with_model( $old_provider, $old_model, $shadow->enabled );
		$stored           = $this->stored();
		$stored['shadow'] = $next->to_array();
		update_option( self::OPTION, $stored, true );
	}

	/**
	 * Whether a provider and model are the active selection.
	 *
	 * @param ProviderId $provider Provider.
	 * @param string     $model    Model identifier.
	 */
	public function is_active( ProviderId $provider, string $model ): bool {
		return $this->provider() === $provider && $this->model( $provider ) === $model;
	}

	/**
	 * Connection of the shadow model: its provider's key and account, and the
	 * privacy options as saved (never relaxed, unlike a key test).
	 *
	 * @throws JevException NotConfigured without a shadow model or its key, KeyUnreadable when the key cannot be decrypted.
	 */
	public function shadow_connection(): Connection {
		$shadow = $this->shadow();
		if ( ! $shadow->enabled || null === $shadow->provider || null === $shadow->model ) {
			throw new JevException( ErrorKind::NotConfigured, '' );
		}
		$profile = $this->profiles->get( $shadow->provider );
		if ( ! $profile->supports_model( $shadow->model ) ) {
			throw new JevException( ErrorKind::NotConfigured, $profile->label );
		}
		try {
			$api_key = $this->keys->key( $shadow->provider );
		} catch ( DecryptionException ) {
			throw new JevException( ErrorKind::KeyUnreadable, $profile->label );
		}
		if ( null === $api_key || '' === $api_key ) {
			throw new JevException( ErrorKind::NotConfigured, $profile->label );
		}
		$account = $this->account_id( $shadow->provider );
		if ( $profile->needs_account() && null === $account ) {
			throw new JevException( ErrorKind::NotConfigured, $profile->label, 0, JevException::ACCOUNT_MISSING );
		}
		return new Connection( $profile, $shadow->model, $this->privacy(), $api_key, $account ?? '' );
	}

	/**
	 * Whether the shadow provider has a key SortCapy can use.
	 */
	public function shadow_has_key(): bool {
		$provider = $this->shadow()->provider;
		return null !== $provider && KeySource::None !== $this->keys->source( $provider );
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
	 * @param string|null     $account  Account identifier to use instead of the stored one (key test).
	 * @throws JevException             When no usable key or account identifier exists.
	 * @throws \InvalidArgumentException When the model is not offered by the provider, or the account identifier is malformed.
	 */
	public function connection( ?ProviderId $provider = null, ?string $model = null, #[\SensitiveParameter] ?string $api_key = null, ?string $account = null ): Connection {
		$provider = $provider ?? $this->provider();
		$profile  = $this->profiles->get( $provider );

		if ( null !== $model && ! $profile->supports_model( $model ) ) {
			throw new \InvalidArgumentException( __( 'This model is not available for the selected provider.', 'sortcapy' ) );
		}

		if ( ProviderId::WpAiClient === $provider ) {
			// No key of SortCapy's: the connector's own, in Settings > Connectors.
			if ( ! $this->connector->available() ) {
				throw new JevException( ErrorKind::NotConfigured, $profile->label );
			}
			return new Connection( $profile, $profile->default_model(), $this->privacy(), '' );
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

		if ( null !== $account ) {
			$account = strtolower( trim( $account ) );
			if ( ! ProviderProfile::is_account_id( $account ) ) {
				throw new \InvalidArgumentException( __( 'The account ID is the 32 characters (0-9, a-f) shown in the Cloudflare dashboard.', 'sortcapy' ) );
			}
		}
		$account = $account ?? $this->account_id( $provider );
		if ( $profile->needs_account() && null === $account ) {
			throw new JevException( ErrorKind::NotConfigured, $profile->label, 0, JevException::ACCOUNT_MISSING );
		}

		$privacy = $this->privacy();
		if ( null === $model && $this->follows_network() && $this->network->provider() === $provider ) {
			// The network's model, chosen by a super admin: a model served
			// outside the gateway's zero data retention routing is sent
			// without it, as the network key screen says.
			$privacy = self::privacy_for( $privacy, $profile, $profile->model( $this->model( $provider ) ) );
		} elseif ( null !== $model ) {
			// A key test of a model not saved yet: test it as it would be
			// saved, since a model outside the gateway's zero data retention
			// routing is only ever saved with that option off.
			$privacy = self::privacy_for( $privacy, $profile, $profile->model( $model ) );
		}

		return new Connection( $profile, $model ?? $this->model( $provider ), $privacy, $api_key, $account ?? '' );
	}

	/**
	 * Privacy options with the gateway's zero data retention routing off when
	 * the model is outside it (see assert_privacy_fits()).
	 *
	 * @param Privacy         $privacy Privacy options.
	 * @param ProviderProfile $profile Provider.
	 * @param Model           $model   Model.
	 */
	public static function privacy_for( Privacy $privacy, ProviderProfile $profile, Model $model ): Privacy {
		if ( $model->zero_data_retention ) {
			return $privacy;
		}
		$options = $privacy->to_array();
		if ( ProviderId::OpenRouter === $profile->id ) {
			$options['openrouter_zdr'] = false;
		} elseif ( ProviderId::Vercel === $profile->id ) {
			$options['vercel_zero_data_retention'] = false;
		}
		return Privacy::from_array( $options );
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
	 * Refuses a gateway's zero data retention routing with a model that the
	 * gateway does not serve under it (Gemini Decision 1 on OpenRouter and
	 * Vercel): every request would fail with "no endpoint matches your data
	 * policy". The owner chooses, knowingly: the option is never dropped
	 * silently.
	 *
	 * @param array<string, string> $models  Model per provider identifier.
	 * @param array<string, bool>   $privacy Privacy options.
	 * @throws \InvalidArgumentException When the two do not fit.
	 */
	private function assert_privacy_fits( array $models, array $privacy ): void {
		$checks = array(
			array( ProviderId::OpenRouter, 'openrouter_zdr', __( 'Zero data retention only', 'sortcapy' ) ),
			array( ProviderId::Vercel, 'vercel_zero_data_retention', __( 'Zero data retention', 'sortcapy' ) ),
		);
		foreach ( $checks as list( $id, $option, $option_label ) ) {
			$profile = $this->profiles->get( $id );
			$model   = $profile->model( $models[ $id->value ] ?? $profile->default_model() );
			if ( true === ( $privacy[ $option ] ?? false ) && ! $model->zero_data_retention ) {
				throw new \InvalidArgumentException(
					sprintf(
						/* translators: 1: model name, 2: provider name, 3: privacy option name. */
						__( '%2$s does not serve %1$s with zero data retention, so every request would fail. Turn off "%3$s" to use it, or choose another model.', 'sortcapy' ),
						$model->label,
						$profile->label,
						$option_label
					)
				);
			}
		}
	}

	/**
	 * The zero data retention rule for the shadow model: a model
	 * the gateway does not serve under its zero data retention routing is
	 * refused while that option is on. Unlike the active model's choice, the
	 * option is not turned off for the owner: it would also
	 * apply to the active model's calls.
	 *
	 * @param ShadowSettings      $shadow  Shadow model.
	 * @param array<string, bool> $privacy Privacy options.
	 * @throws \InvalidArgumentException When the two do not fit.
	 */
	private function assert_shadow_fits( ShadowSettings $shadow, array $privacy ): void {
		if ( ! $shadow->enabled || null === $shadow->provider || null === $shadow->model ) {
			return;
		}
		$options = array(
			ProviderId::OpenRouter->value => array( 'openrouter_zdr', __( 'Zero data retention only', 'sortcapy' ) ),
			ProviderId::Vercel->value     => array( 'vercel_zero_data_retention', __( 'Zero data retention', 'sortcapy' ) ),
		);
		$profile = $this->profiles->get( $shadow->provider );
		if ( ! isset( $options[ $shadow->provider->value ] ) || ! $profile->supports_model( $shadow->model ) ) {
			return;
		}
		list( $option, $option_label ) = $options[ $shadow->provider->value ];
		$model                         = $profile->model( $shadow->model );
		if ( true === ( $privacy[ $option ] ?? false ) && ! $model->zero_data_retention ) {
			throw new \InvalidArgumentException(
				sprintf(
					/* translators: 1: model name, 2: provider name, 3: privacy option name. */
					__( '%1$s is not served with zero data retention on %2$s, so every shadow request would fail. Turn off "%3$s" in Privacy (it also applies to the active model\'s calls), or choose another provider for the shadow model.', 'sortcapy' ),
					$model->label,
					$profile->label,
					$option_label
				)
			);
		}
	}

	/**
	 * The stored accounts with one provider's identifier changed.
	 *
	 * @param array<mixed>    $stored     Stored settings.
	 * @param ProviderProfile $profile    Provider.
	 * @param string          $account_id New identifier ('' removes it).
	 * @return array<string, string>
	 * @throws \InvalidArgumentException When the provider has no account, a constant defines it, or the identifier is malformed.
	 */
	private function accounts_with( array $stored, ProviderProfile $profile, string $account_id ): array {
		if ( ! $profile->needs_account() ) {
			throw new \InvalidArgumentException( __( 'This provider does not use an account ID.', 'sortcapy' ) );
		}
		if ( null !== $this->constant_account( $profile ) ) {
			throw new \InvalidArgumentException(
				sprintf(
					/* translators: %s: PHP constant name. */
					__( 'This account ID is defined in wp-config.php (%s). Change it there.', 'sortcapy' ),
					(string) $profile->account_constant
				)
			);
		}

		$account_id = strtolower( trim( $account_id ) );
		if ( '' !== $account_id && ! ProviderProfile::is_account_id( $account_id ) ) {
			throw new \InvalidArgumentException( __( 'The account ID is the 32 characters (0-9, a-f) shown in the Cloudflare dashboard.', 'sortcapy' ) );
		}

		$accounts = array();
		foreach ( isset( $stored['accounts'] ) && is_array( $stored['accounts'] ) ? $stored['accounts'] : array() as $id => $value ) {
			if ( is_string( $id ) && is_string( $value ) ) {
				$accounts[ $id ] = $value;
			}
		}
		if ( '' === $account_id ) {
			unset( $accounts[ $profile->id->value ] );
		} else {
			$accounts[ $profile->id->value ] = $account_id;
		}
		return $accounts;
	}

	/**
	 * The account identifier from the wp-config.php constant, if defined and valid.
	 *
	 * @param ProviderProfile $profile Provider.
	 */
	private function constant_account( ProviderProfile $profile ): ?string {
		if ( null === $profile->account_constant || ! defined( $profile->account_constant ) ) {
			return null;
		}
		$value = constant( $profile->account_constant );
		$value = is_string( $value ) ? strtolower( trim( $value ) ) : '';
		return ProviderProfile::is_account_id( $value ) ? $value : null;
	}

	/**
	 * Provider and model selected in some stored settings (the model history
	 * compares the option before and after a change).
	 *
	 * @param array<mixed> $stored Stored settings.
	 * @return array{provider: string, model: string}
	 */
	public function selection_of( array $stored ): array {
		$provider = self::stored_provider( $stored );
		return array(
			'provider' => $provider->value,
			'model'    => self::stored_model( $stored, $this->profiles->get( $provider ) ),
		);
	}

	/**
	 * The stored provider, or the default one.
	 *
	 * @param array<mixed> $stored Stored settings.
	 */
	private static function stored_provider( array $stored ): ProviderId {
		$provider = $stored['provider'] ?? null;
		return ( is_string( $provider ) ? ProviderId::tryFrom( $provider ) : null ) ?? self::DEFAULT_PROVIDER;
	}

	/**
	 * The stored model of a provider, or its pinned default.
	 *
	 * @param array<mixed>    $stored  Stored settings.
	 * @param ProviderProfile $profile Provider.
	 */
	private static function stored_model( array $stored, ProviderProfile $profile ): string {
		$models = $stored['models'] ?? array();
		$model  = is_array( $models ) ? ( $models[ $profile->id->value ] ?? null ) : null;
		return is_string( $model ) && $profile->supports_model( $model ) ? $model : $profile->default_model();
	}

	/**
	 * The price of a model: the one set for it, else the single price of
	 * earlier versions for Jev models (every model was Jev then), else the
	 * list price.
	 *
	 * @param array<mixed> $stored   Stored settings.
	 * @param ProviderId   $provider Provider.
	 * @param Model        $model    Model.
	 */
	private static function stored_price( array $stored, ProviderId $provider, Model $model ): float {
		$valid = static fn ( mixed $price ): bool => is_numeric( $price ) && (float) $price >= 0 && (float) $price <= self::MAX_PRICE;

		$price = $stored['prices'][ $provider->value ][ $model->id ] ?? null;
		if ( $valid( $price ) ) {
			return (float) $price;
		}
		$legacy = $stored['price'] ?? null;
		if ( ModelFamily::Jev === $model->family && $valid( $legacy ) ) {
			return (float) $legacy;
		}
		return $model->price;
	}

	/**
	 * Raw stored array.
	 *
	 * @return array<mixed>
	 */
	private static function stored_option(): array {
		$stored = get_option( self::OPTION, array() );
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Raw stored array.
	 *
	 * @return array<mixed>
	 */
	private function stored(): array {
		return self::stored_option();
	}
}
