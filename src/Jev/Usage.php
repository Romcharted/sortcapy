<?php
/**
 * Token usage of a request.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jev;

/**
 * Input tokens are billed, output tokens are free. OpenRouter and Vercel also
 * return the cost in USD; TypeSafe and Cloudflare do not.
 */
final class Usage {

	/**
	 * Builds the usage.
	 *
	 * @param int        $input_tokens  Billed input tokens.
	 * @param int        $output_tokens Output tokens (free).
	 * @param float|null $cost          Cost in USD when the provider returns it.
	 */
	public function __construct(
		public readonly int $input_tokens,
		public readonly int $output_tokens,
		public readonly ?float $cost = null,
	) {
	}

	/**
	 * Plain array.
	 *
	 * @return array{input_tokens: int, output_tokens: int, cost: float|null}
	 */
	public function to_array(): array {
		return array(
			'input_tokens'  => $this->input_tokens,
			'output_tokens' => $this->output_tokens,
			'cost'          => $this->cost,
		);
	}
}
