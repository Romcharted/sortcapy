<?php
/**
 * `wp sortcapy provider` commands.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Cli;

use SortCapy\Jev\ModelFamily;
use SortCapy\Jev\ProviderId;
use SortCapy\Jev\ProviderProfiles;
use SortCapy\Settings\ApiKeyStore;
use SortCapy\Settings\Settings;
use WP_CLI;
use WP_CLI\Utils;

/**
 * Lists the providers and their models, and selects the one SortCapy uses.
 * Keys are handled by `wp sortcapy key`.
 */
final class ProviderCommand {

	/**
	 * Builds the command.
	 *
	 * @param ProviderProfiles $profiles Providers.
	 * @param Settings         $settings Settings.
	 * @param ApiKeyStore      $keys     Keys.
	 */
	public function __construct(
		private ProviderProfiles $profiles,
		private Settings $settings,
		private ApiKeyStore $keys,
	) {
	}

	/**
	 * Lists every provider and model, with context window, input and output
	 * prices (USD per million tokens), the inputs each model accepts and
	 * whether SortCapy sends it images (`images`: yes, or why not: text_only,
	 * beta, undocumented).
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp sortcapy provider list
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 *
	 * @phpstan-param list<string> $args
	 */
	public function list( array $args, array $assoc_args ): void {
		$selected = $this->settings->provider();
		$rows     = array();
		foreach ( $this->profiles->all() as $profile ) {
			$chosen = $this->settings->model( $profile->id );
			foreach ( $profile->models as $model ) {
				$rows[] = array(
					'provider'   => $profile->id->value,
					'model'      => $model->id,
					'family'     => ModelFamily::label( $model->family ),
					'context'    => $model->context_tokens,
					'text_limit' => $model->text_limit,
					'price'      => $this->settings->price( $profile->id, $model->id ),
					'output'     => $model->output_price,
					'inputs'     => implode( ',', $model->to_array()['inputs'] ),
					'images'     => $model->images->sends() ? 'yes' : (string) $model->images->reason,
					'key'        => $this->keys->describe( $profile->id )['has_key'] ? 'yes' : 'no',
					'selected'   => $profile->id === $selected && $model->id === $chosen ? 'yes' : '',
				);
			}
		}
		Utils\format_items( $assoc_args['format'] ?? 'table', $rows, array( 'provider', 'model', 'family', 'context', 'text_limit', 'price', 'output', 'inputs', 'images', 'key', 'selected' ) );
	}

	/**
	 * Selects the provider and, optionally, its model and account ID.
	 *
	 * ## OPTIONS
	 *
	 * <provider>
	 * : Provider.
	 * ---
	 * options:
	 *   - openrouter
	 *   - typesafe
	 *   - vercel
	 *   - cloudflare
	 * ---
	 *
	 * [--model=<model>]
	 * : Pinned model identifier, as `wp sortcapy provider list` shows it.
	 *
	 * [--account-id=<id>]
	 * : Account ID, for providers that need one (Cloudflare: 32 hexadecimal characters). Not a secret.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sortcapy provider use openrouter
	 *     wp sortcapy provider use cloudflare --model=@cf/cloudflare/clef-flash --account-id=0123456789abcdef0123456789abcdef
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 *
	 * @phpstan-param list<string> $args
	 */
	public function use( array $args, array $assoc_args ): void {
		$provider = ProviderId::tryFrom( $args[0] ?? '' );
		if ( null === $provider ) {
			WP_CLI::error( sprintf( 'Unknown provider. Use one of: %s.', implode( ', ', ProviderId::values() ) ) );
		}

		try {
			$this->settings->update(
				$provider,
				$assoc_args['model'] ?? null,
				null,
				null,
				$assoc_args['account-id'] ?? null
			);
		} catch ( \InvalidArgumentException $error ) {
			WP_CLI::error( $error->getMessage() );
		}

		WP_CLI::success( sprintf( 'SortCapy now uses %s with %s.', $this->profiles->get( $provider )->label, $this->settings->model( $provider ) ) );
	}
}
