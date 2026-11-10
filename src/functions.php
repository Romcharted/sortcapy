<?php
/**
 * Public functions of SortCapy, loaded by sortcapy.php.
 *
 * @package SortCapy
 */

declare(strict_types=1);

use SortCapy\Plugin;
use SortCapy\Sources\Custom\Submission;
use SortCapy\Sources\Registry;

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'sortcapy_classify' ) ) {
	/**
	 * Sends a text to a custom Source (SortCapy > Sources, lot 18 bis) and
	 * returns its decision.
	 *
	 * ```php
	 * $result = sortcapy_classify( 'custom_tickets', $message, array( 'channel' => 'chat' ), array( 'reference' => 'ticket-1234' ) );
	 * if ( ! is_wp_error( $result ) && 'reject' === $result['action'] ) {
	 *     // Drop the message.
	 * }
	 * ```
	 *
	 * - Call it on `init` or later: the Sources are registered on `plugins_loaded`.
	 * - `$options['mode']`: `sync` (default) classifies at once, within the
	 *   real-time budget (3 s), and returns the decision; `async` queues the
	 *   item and returns at once (status `queued`), the result reaching the
	 *   Source's webhook.
	 * - `$options['reference']`: your own identifier (191 characters at most),
	 *   given back in the result, the webhook and the e-mails.
	 * - E-mail addresses and phone numbers in the text and context are masked
	 *   before anything is sent or stored, and so are context values whose key
	 *   looks personal.
	 * - The result: `item_id`, `reference`, `source`, `status` (`auto`,
	 *   `suggested`, `pending_review`, `error` or `queued`), `queued`,
	 *   `category` (`id`, `label`), `confidence`, `action` (`accept`, `reject`,
	 *   `review`, or null without a decision), `labels`, `done` (`emails`,
	 *   `webhook`, `review`), `decision_id`, `model`, `latency_ms`, `created_at`.
	 *
	 * @param string               $source_id Custom Source identifier (`custom_…`).
	 * @param string               $text      Text to classify.
	 * @param array<string, mixed> $context   Optional label => value pairs sent with the text (20 at most).
	 * @param array<string, mixed> $options   Optional: `reference`, `mode`.
	 * @return array<string, mixed>|WP_Error The result, or why the text was refused (disabled Source, demo mode, no provider, invalid input, hourly cap).
	 */
	function sortcapy_classify( string $source_id, string $text, array $context = array(), array $options = array() ): array|WP_Error {
		if ( 0 === did_action( Registry::REGISTER_ACTION ) ) {
			return new WP_Error( 'sortcapy_too_early', __( 'Call sortcapy_classify() on init or later: the SortCapy sources are not registered yet.', 'sortcapy' ), array( 'status' => 500 ) );
		}
		return Plugin::instance()->container()->get( Submission::class )->submit( $source_id, $text, $context, $options, Submission::VIA_PHP );
	}
}//end if
