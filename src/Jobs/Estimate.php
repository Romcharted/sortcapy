<?php
/**
 * Result of a cost estimate.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jobs;

/**
 * What classifying a selection should cost, as a range.
 */
final class Estimate {

	/**
	 * Builds an estimate.
	 *
	 * @param int    $count           Objects selected.
	 * @param int    $sample_size     Objects actually sent to measure the cost.
	 * @param float  $tokens_per_item Mean input tokens per request in the sample.
	 * @param int    $low_nanos       Low end, in nanodollars.
	 * @param int    $high_nanos      High end, in nanodollars.
	 * @param float  $margin          Relative margin of the range (0.25 = ±25 %).
	 * @param float  $price           Unit price, USD per million input tokens.
	 * @param int    $sample_nanos    What the sample itself cost.
	 * @param string $error           Why no sample could be measured ('' when it was).
	 */
	public function __construct(
		public readonly int $count,
		public readonly int $sample_size,
		public readonly float $tokens_per_item,
		public readonly int $low_nanos,
		public readonly int $high_nanos,
		public readonly float $margin,
		public readonly float $price,
		public readonly int $sample_nanos = 0,
		public readonly string $error = '',
	) {
	}

	/**
	 * The estimate as returned by REST and the CLI.
	 *
	 * @return array<string, int|float|string>
	 */
	public function to_array(): array {
		return array(
			'count'           => $this->count,
			'sample_size'     => $this->sample_size,
			'tokens_per_item' => round( $this->tokens_per_item, 1 ),
			'low_nanos'       => $this->low_nanos,
			'high_nanos'      => $this->high_nanos,
			'margin'          => round( $this->margin, 3 ),
			'price'           => $this->price,
			'sample_nanos'    => $this->sample_nanos,
			'error'           => $this->error,
		);
	}
}
