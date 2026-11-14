<?php
/**
 * Unsubscribe links of the weekly summary.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Digest;

/**
 * A signed link per recipient that takes them off the list without logging
 * in: `admin-post.php?action=sortcapy_digest_unsubscribe&user=…&token=…`.
 *
 * - The token is an HMAC of the site and the user ID with a secret of the
 *   site; it only works for that account, on that site.
 * - Opening the link (GET) only shows a confirmation page: mail scanners
 *   follow links, and must not unsubscribe anyone.
 * - A POST unsubscribes: the button of that page, or the one-click
 *   unsubscribe of the mail client (RFC 8058, `List-Unsubscribe-Post`).
 */
final class Unsubscribe {

	public const ACTION = 'sortcapy_digest_unsubscribe';

	/**
	 * Builds the service.
	 *
	 * @param DigestStore $store Setting.
	 */
	public function __construct( private DigestStore $store ) {
	}

	/**
	 * The link of one recipient.
	 *
	 * @param int $user_id User ID.
	 */
	public function url( int $user_id ): string {
		return add_query_arg(
			array(
				'action' => self::ACTION,
				'user'   => $user_id,
				'token'  => $this->token( $user_id ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * The token of one recipient on this site.
	 *
	 * @param int $user_id User ID.
	 */
	public function token( int $user_id ): string {
		return substr( hash_hmac( 'sha256', 'sortcapy-digest-unsubscribe|' . get_current_blog_id() . '|' . $user_id, $this->store->secret() ), 0, 32 );
	}

	/**
	 * Whether a token is the one of this recipient.
	 *
	 * @param int    $user_id User ID.
	 * @param string $token   Token from the link.
	 */
	public function verify( int $user_id, string $token ): bool {
		return $user_id > 0 && hash_equals( $this->token( $user_id ), $token );
	}

	/**
	 * The admin-post handler, logged in or not.
	 */
	public function handle(): void {
		// phpcs:disable WordPress.Security.NonceVerification -- The signed token is the proof: the link is opened from a mailbox, often logged out.
		$user_id = isset( $_REQUEST['user'] ) ? absint( wp_unslash( $_REQUEST['user'] ) ) : 0;
		$token   = isset( $_REQUEST['token'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['token'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification
		$title = __( 'SortCapy weekly summary', 'sortcapy' );

		if ( ! $this->verify( $user_id, $token ) ) {
			wp_die( esc_html__( 'This unsubscribe link is not valid. Ask an administrator of the site to take you off the list in SortCapy > Settings.', 'sortcapy' ), esc_html( $title ), array( 'response' => 403 ) );
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( 'POST' === $method ) {
			$this->store->remove_recipient( $user_id );
			wp_die(
				'<h1>' . esc_html( $title ) . '</h1><p>' . esc_html__( 'Done: you will no longer receive the SortCapy weekly summary of this site.', 'sortcapy' ) . '</p>',
				esc_html( $title ),
				array( 'response' => 200 )
			);
		}

		$listed = in_array( $user_id, $this->store->get()->recipients, true );
		wp_die(
			'<h1>' . esc_html( $title ) . '</h1>'
			. ( $listed
				? sprintf(
					'<p>%1$s</p><form method="post" action="%2$s"><p><button type="submit" class="button button-primary button-large">%3$s</button></p></form>',
					esc_html(
						sprintf(
							/* translators: %s: site name. */
							__( 'Stop receiving the SortCapy weekly summary of %s?', 'sortcapy' ),
							get_bloginfo( 'name' )
						)
					),
					esc_url( $this->url( $user_id ) ),
					esc_html__( 'Unsubscribe', 'sortcapy' )
				)
				: '<p>' . esc_html__( 'You are not on the list of the SortCapy weekly summary of this site.', 'sortcapy' ) . '</p>' ),
			esc_html( $title ),
			array( 'response' => 200 )
		);
	}
}
