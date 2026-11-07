<?php
/**
 * Plugin Name: SortCapy dev mailbox
 * Description: Development only (wp-env): keeps every e-mail WordPress sends instead of sending it, and lists them under Tools > Mailbox.
 *
 * The wp-env sites have no mail server: without this, form notifications vanish and the
 * routing of a form entry cannot be checked by hand. Mailpit would need a
 * Docker service that wp-env does not manage; an option and a page are
 * enough to read who received what.
 *
 * - The 50 latest messages are kept in the `sortcapy_dev_mailbox` option
 *   (`wp option get sortcapy_dev_mailbox --format=json`).
 * - PHPUnit is left alone: the WordPress test suite captures mail itself.
 *
 * @package SortCapy
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// The WordPress test bootstrap defines DIR_TESTDATA; its MockPHPMailer
// captures mail there.
if ( defined( 'DIR_TESTDATA' ) ) {
	return;
}

const SORTCAPY_DEV_MAILBOX = 'sortcapy_dev_mailbox';

add_filter(
	'pre_wp_mail',
	static function ( $short_circuit, array $atts ) {
		if ( null !== $short_circuit ) {
			return $short_circuit;
		}
		$to      = $atts['to'] ?? array();
		$headers = $atts['headers'] ?? array();
		$stored  = get_option( SORTCAPY_DEV_MAILBOX, array() );
		$stored  = is_array( $stored ) ? $stored : array();

		array_unshift(
			$stored,
			array(
				'time'    => time(),
				'to'      => is_array( $to ) ? array_values( array_map( 'strval', $to ) ) : array_map( 'trim', explode( ',', (string) $to ) ),
				'subject' => (string) ( $atts['subject'] ?? '' ),
				'message' => (string) ( $atts['message'] ?? '' ),
				'headers' => is_array( $headers ) ? array_values( array_map( 'strval', $headers ) ) : array_filter( explode( "\n", str_replace( "\r", '', (string) $headers ) ) ),
			)
		);
		update_option( SORTCAPY_DEV_MAILBOX, array_slice( $stored, 0, 50 ), false );

		// Sent, as far as the caller knows.
		return true;
	},
	10,
	2
);

add_action(
	'admin_menu',
	static function (): void {
		add_management_page(
			'Mailbox (dev)',
			'Mailbox (dev)',
			'manage_options',
			'sortcapy-dev-mailbox',
			static function (): void {
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked just below.
				if ( isset( $_POST['sortcapy_dev_mailbox_clear'] ) ) {
					check_admin_referer( 'sortcapy_dev_mailbox_clear' );
					delete_option( SORTCAPY_DEV_MAILBOX );
				}
				$messages = get_option( SORTCAPY_DEV_MAILBOX, array() );
				$messages = is_array( $messages ) ? $messages : array();

				echo '<div class="wrap"><h1>Mailbox (dev)</h1>';
				echo '<p>E-mails WordPress tried to send on this development site. Nothing leaves it.</p>';
				echo '<form method="post">';
				wp_nonce_field( 'sortcapy_dev_mailbox_clear' );
				submit_button( 'Empty the mailbox', 'secondary', 'sortcapy_dev_mailbox_clear', false );
				echo '</form>';

				if ( array() === $messages ) {
					echo '<p><em>No e-mail yet.</em></p></div>';
					return;
				}

				echo '<table class="widefat striped" id="sortcapy-dev-mailbox"><thead><tr><th>Date</th><th>To</th><th>Subject</th><th>Message</th></tr></thead><tbody>';
				foreach ( $messages as $message ) {
					printf(
						'<tr><td>%1$s</td><td class="sortcapy-mail-to">%2$s</td><td class="sortcapy-mail-subject">%3$s</td><td><details><summary>Show</summary><pre style="white-space:pre-wrap">%4$s</pre></details></td></tr>',
						esc_html( wp_date( 'Y-m-d H:i:s', (int) ( $message['time'] ?? 0 ) ) ),
						esc_html( implode( ', ', (array) ( $message['to'] ?? array() ) ) ),
						esc_html( (string) ( $message['subject'] ?? '' ) ),
						esc_html( wp_strip_all_tags( (string) ( $message['message'] ?? '' ) ) )
					);
				}
				echo '</tbody></table></div>';
			}
		);
	}
);
