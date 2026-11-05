<?php
/**
 * "Test connection".
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jev;

/**
 * Sends the smallest useful real request (one Noul question about a fixed
 * sentence, a few dozen input tokens) and reports what happened. The test
 * ignores the circuit breaker, so that the site owner can check a key while
 * calls are paused, and closes it when it succeeds.
 */
final class ConnectionTester {

	/**
	 * Fixed state: no site content ever leaves the site during a test.
	 */
	public const STATE = 'SortCapy connection test: this short sentence checks that the API key works.';

	/**
	 * Builds the tester.
	 *
	 * @param Client $client Jev client.
	 * @param Clock  $clock  Time source.
	 */
	public function __construct(
		private Client $client,
		private Clock $clock,
	) {
	}

	/**
	 * Runs the test.
	 *
	 * @param Connection $connection Provider, model and key.
	 * @return array{ok: bool, provider: string, model_requested: string, model_served: string|null, latency_ms: int, usage: array{input_tokens: int, output_tokens: int, cost: float|null}|null, error: array{code: string, message: string, upstream_status: int}|null}
	 */
	public function test( Connection $connection ): array {
		$questions = new QuestionSet(
			array(
				'is_test' => new NoulQuestion( 'Is this text a connection test message?' ),
			)
		);

		$start = $this->clock->now();
		try {
			$result = $this->client->system_one(
				$connection,
				self::STATE,
				$questions,
				new RequestOptions( timeout: 10.0, budget: 20.0, max_retries: 1, respect_breaker: false )
			);

			return array(
				'ok'              => true,
				'provider'        => $connection->profile->id->value,
				'model_requested' => $connection->model,
				'model_served'    => $result->model,
				'latency_ms'      => $this->elapsed( $start ),
				'usage'           => $result->usage->to_array(),
				'error'           => null,
			);
		} catch ( JevException $error ) {
			return array(
				'ok'              => false,
				'provider'        => $connection->profile->id->value,
				'model_requested' => $connection->model,
				'model_served'    => null,
				'latency_ms'      => $this->elapsed( $start ),
				'usage'           => null,
				'error'           => array(
					'code'            => $error->kind->value,
					'message'         => $error->user_message(),
					'upstream_status' => $error->http_status,
				),
			);
		}//end try
	}

	/**
	 * Milliseconds since $start.
	 *
	 * @param float $start Start time.
	 */
	private function elapsed( float $start ): int {
		return (int) round( ( $this->clock->now() - $start ) * 1000 );
	}
}
