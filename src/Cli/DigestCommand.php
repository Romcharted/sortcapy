<?php
/**
 * `wp sortcapy digest` commands.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Cli;

use SortCapy\Digest\DigestStore;
use SortCapy\Digest\WeeklySummary;
use WP_CLI;
use WP_CLI\Utils;
use WP_User;

/**
 * The weekly summary e-mail (lot 20.5): its setting is on SortCapy >
 * Settings, or `wp option` for scripts.
 */
final class DigestCommand {

	/**
	 * Builds the command.
	 *
	 * @param DigestStore   $store   Setting.
	 * @param WeeklySummary $summary The e-mail.
	 */
	public function __construct( private DigestStore $store, private WeeklySummary $summary ) {
	}

	/**
	 * Shows whether the summary is sent, when, to how many people, and the
	 * last send.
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
	 *     wp sortcapy digest status
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 *
	 * @phpstan-param list<string> $args
	 */
	public function status( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WP-CLI signature.
		$settings = $this->store->get();
		$status   = $this->summary->status();
		$last     = $status['last'];
		$row      = array(
			'enabled'    => $settings->enabled ? 'yes' : 'no',
			'day'        => (string) $settings->day,
			'recipients' => (string) count( $settings->recipients ),
			'next'       => (string) ( $status['next'] ?? '' ),
			'last_week'  => null === $last ? '' : $last['week'],
			'last_sent'  => null === $last ? '' : $last['sent_at'],
			'sent'       => null === $last ? '' : (string) $last['sent'],
			'failed'     => null === $last ? '' : (string) $last['failed'],
			'skipped'    => null === $last ? '' : $last['skipped'],
		);
		Utils\format_items( $assoc_args['format'] ?? 'table', array( $row ), array_keys( $row ) );
	}

	/**
	 * Prints the e-mail of last week, as a user would get it.
	 *
	 * ## OPTIONS
	 *
	 * [--recipient=<id>]
	 * : The recipient (their language and unsubscribe link). Default: none.
	 *
	 * [--format=<format>]
	 * : Which part.
	 * ---
	 * default: text
	 * options:
	 *   - text
	 *   - html
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp sortcapy digest preview
	 *     wp sortcapy digest preview --format=html > summary.html
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 *
	 * @phpstan-param list<string> $args
	 */
	public function preview( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WP-CLI signature.
		$user = isset( $assoc_args['recipient'] ) ? $this->user( (int) $assoc_args['recipient'] ) : null;
		$mail = $this->summary->compose( $user, false, false );
		if ( 'html' === ( $assoc_args['format'] ?? 'text' ) ) {
			WP_CLI::log( $mail['html'] );
			return;
		}
		WP_CLI::log( $mail['subject'] );
		WP_CLI::log( '' );
		WP_CLI::log( rtrim( $mail['text'] ) );
	}

	/**
	 * Sends the e-mail of last week now.
	 *
	 * Without --test, it goes to every recipient of the setting, like the
	 * weekly send (which still runs on its day). With --test, only to one
	 * user, marked as a test, without an unsubscribe link.
	 *
	 * ## OPTIONS
	 *
	 * [--test]
	 * : Send a test to --recipient only.
	 *
	 * [--recipient=<id>]
	 * : The user who gets the test.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sortcapy digest send --test --recipient=1
	 *     wp sortcapy digest send
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 *
	 * @phpstan-param list<string> $args
	 */
	public function send( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WP-CLI signature.
		if ( isset( $assoc_args['test'] ) ) {
			if ( ! isset( $assoc_args['recipient'] ) ) {
				WP_CLI::error( 'A test needs --recipient=<id>.' );
			}
			$user = $this->user( (int) $assoc_args['recipient'] );
			if ( ! $this->summary->send_to( $user, true ) ) {
				WP_CLI::error( 'wp_mail() could not send the e-mail.' );
			}
			WP_CLI::success( sprintf( 'Test sent to user %d.', $user->ID ) );
			return;
		}

		$settings = $this->store->get();
		if ( array() === $settings->recipients ) {
			WP_CLI::error( 'Nobody is on the list: choose the recipients in SortCapy > Settings.' );
		}
		$sent = 0;
		foreach ( $settings->recipients as $user_id ) {
			if ( ! DigestStore::can_receive( $user_id ) ) {
				WP_CLI::warning( sprintf( 'User %d can no longer receive it: skipped.', $user_id ) );
				continue;
			}
			if ( $this->summary->send_to( $this->user( $user_id ) ) ) {
				++$sent;
			} else {
				WP_CLI::warning( sprintf( 'wp_mail() could not send the e-mail to user %d.', $user_id ) );
			}
		}
		WP_CLI::success( sprintf( 'Sent to %d of %d recipients.', $sent, count( $settings->recipients ) ) );
	}

	/**
	 * A user, or an error.
	 *
	 * @param int $id User ID.
	 */
	private function user( int $id ): WP_User {
		$user = get_userdata( $id );
		if ( ! $user instanceof WP_User ) {
			WP_CLI::error( sprintf( 'No user %d.', $id ) );
		}
		return $user;
	}
}
