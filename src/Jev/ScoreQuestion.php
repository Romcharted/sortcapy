<?php
/**
 * Score question.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jev;

use InvalidArgumentException;

/**
 * "Where does this fall on an ordered scale?" Levels go from the lowest
 * (index 0) to the highest, 1 to 10 of them.
 */
final class ScoreQuestion extends Question {

	public const MAX_LEVELS = 10;

	/**
	 * Level descriptions, lowest first.
	 *
	 * @var list<string>
	 */
	public readonly array $levels;

	/**
	 * Builds a Score question.
	 *
	 * @param string        $instructions What to rate.
	 * @param array<string> $levels       Level descriptions, lowest first.
	 * @throws InvalidArgumentException When the levels are out of bounds.
	 */
	public function __construct( string $instructions, array $levels ) {
		parent::__construct( $instructions );

		$count = count( $levels );
		if ( $count < 1 || $count > self::MAX_LEVELS ) {
			throw new InvalidArgumentException( 'A Score question needs between 1 and 10 levels.' );
		}
		foreach ( $levels as $level ) {
			if ( ! is_string( $level ) || '' === trim( $level ) ) {
				throw new InvalidArgumentException( 'Score levels must be non-empty strings.' );
			}
		}
		$this->levels = array_values( $levels );
	}

	/**
	 * Wire type.
	 */
	public function type(): string {
		return 'score';
	}

	/**
	 * The same levels with other instructions.
	 *
	 * @param string $instructions New instructions.
	 */
	public function with_instructions( string $instructions ): Question {
		return new self( $instructions, $this->levels );
	}

	/**
	 * The question as sent to the API.
	 *
	 * @return array<string, mixed>
	 */
	public function to_wire(): array {
		return array(
			'type'         => 'score',
			'instructions' => $this->instructions,
			'criteria'     => $this->levels,
		);
	}
}
