<?php
/**
 * Scripted HTTP responses through pre_http_request.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration\Support;

use WP_Error;

/**
 * Answers every outgoing request with the next scripted response and records
 * what was sent. Nothing ever leaves the test container.
 */
final class FakeHttp {

	/** @var list<array{url: string, args: array<string, mixed>}> */
	public array $requests = array();

	/** @var list<array<string, mixed>|WP_Error> */
	private array $queue = array();

	private ?\Closure $filter = null;

	private ?\Closure $responder = null;

	public function install(): self {
		$this->filter = function ( $preempt, array $args, string $url ) {
			$this->requests[] = array(
				'url'  => $url,
				'args' => $args,
			);
			if ( array() !== $this->queue ) {
				return array_shift( $this->queue );
			}
			if ( null !== $this->responder ) {
				return ( $this->responder )( $args, $url );
			}
			return new WP_Error( 'http_request_failed', 'No scripted response left.' );
		};
		add_filter( 'pre_http_request', $this->filter, 100, 3 );
		return $this;
	}

	public function uninstall(): void {
		if ( null !== $this->filter ) {
			remove_filter( 'pre_http_request', $this->filter, 100 );
		}
	}

	/**
	 * @param array<string, string> $headers Response headers.
	 */
	public function respond( int $status, string $body, array $headers = array() ): self {
		$this->queue[] = self::response( $status, $body, $headers );
		return $this;
	}

	/**
	 * Answers every request once the queue is empty (bulk tests).
	 *
	 * @param \Closure $responder fn( array $args, string $url ): array|WP_Error.
	 */
	public function respond_with( \Closure $responder ): self {
		$this->responder = $responder;
		return $this;
	}

	/**
	 * A response array as wp_remote_post() returns it.
	 *
	 * @param array<string, string> $headers Response headers.
	 * @return array<string, mixed>
	 */
	public static function response( int $status, string $body, array $headers = array() ): array {
		return array(
			'headers'  => $headers,
			'body'     => $body,
			'response' => array(
				'code'    => $status,
				'message' => get_status_header_desc( $status ),
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	public function fail( string $message ): self {
		$this->queue[] = new WP_Error( 'http_request_failed', $message );
		return $this;
	}

	/**
	 * A valid answer to one Noul question named $id.
	 */
	public static function noul_body( string $id = 'is_test', float $probability = 0.97, string $model = 'typesafe/jev-1.14-20261014' ): string {
		return (string) wp_json_encode(
			array(
				'id'       => 'gen-dec-test',
				'model'    => $model,
				'provider' => 'TypeSafe',
				'answers'  => array(
					$id => array(
						'type' => 'noul',
						'noul' => $probability,
					),
				),
				'usage'    => array(
					'input_tokens'  => 290,
					'output_tokens' => 21,
					'cost'          => 0.00001218,
				),
			)
		);
	}

	/**
	 * A valid answer to the Choice question "category" of a Source.
	 *
	 * @param array<string, float> $others Probabilities of the other labels.
	 */
	public static function choice_body( string $choice, float $confidence, array $others = array(), string $model = 'typesafe/jev-1.14-20261014' ): string {
		return (string) wp_json_encode(
			array(
				'id'      => 'gen-dec-test',
				'model'   => $model,
				'answers' => array(
					'category' => array(
						'type'          => 'choice',
						'choice'        => $choice,
						'confidence'    => $confidence,
						'probabilities' => array( $choice => $confidence ) + $others,
					),
				),
				'usage'   => array(
					'input_tokens'  => 310,
					'output_tokens' => 24,
					'cost'          => 0.00001302,
				),
			)
		);
	}

	/**
	 * Decoded JSON body of request $index.
	 *
	 * @return array<string, mixed>
	 */
	public function sent_body( int $index = 0 ): array {
		return json_decode( (string) $this->requests[ $index ]['args']['body'], true );
	}
}
