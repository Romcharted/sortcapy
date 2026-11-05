<?php
/**
 * Noul (yes/no) question.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jev;

/**
 * "Does this condition hold?" The answer is the probability of yes. The
 * optional criteria describe what counts as yes and as no.
 */
final class NoulQuestion extends Question {

	/**
	 * Builds a Noul question.
	 *
	 * @param string      $instructions The condition.
	 * @param string|null $if_true      What counts as yes.
	 * @param string|null $if_false     What counts as no.
	 */
	public function __construct(
		string $instructions,
		public readonly ?string $if_true = null,
		public readonly ?string $if_false = null,
	) {
		parent::__construct( $instructions );
	}

	/**
	 * Wire type.
	 */
	public function type(): string {
		return 'noul';
	}

	/**
	 * The question as sent to the API.
	 *
	 * @return array<string, mixed>
	 */
	public function to_wire(): array {
		$wire = array(
			'type'         => 'noul',
			'instructions' => $this->instructions,
		);

		$criteria = array();
		if ( null !== $this->if_true ) {
			$criteria['true'] = $this->if_true;
		}
		if ( null !== $this->if_false ) {
			$criteria['false'] = $this->if_false;
		}
		if ( array() !== $criteria ) {
			$wire['criteria'] = (object) $criteria;
		}

		return $wire;
	}
}
