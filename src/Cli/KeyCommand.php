<?php
/**
 * `wp sortcapy key` commands.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Cli;

use SortCapy\Jev\ConnectionTester;
use SortCapy\Jev\JevException;
use SortCapy\Jev\ProviderId;
use SortCapy\Settings\ApiKeyStore;
use SortCapy\Settings\InvalidKeyException;
use SortCapy\Settings\Settings;
use WP_CLI;

/**
 * Tests, stores and removes the provider's API key (Cloudflare: API token).
 *
 * The key is never accepted as an argument (it would land in the shell
 * history and the process list): `set` reads it from standard input.
 */
final class KeyCommand {

	/**
	 * Builds the command.
	 *
	 * @param Settings         $settings Settings.
	 * @param ApiKeyStore      $keys     Keys.
	 * @param ConnectionTester $tester   Connection test.
	 */
	public function __construct(
		private Settings $settings,
		private ApiKeyStore $keys,
		private ConnectionTester $tester,
	) {
	}

	/**
	 * Sends a minimal real request with the configured key.
	 *
	 * ## OPTIONS
	 *
	 * [--provider=<provider>]
	 * : Provider to test. Defaults to the one selected in the settings.
	 * ---
	 * options:
	 *   - openrouter
	 *   - typesafe
	 *   - vercel
	 *   - cloudflare
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp sortcapy key test
	 *     wp sortcapy key test --provider=openrouter
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 *
	 * @phpstan-param list<string> $args
	 */
	public function test( array $args, array $assoc_args ): void {
		$provider    = $this->provider( $assoc_args['provider'] ?? null );
		$description = $this->keys->describe( $provider );
		$profile     = $this->settings->connection_profile( $provider );

		WP_CLI::log( sprintf( 'Provider:    %s', $profile->label ) );
		WP_CLI::log( sprintf( 'Key source:  %s', $this->source_label( $description ) ) );
		WP_CLI::log( sprintf( 'Fingerprint: %s', $description['fingerprint'] ?? '-' ) );
		WP_CLI::log( sprintf( 'Model:       %s', $this->settings->model( $provider ) ) );

		try {
			$connection = $this->settings->connection( $provider );
		} catch ( JevException $error ) {
			WP_CLI::error( $error->user_message() );
		}

		$report = $this->tester->test( $connection );
		if ( null !== $report['error'] ) {
			WP_CLI::error(
				sprintf(
					'%s (%s%s)',
					$report['error']['message'],
					$report['error']['code'],
					$report['error']['upstream_status'] > 0 ? ', HTTP ' . $report['error']['upstream_status'] : ''
				)
			);
		}

		WP_CLI::log( sprintf( 'Served by:   %s', (string) $report['model_served'] ) );
		WP_CLI::log( sprintf( 'Latency:     %d ms', $report['latency_ms'] ) );
		if ( null !== $report['usage'] ) {
			WP_CLI::log( sprintf( 'Usage:       %d input tokens', $report['usage']['input_tokens'] ) );
			if ( null !== $report['usage']['cost'] ) {
				WP_CLI::log( sprintf( 'Cost:        $%s', number_format( $report['usage']['cost'], 8 ) ) );
			}
		}
		WP_CLI::success( 'The model answered: the key works.' );
	}

	/**
	 * Encrypts and stores a key read from standard input.
	 *
	 * ## OPTIONS
	 *
	 * <provider>
	 * : Provider the key belongs to.
	 * ---
	 * options:
	 *   - openrouter
	 *   - typesafe
	 *   - vercel
	 *   - cloudflare
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     printenv SORTCAPY_OPENROUTER_API_KEY | wp sortcapy key set openrouter
	 *
	 * @param string[] $args Positional arguments.
	 *
	 * @phpstan-param list<string> $args
	 */
	public function set( array $args ): void {
		$provider = $this->provider( $args[0] ?? null );

		if ( stream_isatty( STDIN ) ) {
			WP_CLI::error( 'Pipe the key through standard input, for example: printenv SORTCAPY_OPENROUTER_API_KEY | wp sortcapy key set openrouter' );
		}

		$key = (string) stream_get_contents( STDIN, 4096 );
		try {
			$this->keys->save( $provider, $key );
		} catch ( InvalidKeyException $error ) {
			WP_CLI::error( $error->getMessage() );
		}

		$description = $this->keys->describe( $provider );
		WP_CLI::success( sprintf( 'Key stored encrypted. Fingerprint: %s', (string) $description['fingerprint'] ) );
	}

	/**
	 * Removes the stored key of a provider.
	 *
	 * ## OPTIONS
	 *
	 * <provider>
	 * : Provider whose stored key is removed.
	 * ---
	 * options:
	 *   - openrouter
	 *   - typesafe
	 *   - vercel
	 *   - cloudflare
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp sortcapy key delete openrouter
	 *
	 * @param string[] $args Positional arguments.
	 *
	 * @phpstan-param list<string> $args
	 */
	public function delete( array $args ): void {
		$provider = $this->provider( $args[0] ?? null );
		$this->keys->delete( $provider );
		WP_CLI::success( 'Stored key removed.' );
	}

	/**
	 * Resolves a provider argument.
	 *
	 * @param string|null $value Argument.
	 */
	private function provider( ?string $value ): ProviderId {
		if ( null === $value ) {
			return $this->settings->provider();
		}
		$provider = ProviderId::tryFrom( $value );
		if ( null === $provider ) {
			WP_CLI::error( sprintf( 'Unknown provider "%s". Use one of: %s.', $value, implode( ', ', ProviderId::values() ) ) );
		}
		return $provider;
	}

	/**
	 * Readable key source.
	 *
	 * @param array{source: string, constant_name: string, status: string} $description Key description.
	 */
	private function source_label( array $description ): string {
		return match ( $description['source'] ) {
			'constant' => sprintf( 'wp-config.php constant %s', $description['constant_name'] ),
			'database' => 'undecryptable' === $description['status'] ? 'database (cannot be decrypted)' : 'database (encrypted)',
			default    => 'none',
		};
	}
}
