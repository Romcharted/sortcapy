<?php
/**
 * Jev client.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jev;

use InvalidArgumentException;
use SortCapy\Providers\WpAiClientProvider;
use WP_Error;

// Exception messages are plain text for logs and WP-CLI, built from internal
// identifiers; they are never rendered as HTML.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Sends one System One request (a state and typed questions) to the selected
 * provider and model. The provider profile gives the URL, the body shape
 * (native, or wrapped in `input` on Cloudflare's universal endpoint) and the
 * privacy fields and headers; the answers are the same everywhere.
 *
 * Security: the key travels only in the Authorization header, over verified
 * HTTPS, with redirects disabled (a redirect would carry the header to another
 * host). The default WordPress user agent, which contains the site URL, is
 * replaced. Provider details are redacted before they reach an exception.
 */
final class Client {

	/**
	 * Largest response read, in bytes. Real answers are a few kilobytes.
	 */
	private const MAX_RESPONSE_BYTES = 1048576;

	/**
	 * Shortest timeout worth a retry, in seconds: below it, the retry would
	 * only add a request bound to time out.
	 */
	public const MIN_ATTEMPT = 0.5;

	/**
	 * Builds the client.
	 *
	 * @param RetryPolicy        $policy    Retry policy.
	 * @param CircuitBreaker     $breaker   Global breaker.
	 * @param ResponseParser     $parser    Response parser.
	 * @param Clock              $clock     Time source.
	 * @param WpAiClientProvider $connector The WordPress AI connector (ProviderId::WpAiClient).
	 */
	public function __construct(
		private RetryPolicy $policy,
		private CircuitBreaker $breaker,
		private ResponseParser $parser,
		private Clock $clock,
		private WpAiClientProvider $connector,
	) {
	}

	/**
	 * Asks every question about the same state in one request.
	 *
	 * @param Connection                      $connection Provider, model and key.
	 * @param string|array<int|string, mixed> $state      What to decide about (string, object or list).
	 * @param QuestionSet                     $questions  Questions.
	 * @param RequestOptions|null             $options    Timeout and retries.
	 * @throws JevException When the call fails.
	 * @throws InvalidArgumentException Before any call, when the request cannot be built.
	 */
	public function system_one( Connection $connection, string|array $state, QuestionSet $questions, ?RequestOptions $options = null ): Result {
		$options  = $options ?? new RequestOptions();
		$provider = $connection->profile->label;
		// The active model's breaker, unless the call brings its own (the
		// shadow model's, lot 20.2).
		$breaker = $options->breaker ?? $this->breaker;

		if ( $options->respect_breaker && $breaker->is_open() ) {
			// The detail names why the breaker opened, so the message can say
			// "key refused" rather than "provider failing".
			throw new JevException( ErrorKind::CircuitOpen, $breaker->provider() ?? $provider, 0, $breaker->reason()->value ?? '', $breaker->remaining() );
		}

		$connector = ProviderId::WpAiClient === $connection->profile->id;
		if ( $connector && ( '' === $state || array() === $state ) ) {
			throw new InvalidArgumentException( 'A Jev request needs a non-empty state.' );
		}
		$body    = $connector ? '' : $this->body( $connection, $state, $questions );
		$start   = $this->clock->now();
		$retry   = 0;
		$attempt = $options;

		while ( true ) {
			try {
				$result = $connector
					? $this->connector->classify( $state, $questions, $attempt )
					: $this->send( $connection, $body, $questions, $attempt );
				$breaker->reset();
				return $result;
			} catch ( JevException $error ) {
				$delay = $this->policy->delay( $retry, $error->retry_after );
				// What a retry would have left of the budget once the delay is
				// over: it gets that as its timeout, so the budget holds even
				// when every attempt times out (lot 20: 2.5 s, then 2.5 s more,
				// kept a visitor 5.4 s with a 3 s budget).
				$left = $options->budget - ( $this->clock->now() - $start ) - $delay;

				if ( $retry >= $options->max_retries || $left < self::MIN_ATTEMPT || ! $this->policy->is_retryable( $error ) ) {
					if ( $options->respect_breaker && $this->policy->trips_breaker( $error ) ) {
						$breaker->trip( $this->policy->cool_down( $error ), $error->kind, $provider );
					}
					throw $error;
				}

				$this->clock->sleep( $delay );
				++$retry;
				$attempt = $options->with_timeout( $left );
			}//end try
		}//end while
	}

