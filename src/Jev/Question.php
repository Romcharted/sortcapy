<?php
/**
 * A typed question.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jev;

use InvalidArgumentException;

/**
 * One Jev question. Subclasses build the Choice, Score and Noul shapes of the
 * TypeSafe OpenAPI schema (https://api.typesafe.ai/openapi.json).
 */
abstract class Question {

	/**
	 * Builds a question.
	 *
	 * @param string $instructions What Jev should decide, in English.
	 * @throws InvalidArgumentException When the instructions are empty.
	 */
	public function __construct( public readonly string $instructions ) {
		if ( '' === trim( $instructions ) ) {
			throw new InvalidArgumentException( 'A Jev question needs instructions.' );
		}
	}

	/**
	 * Wire type: choice, score or noul.
	 */
	abstract public function type(): string;

	/**
	 * The same question with other instructions (bulk jobs prefix them to ask
	 * about one item of a list).
	 *
	 * @param string $instructions New instructions.
	 */
	abstract public function with_instructions( string $instructions ): Question;

	/**
	 * The question as sent to the API. Maps that must stay JSON objects are
	 * returned as objects so that numeric keys never turn them into lists.
	 *
	 * @return array<string, mixed>
	 */
	abstract public function to_wire(): array;
}
