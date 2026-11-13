<?php
/**
 * Error categories.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jev;

/**
 * What went wrong, independent of the provider's error body. The HTTP mapping
 * follows https://docs.typesafe.ai/api/errors.md, plus the 402, 403, 404 and
 * 5xx answers documented by OpenRouter and Vercel.
 */
enum ErrorKind: string {

	case Authentication  = 'authentication';
	case PaymentRequired = 'payment_required';
	case Forbidden       = 'forbidden';
	case NotFound        = 'not_found';
	case BadRequest      = 'bad_request';
	case Validation      = 'validation';
	case RateLimited     = 'rate_limited';
	case Overloaded      = 'overloaded';
	case Server          = 'server';
	case Timeout         = 'timeout';
	case Network         = 'network';
	case InvalidResponse = 'invalid_response';
	case CircuitOpen     = 'circuit_open';
	case NotConfigured   = 'not_configured';
	case KeyUnreadable   = 'key_unreadable';

	/**
	 * The provider declined to judge this content: Google's safety filters
	 * (400 safety, prohibited_content…), OpenRouter's moderation (403 with
	 * the flagged input) or a `refusal` answer. The item goes to a human; the
	 * same request would be refused again.
	 */
	case Blocked = 'blocked';

	/**
	 * The provider refused a request because of its images (a 413, or a 400
	 * or 422 on a request that carried some): too large, a size or type it
	 * does not take. Never retried as is; the caller sends the text alone.
	 */
	case ImageRejected = 'image_rejected';

	/**
	 * Category of a failed request that carried images: a size limit (413)
	 * or a refused request (400, 422) is about the images.
	 *
	 * @param int       $status HTTP status.
	 * @param ErrorKind $kind   Category without images in mind.
	 */
	public static function with_images( int $status, ErrorKind $kind ): self {
		return 413 === $status || in_array( $kind, array( self::BadRequest, self::Validation ), true ) ? self::ImageRejected : $kind;
	}

	/**
	 * Codes of Google's `error.code` when its input safety filters block a
	 * request (https://aistudio.google.com/docs/decisions-api#request).
	 */
	public const GOOGLE_BLOCKED_CODES = array( 'safety', 'prohibited_content', 'blocklist', 'image_safety', 'content_blocked' );

	/**
	 * Category of an error response, reading the body where the status alone
	 * is ambiguous: a 400 from Google's safety filters and a 403 from
	 * OpenRouter's moderation are about the content, not the request or the
	 * key.
	 *
	 * @param int          $status HTTP status.
	 * @param array<mixed> $body   Decoded error body (empty when not JSON).
	 */
	public static function from_response( int $status, array $body ): self {
		$error = isset( $body['error'] ) && is_array( $body['error'] ) ? $body['error'] : array();
		if ( 400 === $status && isset( $error['code'] ) && in_array( $error['code'], self::GOOGLE_BLOCKED_CODES, true ) ) {
			return self::Blocked;
		}
		$metadata = isset( $error['metadata'] ) && is_array( $error['metadata'] ) ? $error['metadata'] : array();
		if ( 403 === $status && ( isset( $metadata['reasons'] ) || isset( $metadata['flagged_input'] ) ) ) {
			return self::Blocked;
		}
		return self::from_status( $status );
	}

	/**
	 * Whether the provider refused the key or the account: every request
	 * would fail the same way until the owner changes something. (Static
	 * because PHPCompatibility does not yet understand $this in enums.)
	 *
	 * @param ErrorKind $kind Category.
	 */
	public static function is_key_refused( ErrorKind $kind ): bool {
		return in_array( $kind, array( self::Authentication, self::PaymentRequired, self::Forbidden ), true );
	}

	/**
	 * Category of an HTTP status code (2xx excluded).
	 *
	 * @param int $status HTTP status.
	 */
	public static function from_status( int $status ): self {
		return match ( true ) {
			401 === $status => self::Authentication,
			402 === $status => self::PaymentRequired,
			403 === $status => self::Forbidden,
			404 === $status => self::NotFound,
			408 === $status => self::Timeout,
			422 === $status => self::Validation,
			429 === $status => self::RateLimited,
			529 === $status => self::Overloaded,
			$status >= 500 && $status <= 599 => self::Server,
			$status >= 400 && $status <= 499 => self::BadRequest,
			default => self::InvalidResponse,
		};
	}

	/**
	 * Whether waiting and sending the same request again can succeed.
	 * Mirrors the official SDK policy: 408, 429, 5xx and connection errors.
	 * (Static because PHPCompatibility does not yet understand $this in enums.)
	 *
	 * @param ErrorKind $kind Category.
	 */
	public static function is_transient( ErrorKind $kind ): bool {
		return in_array( $kind, array( self::RateLimited, self::Overloaded, self::Server, self::Timeout, self::Network ), true );
	}
}
