<?php
/**
 * Response parser.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jev;

// Exception messages are plain text for logs and WP-CLI, built from internal
// identifiers; they are never rendered as HTML.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Turns a 2xx body into a Result, checking it against the questions that were
 * asked. Anything unexpected is an InvalidResponse error rather than a
 * half-filled result.
 */
final class ResponseParser {

	/**
	 * Parses a successful response.
	 *
	 * @param string      $body      Response body.
	 * @param QuestionSet $questions Questions sent.
	 * @param string      $model     Model requested (fallback when the body has none).
	 * @param string      $provider  Provider label, for errors.
	 * @throws JevException When the body does not match the schema.
	 */
	public function parse( string $body, QuestionSet $questions, string $model, string $provider ): Result {
		$data = json_decode( $body, true );
		// Cloudflare's REST API may wrap the answer: {result: {…}, success, errors}.
		if ( is_array( $data ) && ! isset( $data['answers'] ) && isset( $data['result'] ) && is_array( $data['result'] ) ) {
			$data = $data['result'];
		}
		if ( ! is_array( $data ) || ! isset( $data['answers'] ) || ! is_array( $data['answers'] ) ) {
			throw $this->invalid( $provider, 'The response has no answers object.' );
		}

		$answers = array();
		foreach ( $questions->all() as $id => $question ) {
			$id = (string) $id;
			// PHP turns a "0" array key into the integer 0.
			$raw = $data['answers'][ $id ] ?? null;
			if ( ! is_array( $raw ) ) {
				throw $this->invalid( $provider, sprintf( 'No answer for question "%s".', $id ) );
			}
			$answers[ $id ] = $this->answer( $raw, $question, $id, $provider );
		}

		return new Result(
			isset( $data['model'] ) && is_string( $data['model'] ) && '' !== $data['model'] ? $data['model'] : $model,
			$answers,
			$this->usage( $data )
		);
	}

	/**
	 * One answer.
	 *
	 * @param array<mixed> $raw      Decoded answer.
	 * @param Question     $question Question asked.
	 * @param string       $id       Question identifier.
	 * @param string       $provider Provider label.
	 * @throws JevException When the answer does not match the question.
	 */
	private function answer( array $raw, Question $question, string $id, string $provider ): Answer {
		$type = $raw['type'] ?? null;
		if ( 'refusal' === $type ) {
			// OpenRouter's Decisions API: the provider declined this question.
			throw new JevException( ErrorKind::Blocked, $provider, 200, sprintf( 'The provider declined to answer question "%s".', $id ) );
		}
		if ( $type !== $question->type() ) {
			throw $this->invalid( $provider, sprintf( 'Answer "%s" has type %s, expected %s.', $id, is_string( $type ) ? $type : 'none', $question->type() ) );
		}

		if ( $question instanceof NoulQuestion ) {
			return new NoulAnswer( $this->probability( $raw['noul'] ?? null, $id, $provider ) );
		}

		$confidence = $this->probability( $raw['confidence'] ?? null, $id, $provider );

		if ( $question instanceof ChoiceQuestion ) {
			$choice = $raw['choice'] ?? null;
			if ( ! is_string( $choice ) ) {
				throw $this->invalid( $provider, sprintf( 'Answer "%s" has no choice.', $id ) );
			}
			$probabilities = array();
			foreach ( $this->map( $raw['probabilities'] ?? null, $id, $provider ) as $label => $value ) {
				$probabilities[ (string) $label ] = $this->probability( $value, $id, $provider );
			}
			return new ChoiceAnswer( $choice, $confidence, $probabilities );
		}

		$score = $raw['score'] ?? null;
		if ( ! is_int( $score ) && ! is_float( $score ) ) {
			throw $this->invalid( $provider, sprintf( 'Answer "%s" has no score.', $id ) );
		}

		// Score keys are the strings "0", "1"…: recast them to integers.
		$probabilities = array();
		foreach ( $this->map( $raw['probabilities'] ?? null, $id, $provider ) as $level => $value ) {
			$probabilities[ $this->level( $level, $id, $provider ) ] = $this->probability( $value, $id, $provider );
		}
		$legend = array();
		foreach ( $this->map( $raw['legend'] ?? array(), $id, $provider ) as $level => $value ) {
			$legend[ $this->level( $level, $id, $provider ) ] = is_string( $value ) ? $value : (string) wp_json_encode( $value );
		}
		ksort( $probabilities );
		ksort( $legend );

		return new ScoreAnswer( (float) $score, $confidence, $legend, $probabilities );
	}

	/**
	 * Usage, tolerant of providers that add or omit fields.
	 *
	 * @param array<mixed> $data Decoded body.
	 */
	private function usage( array $data ): Usage {
		$usage = isset( $data['usage'] ) && is_array( $data['usage'] ) ? $data['usage'] : array();
		// Google's Decisions API: total_input_tokens, total_output_tokens.
		$input = $usage['input_tokens'] ?? $usage['total_input_tokens'] ?? 0;
		$out   = $usage['output_tokens'] ?? $usage['total_output_tokens'] ?? 0;

		// OpenRouter: usage.cost (number). Vercel: provider_metadata.gateway.cost (string).
		$cost = $usage['cost'] ?? $data['provider_metadata']['gateway']['cost'] ?? null;

		return new Usage(
			is_int( $input ) ? max( 0, $input ) : 0,
			is_int( $out ) ? max( 0, $out ) : 0,
			is_numeric( $cost ) ? (float) $cost : null
		);
	}

	/**
	 * A number between 0 and 1.
	 *
	 * @param mixed  $value    Raw value.
	 * @param string $id       Question identifier.
	 * @param string $provider Provider label.
	 * @throws JevException When it is not one.
	 */
	private function probability( mixed $value, string $id, string $provider ): float {
		if ( ( ! is_int( $value ) && ! is_float( $value ) ) || $value < 0 || $value > 1 ) {
			throw $this->invalid( $provider, sprintf( 'Answer "%s" has a value outside [0, 1].', $id ) );
		}
		return (float) $value;
	}

	/**
	 * A JSON object decoded as an array.
	 *
	 * @param mixed  $value    Raw value.
	 * @param string $id       Question identifier.
	 * @param string $provider Provider label.
	 * @return array<mixed>
	 * @throws JevException When it is not one.
	 */
	private function map( mixed $value, string $id, string $provider ): array {
		if ( ! is_array( $value ) ) {
			throw $this->invalid( $provider, sprintf( 'Answer "%s" is missing a map.', $id ) );
		}
		return $value;
	}

	/**
	 * A Score level key ("0", "1"… or already an integer).
	 *
	 * @param int|string $key      Raw key.
	 * @param string     $id       Question identifier.
	 * @param string     $provider Provider label.
	 * @throws JevException When it is not a level.
	 */
	private function level( int|string $key, string $id, string $provider ): int {
		if ( is_int( $key ) ) {
			return $key;
		}
		if ( 1 !== preg_match( '/^\d{1,2}$/', $key ) ) {
			throw $this->invalid( $provider, sprintf( 'Answer "%s" has a non-numeric level.', $id ) );
		}
		return (int) $key;
	}

	/**
	 * InvalidResponse error.
	 *
	 * @param string $provider Provider label.
	 * @param string $detail   What is wrong.
	 */
	private function invalid( string $provider, string $detail ): JevException {
		return new JevException( ErrorKind::InvalidResponse, $provider, 200, $detail );
	}
}
