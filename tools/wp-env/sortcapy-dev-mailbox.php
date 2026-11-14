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
 * - An HTML e-mail (the weekly summary, lot 20.5) is shown as mail clients
 *   show it, in a sandboxed frame with its embedded images, next to its
 *   plain-text part and headers.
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
		$headers = is_array( $headers ) ? array_values( array_map( 'strval', $headers ) ) : array_filter( explode( "\n", str_replace( "\r", '', (string) $headers ) ) );
		$stored  = get_option( SORTCAPY_DEV_MAILBOX, array() );
		$stored  = is_array( $stored ) ? $stored : array();

		// The plain-text part of an HTML e-mail is set on PHPMailer in
		// phpmailer_init, which a short-circuited wp_mail() never fires: run
		// the listeners on a throwaway mailer to read it.
		$alt = '';
		if ( has_action( 'phpmailer_init' ) ) {
			require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
			require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
			$mailer = new PHPMailer\PHPMailer\PHPMailer( true );
			do_action_ref_array( 'phpmailer_init', array( &$mailer ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook, fired on a throwaway mailer.
			$alt = (string) $mailer->AltBody; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer's property.
		}
		$html = 0 < count( preg_grep( '/^content-type:\s*text\/html/i', $headers ) );

		// Embedded images (wp_mail() $embeds, WordPress 6.9+): Content-ID => file.
		$embeds = array();
		foreach ( (array) ( $atts['embeds'] ?? array() ) as $cid => $path ) {
			$embeds[ (string) $cid ] = (string) $path;
		}

		array_unshift(
			$stored,
			array(
				'time'    => time(),
				'to'      => is_array( $to ) ? array_values( array_map( 'strval', $to ) ) : array_map( 'trim', explode( ',', (string) $to ) ),
				'subject' => (string) ( $atts['subject'] ?? '' ),
				'message' => (string) ( $atts['message'] ?? '' ),
				'headers' => $headers,
				'html'    => $html,
				'alt'     => $alt,
				'embeds'  => $embeds,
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
				foreach ( $messages as $index => $message ) {
					$body = (string) ( $message['message'] ?? '' );
					if ( ! empty( $message['html'] ) ) {
						// Embedded images shown inline: cid: becomes a data URI.
						foreach ( (array) ( $message['embeds'] ?? array() ) as $cid => $path ) {
							if ( is_readable( (string) $path ) ) {
								// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- A local image as a data URI.
								$body = str_replace( 'cid:' . $cid, 'data:image/png;base64,' . base64_encode( (string) file_get_contents( (string) $path ) ), $body );
							}
						}
						// The e-mail in a sandboxed frame: no script, no style leaking either way.
						$shown = sprintf(
							'<iframe class="sortcapy-mail-html" title="%1$s" sandbox="" srcdoc="%2$s" style="width:680px;height:1100px;border:1px solid #c3c4c7;background:#fff"></iframe>',
							esc_attr( 'E-mail ' . ( $index + 1 ) ),
							esc_attr( $body )
						);
						if ( '' !== (string) ( $message['alt'] ?? '' ) ) {
							$shown .= sprintf( '<details class="sortcapy-mail-text"><summary>Plain-text part</summary><pre style="white-space:pre-wrap">%s</pre></details>', esc_html( (string) $message['alt'] ) );
						}
						$shown .= sprintf( '<details class="sortcapy-mail-headers"><summary>Headers</summary><pre style="white-space:pre-wrap">%s</pre></details>', esc_html( implode( "\n", (array) ( $message['headers'] ?? array() ) ) ) );
					} else {
						$shown = sprintf( '<pre style="white-space:pre-wrap">%s</pre>', esc_html( wp_strip_all_tags( $body ) ) );
					}//end if
					printf(
						'<tr><td>%1$s</td><td class="sortcapy-mail-to">%2$s</td><td class="sortcapy-mail-subject">%3$s</td><td><details><summary>Show</summary>%4$s</details></td></tr>',
						esc_html( wp_date( 'Y-m-d H:i:s', (int) ( $message['time'] ?? 0 ) ) ),
						esc_html( implode( ', ', (array) ( $message['to'] ?? array() ) ) ),
						esc_html( (string) ( $message['subject'] ?? '' ) ),
						$shown // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
					);
				}//end foreach
				echo '</tbody></table></div>';
			}
		);
	}
);
