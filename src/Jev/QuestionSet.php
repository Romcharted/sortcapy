<?php
/**
 * Questions sent in one request.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jev;

use InvalidArgumentException;
use stdClass;

// Exception messages are plain text for logs and WP-CLI, built from internal
// identifiers; they are never rendered as HTML.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * The questions of one request, keyed by an identifier chosen by the caller.
 * Every question is evaluated against the same state, which is billed once:
 * asking several questions in one call is the cheap way to use Jev.
 */
final class QuestionSet {

	/**
	 * Allowed question identifiers (SortCapy's own rule, the API accepts any
	 * key): they are reused as array keys, option names and log fields.
	 */
	private const ID_PATTERN = '/^[A-Za-z0-9_]{1,64}$/';

	/**
	 * Questions keyed by identifier.
	 *
	 * @var array<string, Question>
	 */
	private array $questions = array();

	/**
	 * Builds a set.
	 *
	 * @param array<string, Question> $questions Identifier => question.
	 * @throws InvalidArgumentException When an identifier is invalid.
	 */
	public function __construct( array $questions = array() ) {
		foreach ( $questions as $id => $question ) {
			$this->add( (string) $id, $question );
		}
	}

	/**
	 * Adds a question.
	 *
	 * @param string   $id       Identifier.
	 * @param Question $question Question.
	 * @throws InvalidArgumentException When the identifier is invalid or taken.
	 */
	public function add( string $id, Question $question ): self {
		if ( 1 !== preg_match( self::ID_PATTERN, $id ) ) {
			throw new InvalidArgumentException( 'Question identifiers use 1 to 64 letters, digits or underscores.' );
		}
		if ( isset( $this->questions[ $id ] ) ) {
			throw new InvalidArgumentException( sprintf( 'Question "%s" is already in the set.', $id ) );
		}
		$this->questions[ $id ] = $question;
		return $this;
	}

	/**
	 * The question with this identifier, if any.
	 *
	 * @param string $id Identifier.
	 */
	public function get( string $id ): ?Question {
		return $this->questions[ $id ] ?? null;
	}

	/**
	 * Every question, keyed by identifier.
	 *
	 * @return array<string, Question>
	 */
	public function all(): array {
		return $this->questions;
	}

	/**
	 * Number of questions.
	 */
	public function count(): int {
		return count( $this->questions );
	}

	/**
	 * The `questions` field of the request: always a JSON object, even when
	 * the identifiers look like numbers.
	 *
	 * @throws InvalidArgumentException When the set is empty.
	 */
	public function to_wire(): stdClass {
		if ( array() === $this->questions ) {
			throw new InvalidArgumentException( 'A Jev request needs at least one question.' );
		}

		$wire = new stdClass();
		foreach ( $this->questions as $id => $question ) {
			$wire->{$id} = $question->to_wire();
		}
		return $wire;
	}
}
