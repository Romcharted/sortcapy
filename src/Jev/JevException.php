<?php
/**
 * Jev client error.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jev;

use RuntimeException;

// Exception messages are plain text for logs and WP-CLI; anything rendered as
// HTML is escaped by the caller.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * A typed failure of a Jev call. getMessage() is a technical English message
 * for logs; user_message() is the translated sentence shown in wp-admin.
 * Neither ever contains the API key: details from the network are redacted
 * by the client before they get here.
 */
final class JevException extends RuntimeException {

	/**
	 * Longest provider detail kept, in characters.
	 */
	private const DETAIL_MAX = 300;

	/**
	 * Detail of a NotConfigured error when the account identifier, not the
	 * key, is missing.
	 */
	public const ACCOUNT_MISSING = 'account_id';

	/**
	 * Provider detail (redacted, single line, truncated).
	 *
	 * @var string
	 */
	public readonly string $detail;

	/**
	 * Builds the exception.
	 *
	 * @param ErrorKind  $kind        Category.
	 * @param string     $provider    Provider label, for messages.
	 * @param int        $http_status HTTP status, 0 when no response arrived.
	 * @param string     $detail      Provider detail, already redacted.
	 * @param float|null $retry_after Seconds the provider asked to wait.
	 */
	public function __construct(
		public readonly ErrorKind $kind,
		public readonly string $provider,
		public readonly int $http_status = 0,
		string $detail = '',
		public readonly ?float $retry_after = null,
	) {
		$this->detail = self::clean_detail( $detail );
		parent::__construct(
			sprintf(
				'Jev request to %1$s failed (%2$s%3$s)%4$s',
				$provider,
				$kind->value,
				$http_status > 0 ? ', HTTP ' . $http_status : '',
				'' === $this->detail ? '.' : ': ' . $this->detail
			)
		);
	}

	/**
	 * The sentence shown to the site owner.
	 */
	public function user_message(): string {
		$provider = $this->provider;

		return match ( $this->kind ) {
			/* translators: %s: provider name, e.g. OpenRouter. */
			ErrorKind::Authentication  => sprintf( __( '%s rejected this API key. Check that you copied the whole key, for the provider selected above, and that it has not been revoked or expired.', 'sortcapy' ), $provider ),
			/* translators: %s: provider name. */
			ErrorKind::PaymentRequired => sprintf( __( '%s says the account has no credit left. Add credit on the provider\'s website, then test again.', 'sortcapy' ), $provider ),
			/* translators: %s: provider name. */
			ErrorKind::Forbidden       => sprintf( __( '%s accepted the key but refused the request. Check the key\'s permissions and the account settings.', 'sortcapy' ), $provider ),
			/* translators: %s: provider name. */
			ErrorKind::NotFound        => sprintf( __( '%s does not know this model or endpoint. Pick another model.', 'sortcapy' ), $provider ),
			/* translators: %s: provider name. */
			ErrorKind::BadRequest      => sprintf( __( '%s refused the request. If you enabled a privacy option, the account may not support it.', 'sortcapy' ), $provider ),
			/* translators: %s: provider name. */
			ErrorKind::Validation      => sprintf( __( '%s could not read the request. This is a SortCapy bug: please report it.', 'sortcapy' ), $provider ),
			/* translators: %s: provider name. */
			ErrorKind::RateLimited     => sprintf( __( '%s is limiting requests right now. Wait a minute and try again.', 'sortcapy' ), $provider ),
			/* translators: %s: provider name. */
			ErrorKind::Overloaded      => sprintf( __( '%s is overloaded right now. Try again in a few minutes.', 'sortcapy' ), $provider ),
			/* translators: %s: provider name. */
			ErrorKind::Server          => sprintf( __( '%s had a server error. Try again in a few minutes.', 'sortcapy' ), $provider ),
			/* translators: %s: provider name. */
			ErrorKind::Timeout         => sprintf( __( '%s did not answer in time. Try again in a few minutes.', 'sortcapy' ), $provider ),
			/* translators: %s: provider name. */
			ErrorKind::Network         => sprintf( __( 'Your site could not reach %s. Check that the server can make outgoing HTTPS requests.', 'sortcapy' ), $provider ),
			/* translators: %s: provider name. */
			ErrorKind::InvalidResponse => sprintf( __( '%s sent an answer SortCapy could not read.', 'sortcapy' ), $provider ),
			ErrorKind::CircuitOpen     => $this->breaker_message(),
			/* translators: %s: provider name. */
			ErrorKind::Blocked         => sprintf( __( '%s declined to judge this content (its safety filter or moderation blocked it). The item waits for a person in SortCapy > To review.', 'sortcapy' ), $provider ),
			/* translators: %s: provider name. */
			ErrorKind::ImageRejected   => sprintf( __( '%s refused the images of this item (too large, or a size or type it does not take). SortCapy sent the text alone.', 'sortcapy' ), $provider ),
			ErrorKind::NotConfigured   => self::ACCOUNT_MISSING === $this->detail
				/* translators: %s: provider name, e.g. Cloudflare. */
				? sprintf( __( 'No %s account ID is set.', 'sortcapy' ), $provider )
				: __( 'No API key is set for this provider.', 'sortcapy' ),
			ErrorKind::KeyUnreadable   => __( 'The saved API key can no longer be decrypted, because the site\'s security keys changed. Enter the key again.', 'sortcapy' ),
		};//end match
	}

	/**
	 * Why the requests are paused: the detail of a CircuitOpen error is the
	 * ErrorKind that opened the breaker.
	 */
	private function breaker_message(): string {
		$reason = ErrorKind::tryFrom( $this->detail );
		if ( null !== $reason && ErrorKind::is_key_refused( $reason ) ) {
			return sprintf(
				/* translators: %s: provider name. */
				__( '%s refused the API key or the account, so SortCapy paused its requests for a few minutes instead of failing on every visitor. Fix the key or the account in SortCapy > Settings: saving it resumes the requests at once.', 'sortcapy' ),
				$this->provider
			);
		}
		return __( 'SortCapy paused its requests after repeated errors from the provider. It will try again automatically in a moment.', 'sortcapy' );
	}

	/**
	 * Single line, no markup, bounded length.
	 *
	 * @param string $detail Raw detail.
	 */
	private static function clean_detail( string $detail ): string {
		$detail = (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $detail ) );
		$detail = trim( $detail );
		if ( strlen( $detail ) > self::DETAIL_MAX ) {
			$detail = substr( $detail, 0, self::DETAIL_MAX ) . '…';
		}
		return $detail;
	}
}
