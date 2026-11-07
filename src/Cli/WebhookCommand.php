<?php
/**
 * `wp sortcapy webhook` commands.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Cli;

use SortCapy\Sources\Forms\Webhook;
use WP_CLI;

/**
 * Shows or replaces the secret that signs the form webhooks. The REST API
 * never returns it: only someone with shell access to the site reads it.
 */
final class WebhookCommand {

	/**
	 * Builds the command.
	 *
	 * @param Webhook $webhook Webhook sender.
	 */
	public function __construct( private Webhook $webhook ) {
	}

	/**
	 * Prints the webhook signing secret (created on first use).
	 *
	 * Receivers check `X-SortCapy-Signature`: `sha256=` followed by the
	 * HMAC-SHA256 of "{X-SortCapy-Timestamp}.{raw body}" with this secret.
	 *
	 * ## OPTIONS
	 *
	 * [--rotate]
	 * : Replace the secret first. Every receiver needs the new one.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sortcapy webhook secret
	 *     wp sortcapy webhook secret --rotate
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 *
	 * @phpstan-param list<string> $args
	 */
	public function secret( array $args, array $assoc_args ): void {
		$secret = isset( $assoc_args['rotate'] ) ? $this->webhook->rotate() : $this->webhook->secret();
		WP_CLI::log( $secret );
	}
}
