<?php
/**
 * Choice question.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jev;

use InvalidArgumentException;

/**
 * "Which one of these options?" Criteria map a label to its description,
 * from 1 to 255 entries.
 */
final class ChoiceQuestion extends Question {

	public const MAX_OPTIONS = 255;

	/**
	 * Label => description.
	 *
	 * @var array<string, string>
	 */
	public readonly array $criteria;

	/**
	 * Builds a Choice question.
	 *
	 * @param string                    $instructions What to decide.
	 * @param array<int|string, string> $criteria     Label => description.
	 * @throws InvalidArgumentException When the criteria are out of bounds.
	 */
	public function __construct( string $instructions, array $criteria ) {
		parent::__construct( $instructions );

		$count = count( $criteria );
		if ( $count < 1 || $count > self::MAX_OPTIONS ) {
			throw new InvalidArgumentException( 'A Choice question needs between 1 and 255 options.' );
		}

		$normalized = array();
		foreach ( $criteria as $label => $description ) {
			$label = (string) $label;
			if ( '' === trim( $label ) || ! is_string( $description ) ) {
				throw new InvalidArgumentException( 'Choice options need a label and a text description.' );
			}
			$normalized[ $label ] = $description;
		}
		$this->criteria = $normalized;
	}

	/**
	 * Wire type.
	 */
	public function type(): string {
		return 'choice';
	}

	/**
	 * The same criteria with other instructions.
	 *
	 * @param string $instructions New instructions.
	 */
	public function with_instructions( string $instructions ): Question {
		return new self( $instructions, $this->criteria );
	}

	/**
	 * The question as sent to the API.
	 *
	 * @return array<string, mixed>
	 */
	public function to_wire(): array {
		return array(
			'type'         => 'choice',
			'instructions' => $this->instructions,
			'criteria'     => (object) $this->criteria,
		);
	}
}