	/**
	 * JSON body. `questions` is always an object; UTF-8 is kept as is.
	 *
	 * @param Connection                      $connection Provider and model.
	 * @param string|array<int|string, mixed> $state      State.
	 * @param QuestionSet                     $questions  Questions.
	 * @throws InvalidArgumentException When the body cannot be encoded.
	 */
	private function body( Connection $connection, string|array $state, QuestionSet $questions ): string {
		if ( '' === $state || array() === $state ) {
			throw new InvalidArgumentException( 'A Jev request needs a non-empty state.' );
		}

		$payload = $connection->profile->payload( $connection->model_profile, $state, $questions->to_wire(), $connection->privacy );

		$body = wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION );
		if ( false === $body ) {
			throw new InvalidArgumentException( 'The Jev request could not be encoded as JSON (invalid UTF-8 or non-finite number).' );
		}
		return $body;
	}

	/**
	 * One HTTP attempt.
	 *
	 * @param Connection     $connection Provider, model and key.
	 * @param string         $body       JSON body.
	 * @param QuestionSet    $questions  Questions.
	 * @param RequestOptions $options    Timeout.
	 * @throws JevException When the attempt fails.
	 */
	private function send( Connection $connection, string $body, QuestionSet $questions, RequestOptions $options ): Result {
		$provider = $connection->profile->label;
		$response = wp_safe_remote_post(
			$connection->endpoint(),
			array(
				'timeout'             => $options->timeout,
				'redirection'         => 0,
				'sslverify'           => true,
				'httpversion'         => '1.1',
				'user-agent'          => 'SortCapy/' . SORTCAPY_VERSION,
				'limit_response_size' => self::MAX_RESPONSE_BYTES,
				'headers'             => $connection->headers(),
				'body'                => $body,
				'data_format'         => 'body',
			)
		);

		if ( $response instanceof WP_Error ) {
			throw $this->network_error( $response, $connection );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$text   = (string) wp_remote_retrieve_body( $response );

		if ( $status >= 200 && $status < 300 ) {
			return $this->parser->parse( $text, $questions, $connection->model, $provider );
		}

		$retry_after = RetryPolicy::parse_retry_after(
			$this->header( $response, 'retry-after' ),
			$this->header( $response, 'retry-after-ms' ),
			$this->clock->now()
		);

		$decoded = json_decode( $text, true );
		throw new JevException(
			ErrorKind::from_response( $status, is_array( $decoded ) ? $decoded : array() ),
			$provider,
			$status,
			$connection->redact( $this->error_detail( $text ) ),
			$retry_after
		);
	}

	/**
	 * Timeout or connection error.
	 *
	 * @param WP_Error   $error      Transport error.
	 * @param Connection $connection Connection, for redaction.
	 */
	private function network_error( WP_Error $error, Connection $connection ): JevException {
		$message = $connection->redact( $error->get_error_message() );
		$kind    = 1 === preg_match( '/cURL error 28|timed out|timeout/i', $message ) ? ErrorKind::Timeout : ErrorKind::Network;
		return new JevException( $kind, $connection->profile->label, 0, $message );
	}

	/**
	 * Human-readable detail from the four error shapes: TypeSafe
	 * {detail: string|object|[{loc, msg}]}, OpenRouter {error: {message}},
	 * Vercel {message, error_type}, Cloudflare {errors: [{code, message}]}.
	 *
	 * @param string $body Error body.
	 */
	private function error_detail( string $body ): string {
		$data = json_decode( $body, true );
		if ( ! is_array( $data ) ) {
			return '';
		}

		if ( isset( $data['error']['message'] ) && is_string( $data['error']['message'] ) ) {
			return $data['error']['message'];
		}
		if ( isset( $data['message'] ) && is_string( $data['message'] ) ) {
			return $data['message'];
		}
		if ( isset( $data['errors'] ) && is_array( $data['errors'] ) && array() !== $data['errors'] ) {
			$parts = array();
			foreach ( $data['errors'] as $item ) {
				if ( is_array( $item ) && isset( $item['message'] ) && is_string( $item['message'] ) ) {
					$parts[] = isset( $item['code'] ) && is_scalar( $item['code'] ) ? $item['code'] . ': ' . $item['message'] : $item['message'];
				}
			}
			return implode( '; ', $parts );
		}

		$detail = $data['detail'] ?? null;
		if ( is_string( $detail ) ) {
			return $detail;
		}
		if ( is_array( $detail ) && array_is_list( $detail ) ) {
			$parts = array();
			foreach ( $detail as $item ) {
				if ( is_array( $item ) && isset( $item['msg'] ) && is_string( $item['msg'] ) ) {
					$location = isset( $item['loc'] ) && is_array( $item['loc'] ) ? implode( '.', array_map( 'strval', array_filter( $item['loc'], 'is_scalar' ) ) ) : '';
					$parts[]  = '' === $location ? $item['msg'] : $location . ': ' . $item['msg'];
				}
			}
			return implode( '; ', $parts );
		}
		return is_array( $detail ) ? (string) wp_json_encode( $detail ) : '';
	}

	/**
	 * One response header as a string.
	 *
	 * @param array<mixed> $response WordPress HTTP response.
	 * @param string       $name     Header name.
	 */
	private function header( array $response, string $name ): string {
		$value = wp_remote_retrieve_header( $response, $name );
		return is_array( $value ) ? (string) reset( $value ) : $value;
	}
}
