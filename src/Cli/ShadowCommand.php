<?php
/**
 * `wp sortcapy shadow` commands.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Cli;

use SortCapy\Pipeline\Shadow;
use SortCapy\Settings\Settings;
use WP_CLI;
use WP_CLI\Utils;

/**
 * The shadow model (lot 20.2): a second model that classifies a sample of
 * the real traffic again, in the background, and decides nothing. Its key is
 * the one of its provider (`wp sortcapy key set <provider>`); the comparison
 * is on SortCapy > Quality.
 */
final class ShadowCommand {

	/**
	 * Builds the command.
	 *
	 * @param Settings $settings Settings.
	 * @param Shadow   $shadow   The shadow model.
	 */
	public function __construct( private Settings $settings, private Shadow $shadow ) {
	}

	/**
	 * Shows the shadow model, its state, what it spent this month and its cap.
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
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp sortcapy shadow status
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 *
	 * @phpstan-param list<string> $args
	 */
	public function status( array $args, array $assoc_args ): void {
		$shadow = $this->shadow->describe();
		$row    = array(
			'enabled'     => $shadow['enabled'] ? 'yes' : 'no',
			'provider'    => (string) ( $shadow['provider'] ?? '' ),
			'model'       => (string) ( $shadow['model'] ?? '' ),
			'price'       => null === $shadow['price'] ? '' : (string) $shadow['price'],
			'sample_rate' => $shadow['sample_rate'] . '%',
			'state'       => $shadow['state'],
			'spent_month' => sprintf( '$%.6f', $shadow['spent_nanos'] / 1e9 ),
			'cap_month'   => sprintf( '$%.2f', $shadow['monthly_cap'] ),
			'estimate_30' => null === $shadow['estimate_nanos'] ? '' : sprintf( '$%.6f', $shadow['estimate_nanos'] / 1e9 ),
		);
		Utils\format_items( $assoc_args['format'] ?? 'table', array( $row ), array_keys( $row ) );
	}

	/**
	 * Sets the shadow model and turns it on.
	 *
	 * ## OPTIONS
	 *
	 * <provider>
	 * : Provider, as `wp sortcapy provider list` shows it.
	 *
	 * <model>
	 * : Pinned model identifier of that provider.
	 *
	 * [--sample=<percent>]
	 * : Share of the traffic, 1 to 100. Default: unchanged (10 the first time).
	 *
	 * [--cap=<usd>]
	 * : Most it may spend in a calendar month, $0.01 to $100. Default: unchanged ($1 the first time).
	 *
	 * ## EXAMPLES
	 *
	 *     wp sortcapy shadow use google gemini-decision-1 --sample=20 --cap=2
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 *
	 * @phpstan-param list<string> $args
	 */
	public function use( array $args, array $assoc_args ): void {
		$input = array(
			'enabled'  => true,
			'provider' => $args[0] ?? '',
			'model'    => $args[1] ?? '',
		);
		if ( isset( $assoc_args['sample'] ) ) {
			$input['sample_rate'] = $assoc_args['sample'];
		}
		if ( isset( $assoc_args['cap'] ) ) {
			$input['monthly_cap'] = $assoc_args['cap'];
		}
		try {
			$shadow = $this->settings->update_shadow( $input );
		} catch ( \InvalidArgumentException $error ) {
			WP_CLI::error( $error->getMessage() );
		}
		WP_CLI::success(
			sprintf(
				/* translators: 1: model identifier, 2: share in percent, 3: monthly cap in USD. */
				__( 'Shadow model: %1$s, on %2$d%% of the traffic, at most $%3$s a month.', 'sortcapy' ),
				(string) $shadow->model,
				$shadow->sample_rate,
				number_format( $shadow->monthly_cap, 2 )
			)
		);
		if ( ! $this->settings->shadow_has_key() ) {
			WP_CLI::warning( __( 'Its provider has no key yet: nothing is sent until you set one with `wp sortcapy key set`.', 'sortcapy' ) );
		}
	}

	/**
	 * Turns the shadow model off. Its answers stay until the retention
	 * purges them.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sortcapy shadow off
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 *
	 * @phpstan-param list<string> $args
	 */
	public function off( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WP-CLI signature.
		$this->settings->update_shadow( array( 'enabled' => false ) );
		WP_CLI::success( __( 'The shadow model is off.', 'sortcapy' ) );
	}
}
