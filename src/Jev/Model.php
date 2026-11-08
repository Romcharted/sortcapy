<?php
/**
 * A decision model offered by a provider.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jev;

/**
 * One pinned model of one provider: what to put in the body, where to send
 * it, how much it reads and what it costs.
 */
final class Model {

	/**
	 * Builds a model.
	 *
	 * @param string       $id             Identifier stored in the settings and shown (pinned, never an alias).
	 * @param string       $label          Display name.
	 * @param ModelFamily  $family         Family.
	 * @param int          $context_tokens Context window documented by the provider, in tokens.
	 * @param float        $price          List price, USD per million input tokens (output is free).
	 * @param int          $text_limit     Most characters of text sent per object, and most bytes of JSON states packed in one request.
	 * @param string|null  $wire           Value of the body's `model` field when it differs from the identifier.
	 * @param string|null  $path           Path appended to the provider's base URL when it differs from the provider's.
	 * @param RequestShape $shape          Body shape.
	 * @phpstan-param positive-int $context_tokens
	 * @phpstan-param positive-int $text_limit
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $label,
		public readonly ModelFamily $family,
		public readonly int $context_tokens,
		public readonly float $price,
		public readonly int $text_limit,
		private ?string $wire = null,
		public readonly ?string $path = null,
		public readonly RequestShape $shape = RequestShape::Native,
	) {
	}

	/**
	 * Value of the body's `model` field.
	 */
	public function wire(): string {
		return $this->wire ?? $this->id;
	}

	/**
	 * Plain array (REST).
	 *
	 * @return array{id: string, label: string, family: string, context_tokens: int, list_price: float, text_limit: int}
	 */
	public function to_array(): array {
		return array(
			'id'             => $this->id,
			'label'          => $this->label,
			'family'         => $this->family->value,
			'context_tokens' => $this->context_tokens,
			'list_price'     => $this->price,
			'text_limit'     => $this->text_limit,
		);
	}
}
