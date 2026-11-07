<?php
/**
 * Privacy options sent with each request.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jev;

/**
 * Per-request privacy options. The defaults are the most protective options
 * that work on every account: Vercel's zero data retention needs a paid
 * Vercel plan, so it is opt-in.
 */
final class Privacy {

	/**
	 * Builds the options.
	 *
	 * @param bool $openrouter_zdr                  OpenRouter: route only to zero data retention endpoints.
	 * @param bool $openrouter_deny_data_collection OpenRouter: only providers that do not collect data.
	 * @param bool $vercel_disallow_prompt_training Vercel: only providers that do not train on prompts.
	 * @param bool $vercel_zero_data_retention      Vercel: only zero data retention providers (paid plans).
	 * @param bool $cloudflare_skip_payload_logs    Cloudflare: keep states and answers out of the AI Gateway logs.
	 */
	public function __construct(
		public readonly bool $openrouter_zdr = true,
		public readonly bool $openrouter_deny_data_collection = true,
		public readonly bool $vercel_disallow_prompt_training = true,
		public readonly bool $vercel_zero_data_retention = false,
		public readonly bool $cloudflare_skip_payload_logs = true,
	) {
	}

	/**
	 * Builds the options from a stored array, falling back to the defaults.
	 *
	 * @param array<mixed> $data Stored values.
	 */
	public static function from_array( array $data ): self {
		$defaults = new self();
		$flag     = static fn ( string $key, bool $fallback ): bool => isset( $data[ $key ] ) && is_bool( $data[ $key ] ) ? $data[ $key ] : $fallback;

		return new self(
			$flag( 'openrouter_zdr', $defaults->openrouter_zdr ),
			$flag( 'openrouter_deny_data_collection', $defaults->openrouter_deny_data_collection ),
			$flag( 'vercel_disallow_prompt_training', $defaults->vercel_disallow_prompt_training ),
			$flag( 'vercel_zero_data_retention', $defaults->vercel_zero_data_retention ),
			$flag( 'cloudflare_skip_payload_logs', $defaults->cloudflare_skip_payload_logs )
		);
	}

	/**
	 * The options as a storable array.
	 *
	 * @return array{openrouter_zdr: bool, openrouter_deny_data_collection: bool, vercel_disallow_prompt_training: bool, vercel_zero_data_retention: bool, cloudflare_skip_payload_logs: bool}
	 */
	public function to_array(): array {
		return array(
			'openrouter_zdr'                  => $this->openrouter_zdr,
			'openrouter_deny_data_collection' => $this->openrouter_deny_data_collection,
			'vercel_disallow_prompt_training' => $this->vercel_disallow_prompt_training,
			'vercel_zero_data_retention'      => $this->vercel_zero_data_retention,
			'cloudflare_skip_payload_logs'    => $this->cloudflare_skip_payload_logs,
		);
	}
}
