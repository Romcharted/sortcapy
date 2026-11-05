<?php
/**
 * Provider profile.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jev;

/**
 * What differs between providers: base URL, model identifiers, the
 * wp-config.php constant that holds the key, and the privacy fields added to
 * the request body. Everything else (body, answers, errors) is shared.
 */
final class ProviderProfile {

	/**
	 * Path appended to the base URL by every provider.
	 */
	public const ENDPOINT_PATH = '/v1/systemone';

	/**
	 * Builds a profile.
	 *
	 * @param ProviderId $id           Identifier.
	 * @param string     $label        Display name (a brand, not translated).
	 * @param string     $base_url     HTTPS base URL, without trailing slash.
	 * @param string[]   $models       Pinned model identifiers, recommended first.
	 * @param string     $key_constant wp-config.php constant that overrides the stored key.
	 * @param string     $key_url      Official page where the user creates a key.
	 * @param string     $privacy_url  Official privacy or data policy page.
	 *
	 * @phpstan-param non-empty-list<string> $models
	 */
	public function __construct(
		public readonly ProviderId $id,
		public readonly string $label,
		public readonly string $base_url,
		public readonly array $models,
		public readonly string $key_constant,
		public readonly string $key_url,
		public readonly string $privacy_url,
	) {
	}

	/**
	 * Full URL of the System One endpoint.
	 */
	public function endpoint(): string {
		return $this->base_url . self::ENDPOINT_PATH;
	}

	/**
	 * The recommended (pinned) model.
	 */
	public function default_model(): string {
		return $this->models[0];
	}

	/**
	 * Whether a model identifier is one this provider documents.
	 *
	 * @param string $model Model identifier.
	 */
	public function supports_model( string $model ): bool {
		return in_array( $model, $this->models, true );
	}

	/**
	 * Privacy fields to merge into the request body, as documented by each
	 * provider. TypeSafe has no per-request flag (its DPA applies).
	 *
	 * - OpenRouter: provider.zdr and provider.data_collection
	 *   (https://openrouter.ai/docs/guides/features/zdr).
	 * - Vercel AI Gateway: providerOptions.gateway.disallowPromptTraining and
	 *   zeroDataRetention (https://vercel.com/docs/ai-gateway/security-and-compliance/zdr).
	 *
	 * @param Privacy $privacy Privacy settings.
	 * @return array<string, mixed>
	 */
	public function privacy_fields( Privacy $privacy ): array {
		if ( ProviderId::OpenRouter === $this->id ) {
			$provider = array();
			if ( $privacy->openrouter_zdr ) {
				$provider['zdr'] = true;
			}
			if ( $privacy->openrouter_deny_data_collection ) {
				$provider['data_collection'] = 'deny';
			}
			return array() === $provider ? array() : array( 'provider' => $provider );
		}

		if ( ProviderId::Vercel === $this->id ) {
			$gateway = array();
			if ( $privacy->vercel_disallow_prompt_training ) {
				$gateway['disallowPromptTraining'] = true;
			}
			if ( $privacy->vercel_zero_data_retention ) {
				$gateway['zeroDataRetention'] = true;
			}
			return array() === $gateway ? array() : array( 'providerOptions' => array( 'gateway' => $gateway ) );
		}

		return array();
	}
}
