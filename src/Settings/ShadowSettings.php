<?php
/**
 * The shadow model setting.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Settings;

use SortCapy\Jev\ProviderId;

// Exception messages are translated plain text, escaped where rendered.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * A second model that classifies a sample of the real traffic again, in the
 * background, without deciding anything (lot 20.2): its provider and model,
 * the share of the traffic it sees and what it may spend in a month. Off by
 * default; when on, both the provider and the model are set.
 */
final class ShadowSettings {

	/**
	 * Share of the traffic by default, in percent.
	 */
	public const DEFAULT_SAMPLE_RATE = 10;

	/**
	 * Monthly cap by default, in USD.
	 */
	public const DEFAULT_MONTHLY_CAP = 1.0;

	/**
	 * Smallest monthly cap, in USD.
	 */
	public const MIN_MONTHLY_CAP = 0.01;

	/**
	 * Largest monthly cap, in USD.
	 */
	public const MAX_MONTHLY_CAP = 100.0;

	/**
	 * Builds the setting.
	 *
	 * @param bool            $enabled     Whether the shadow model runs.
	 * @param ProviderId|null $provider    Provider, null when never set.
	 * @param string|null     $model       Model identifier of that provider.
	 * @param int             $sample_rate Share of the traffic, 1 to 100 %.
	 * @param float           $monthly_cap Most it may spend in a calendar month, in USD.
	 */
	public function __construct(
		public readonly bool $enabled = false,
		public readonly ?ProviderId $provider = null,
		public readonly ?string $model = null,
		public readonly int $sample_rate = self::DEFAULT_SAMPLE_RATE,
		public readonly float $monthly_cap = self::DEFAULT_MONTHLY_CAP,
	) {
	}

	/**
	 * Reads the stored value, falling back to the defaults on anything
	 * unexpected (a stored value is never trusted to be valid).
	 *
	 * @param array<mixed> $data Stored value.
	 */
	public static function from_array( array $data ): self {
		$provider = isset( $data['provider'] ) && is_string( $data['provider'] ) ? ProviderId::tryFrom( $data['provider'] ) : null;
		if ( ProviderId::WpAiClient === $provider ) {
			$provider = null;
		}
		$model = isset( $data['model'] ) && is_string( $data['model'] ) && '' !== $data['model'] ? $data['model'] : null;
		$rate  = $data['sample_rate'] ?? null;
		$cap   = $data['monthly_cap'] ?? null;

		return new self(
			true === ( $data['enabled'] ?? false ) && null !== $provider && null !== $model,
			$provider,
			null === $provider ? null : $model,
			is_numeric( $rate ) && (int) $rate >= 1 && (int) $rate <= 100 ? (int) $rate : self::DEFAULT_SAMPLE_RATE,
			is_numeric( $cap ) && (float) $cap >= self::MIN_MONTHLY_CAP && (float) $cap <= self::MAX_MONTHLY_CAP ? round( (float) $cap, 2 ) : self::DEFAULT_MONTHLY_CAP,
		);
	}

	/**
	 * Applies a partial update from the REST API or WP-CLI, after checking
	 * every field (the provider and model are checked by Settings, which
	 * knows the catalogue).
	 *
	 * @param array<string, mixed> $input Fields to change.
	 * @throws \InvalidArgumentException When a value is out of bounds.
	 */
	public function with_input( array $input ): self {
		$enabled  = $this->enabled;
		$provider = $this->provider;
		$model    = $this->model;
		$rate     = $this->sample_rate;
		$cap      = $this->monthly_cap;

		if ( array_key_exists( 'enabled', $input ) ) {
			$enabled = true === $input['enabled'];
		}
		if ( array_key_exists( 'provider', $input ) ) {
			$provider = is_string( $input['provider'] ) ? ProviderId::tryFrom( $input['provider'] ) : null;
			if ( null === $provider || ProviderId::WpAiClient === $provider ) {
				throw new \InvalidArgumentException( __( 'The shadow model needs a provider with an API key: the WordPress AI connector cannot be one.', 'sortcapy' ) );
			}
		}
		if ( array_key_exists( 'model', $input ) ) {
			$model = is_string( $input['model'] ) && '' !== $input['model'] ? $input['model'] : null;
		}
		if ( array_key_exists( 'sample_rate', $input ) ) {
			$value = $input['sample_rate'];
			$whole = is_int( $value ) || ( is_string( $value ) && 1 === preg_match( '/^\d+$/', $value ) );
			if ( ! $whole || (int) $value < 1 || (int) $value > 100 ) {
				throw new \InvalidArgumentException( __( 'The share of the traffic is a whole number between 1 and 100 percent.', 'sortcapy' ) );
			}
			$rate = (int) $value;
		}
		if ( array_key_exists( 'monthly_cap', $input ) ) {
			$value = $input['monthly_cap'];
			if ( ! is_numeric( $value ) || ! is_finite( (float) $value ) || (float) $value < self::MIN_MONTHLY_CAP || (float) $value > self::MAX_MONTHLY_CAP ) {
				throw new \InvalidArgumentException(
					sprintf(
						/* translators: 1: smallest amount in USD, 2: largest amount in USD. */
						__( 'The monthly cap is an amount between $%1$s and $%2$s.', 'sortcapy' ),
						number_format_i18n( self::MIN_MONTHLY_CAP, 2 ),
						number_format_i18n( self::MAX_MONTHLY_CAP, 0 )
					)
				);
			}
			$cap = round( (float) $value, 2 );
		}
		if ( $enabled && ( null === $provider || null === $model ) ) {
			throw new \InvalidArgumentException( __( 'Choose the provider and the model of the shadow model first.', 'sortcapy' ) );
		}

		return new self( $enabled, $provider, $model, $rate, $cap );
	}

	/**
	 * The same setting with another provider and model (the switch).
	 *
	 * @param ProviderId $provider Provider.
	 * @param string     $model    Model identifier.
	 * @param bool       $enabled  Whether it runs.
	 */
	public function with_model( ProviderId $provider, string $model, bool $enabled ): self {
		return new self( $enabled, $provider, $model, $this->sample_rate, $this->monthly_cap );
	}

	/**
	 * Monthly cap in nanodollars.
	 */
	public function cap_nanos(): int {
		return (int) round( $this->monthly_cap * 1e9 );
	}

	/**
	 * Stored form.
	 *
	 * @return array{enabled: bool, provider: string|null, model: string|null, sample_rate: int, monthly_cap: float}
	 */
	public function to_array(): array {
		return array(
			'enabled'     => $this->enabled,
			'provider'    => $this->provider?->value,
			'model'       => $this->model,
			'sample_rate' => $this->sample_rate,
			'monthly_cap' => $this->monthly_cap,
		);
	}
}
