<?php
/**
 * `wp sortcapy key` commands.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Cli;

use SortCapy\Jev\Connection;
use SortCapy\Jev\ConnectionTester;
use SortCapy\Jev\JevException;
use SortCapy\Jev\ProviderId;
use SortCapy\Settings\ApiKeyStore;
use SortCapy\Settings\InvalidKeyException;
use SortCapy\Settings\NetworkKeyStore;
use SortCapy\Settings\NetworkSettings;
use SortCapy\Settings\Settings;
use WP_CLI;

/**
 * Tests, stores and removes the provider's API key (Cloudflare: API token),
 * of the site or, with --network, of the whole network.
 *
 * The key is never accepted as an argument (it would land in the shell
 * history and the process list): `set` reads it from standard input.
 */
final class KeyCommand {

	/**
	 * Builds the command.
	 *
	 * @param Settings         $settings         Settings.
	 * @param ApiKeyStore      $keys             Keys.
	 * @param ConnectionTester $tester           Connection test.
	 * @param NetworkSettings  $network_settings Provider and models of the network.
	 * @param NetworkKeyStore  $network_keys     Keys of the network.
	 */
	public function __construct(
		private Settings $settings,
		private ApiKeyStore $keys,
		private ConnectionTester $tester,
		private NetworkSettings $network_settings,
		private NetworkKeyStore $network_keys,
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
	 * [--network]
	 * : Test the network key instead (multisite).
	 *
	 * ## EXAMPLES
	 *
	 *     wp sortcapy key test
	 *     wp sortcapy key test --provider=openrouter
	 *     wp sortcapy key test --network
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 *
	 * @phpstan-param list<string> $args
	 */
	public function test( array $args, array $assoc_args ): void {
		$network = $this->network_flag( $assoc_args );
		if ( $network ) {
			$provider = null === ( $assoc_args['provider'] ?? null ) ? $this->network_settings->selected() : $this->provider( $assoc_args['provider'] );
			$stored   = $this->network_keys->describe( $provider );
			$constant = ApiKeyStore::constant_value( $this->settings->connection_profile( $provider ) );
			$source   = null !== $constant ? 'wp-config.php constant' : ( null === $stored ? 'none' : $this->source_label( array( 'source' => 'network' ) + $stored + array( 'constant_name' => '' ) ) );
			$print    = null !== $constant ? ApiKeyStore::fingerprint( $constant ) : ( $stored['fingerprint'] ?? '-' );
			$model    = $this->network_settings->model( $provider );
		} else {
			$provider    = $this->provider( $assoc_args['provider'] ?? null );
			$description = $this->keys->describe( $provider );
			$source      = $this->source_label( $description );
			$print       = $description['fingerprint'] ?? '-';
			$model       = $this->settings->model( $provider );
		}

		WP_CLI::log( sprintf( 'Provider:    %s', $this->settings->connection_profile( $provider )->label ) );
		WP_CLI::log( sprintf( 'Key source:  %s', $source ) );
		WP_CLI::log( sprintf( 'Fingerprint: %s', $print ) );
		WP_CLI::log( sprintf( 'Model:       %s', $model ) );

		try {
			$connection = $network ? $this->network_settings->connection( $provider ) : $this->settings->connection( $provider );
		} catch ( JevException $error ) {
			WP_CLI::error( $error->user_message() );
		} catch ( \InvalidArgumentException $error ) {
			WP_CLI::error( $error->getMessage() );
		}

		$this->report( $connection );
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
	 * [--network]
	 * : Store it as the network key (multisite): every site without a key of
	 * its own uses it, and the network now uses this provider.
	 *
	 * ## EXAMPLES
	 *
	 *     printenv SORTCAPY_OPENROUTER_API_KEY | wp sortcapy key set openrouter
	 *     printenv SORTCAPY_OPENROUTER_API_KEY | wp sortcapy key set openrouter --network
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 *
	 * @phpstan-param list<string> $args
	 */
	public function set( array $args, array $assoc_args = array() ): void {
		$network  = $this->network_flag( $assoc_args );
		$provider = $this->provider( $args[0] ?? null );

		if ( stream_isatty( STDIN ) ) {
			WP_CLI::error( 'Pipe the key through standard input, for example: printenv SORTCAPY_OPENROUTER_API_KEY | wp sortcapy key set openrouter' );
		}

		$key = (string) stream_get_contents( STDIN, 4096 );
		try {
			if ( $network ) {
				$this->network_keys->save( $provider, $key );
				$this->network_settings->update( $provider );
			} else {
				$this->keys->save( $provider, $key );
			}
		} catch ( InvalidKeyException $error ) {
			WP_CLI::error( $error->getMessage() );
		}

		$fingerprint = $network
			? (string) ( $this->network_keys->describe( $provider )['fingerprint'] ?? '' )
			: (string) $this->keys->describe( $provider )['fingerprint'];
		WP_CLI::success( sprintf( '%s stored encrypted. Fingerprint: %s', $network ? 'Network key' : 'Key', $fingerprint ) );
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
	 * [--network]
	 * : Remove the network key instead (multisite).
	 *
	 * ## EXAMPLES
	 *
	 *     wp sortcapy key delete openrouter
	 *     wp sortcapy key delete openrouter --network
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 *
	 * @phpstan-param list<string> $args
	 */
	public function delete( array $args, array $assoc_args = array() ): void {
		$provider = $this->provider( $args[0] ?? null );
		if ( $this->network_flag( $assoc_args ) ) {
			$this->network_keys->delete( $provider );
			WP_CLI::success( 'Network key removed.' );
			return;
		}
		$this->keys->delete( $provider );
		WP_CLI::success( 'Stored key removed.' );
	}

	/**
	 * Sends the test request and prints its result.
	 *
	 * @param Connection $connection Provider, model and key.
	 */
	private function report( Connection $connection ): void {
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
	 * Whether --network was given, refused outside a multisite network.
	 *
	 * @param array<string, string> $assoc_args Options.
	 */
	private function network_flag( array $assoc_args ): bool {
		if ( ! isset( $assoc_args['network'] ) ) {
			return false;
		}
		if ( ! is_multisite() ) {
			WP_CLI::error( '--network needs WordPress Multisite.' );
		}
		return true;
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
			'network'  => 'undecryptable' === $description['status'] ? 'network key (cannot be decrypted)' : 'network key (encrypted)',
			default    => 'none',
		};
	}
}
