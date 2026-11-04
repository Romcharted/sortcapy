<?php
/**
 * Everything the client needs to reach one provider.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jev;

/**
 * Provider, model, privacy options and API key. The key is private, has no
 * getter that could end up in a log, and is hidden from var_dump() and
 * print_r().
 */
final class Connection {

	/**
	 * Builds a connection.
	 *
	 * @param ProviderProfile $profile Provider.
	 * @param string          $model   Model identifier.
	 * @param Privacy         $privacy Privacy options.
	 * @param string          $api_key API key (never logged).
	 */
	public function __construct(
		public readonly ProviderProfile $profile,
		public readonly string $model,
		public readonly Privacy $privacy,
		#[\SensitiveParameter]
		private string $api_key,
	) {
	}

	/**
	 * The Authorization header value.
	 */
	public function authorization(): string {
		return 'Bearer ' . $this->api_key;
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
