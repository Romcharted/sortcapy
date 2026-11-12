<?php
/**
 * Everything the client needs to reach one provider.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jev;

use InvalidArgumentException;

/**
 * Provider, model, privacy options, account identifier and API key. The key
 * is private, has no getter that could end up in a log, and is hidden from
 * var_dump() and print_r().
 */
final class Connection {

	/**
	 * The model's entry in the catalogue.
	 *
	 * @var Model
	 */
	public readonly Model $model_profile;

	/**
	 * Builds a connection.
	 *
	 * @param ProviderProfile $profile    Provider.
	 * @param string          $model      Model identifier.
	 * @param Privacy         $privacy    Privacy options.
	 * @param string          $api_key    API key (never logged).
	 * @param string          $account_id Account identifier, for providers that put one in the URL.
	 * @throws InvalidArgumentException When the provider needs an account identifier and this one is not valid.
	 */
	public function __construct(
		public readonly ProviderProfile $profile,
		public readonly string $model,
		public readonly Privacy $privacy,
		#[\SensitiveParameter]
		private string $api_key,
		public readonly string $account_id = '',
	) {
		$this->model_profile = $profile->model( $model );
		if ( $profile->needs_account() && ! ProviderProfile::is_account_id( $account_id ) ) {
			throw new InvalidArgumentException( 'The account ID must be 32 hexadecimal characters.' );
		}
	}

	/**
	 * Full URL of the endpoint.
	 */
	public function endpoint(): string {
		return $this->profile->endpoint( $this->model_profile, $this->account_id );
	}

	/**
	 * Request headers, the key header included: Authorization with a bearer
	 * token, or the provider's own header (Google: x-goog-api-key).
	 *
	 * @return array<string, string>
	 */
	public function headers(): array {
		return array(
			$this->profile->key_header => $this->authorization(),
			'Content-Type'             => 'application/json',
			'Accept'                   => 'application/json',
		) + $this->profile->privacy_headers( $this->privacy );
	}

	/**
	 * The value of the key header: a bearer token, or the bare key when the
	 * provider has its own header.
	 */
	public function authorization(): string {
		return ProviderProfile::BEARER === $this->profile->key_header ? 'Bearer ' . $this->api_key : $this->api_key;
	}

	/**
	 * Replaces the key with a placeholder in a text that came back from the
	 * network, so that an echoed key never reaches a message or a log.
	 *
	 * @param string $text Text to clean.
	 */
	public function redact( string $text ): string {
		return '' === $this->api_key ? $text : str_replace( $this->api_key, '[redacted]', $text );
	}

	/**
	 * Hides the key from var_dump().
	 *
	 * @return array<string, string>
	 */
	public function __debugInfo(): array {
		return array(
			'provider' => $this->profile->id->value,
			'model'    => $this->model,
			'api_key'  => '[redacted]',
		);
	}

	/**
	 * Connections are never serialised (the key would be written in clear).
	 *
	 * @throws \LogicException Always.
	 */
	public function __serialize(): array {
		throw new \LogicException( 'SortCapy\Jev\Connection cannot be serialized.' );
	}
}
