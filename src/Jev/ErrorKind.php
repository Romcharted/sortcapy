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
