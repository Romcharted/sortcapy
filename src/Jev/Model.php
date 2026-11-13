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
 * it, how much it reads, what it accepts and what it costs.
 */
final class Model {

	/**
	 * Kinds of input the model reads at this provider.
	 *
	 * @var list<InputType>
	 */
	public readonly array $inputs;

	/**
	 * What SortCapy sends in images.
	 *
	 * @var ImageSupport
	 */
	public readonly ImageSupport $images;

	/**
	 * Builds a model.
	 *
	 * @param string       $id                  Identifier stored in the settings and shown (pinned, never an alias).
	 * @param string       $label               Display name.
	 * @param ModelFamily  $family              Family.
	 * @param int          $context_tokens      Context window documented by the provider, in tokens.
	 * @param float        $price               List price, USD per million input tokens.
	 * @param int          $text_limit          Most characters of text sent per object, and most bytes of JSON states packed in one request.
	 * @param string|null  $wire                Value of the body's `model` field when it differs from the identifier.
	 * @param string|null  $path                Path appended to the provider's base URL when it differs from the provider's.
	 * @param RequestShape $shape               Body shape.
	 * @param InputType[]  $inputs              Kinds of input the provider documents for this model on the endpoint SortCapy calls.
	 * @param bool         $zero_data_retention Whether the gateway serves this model under its zero data retention routing (OpenRouter `zdr`, Vercel `zeroDataRetention`).
	 * @param float        $output_price        List price, USD per million output tokens: decision models answer with probabilities, not tokens.
	 * @param ImageSupport $images              What SortCapy sends this model in images (lot 20.3); none unless declared.
	 * @phpstan-param positive-int $context_tokens
	 * @phpstan-param positive-int $text_limit
	 * @phpstan-param list<InputType> $inputs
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
		array $inputs = array( InputType::Text ),
		public readonly bool $zero_data_retention = false,
		public readonly float $output_price = 0.0,
		?ImageSupport $images = null,
	) {
		$this->images = $images ?? ImageSupport::none();
		// Text always comes first; the other kinds follow in the enum's order.
		$this->inputs = array_values(
			array_filter(
				InputType::cases(),
				static fn ( InputType $type ): bool => InputType::Text === $type || in_array( $type, $inputs, true )
			)
		);
	}

	/**
	 * Whether the model reads a kind of input at this provider.
	 *
	 * @param InputType $type Kind of input.
	 */
	public function accepts( InputType $type ): bool {
		return in_array( $type, $this->inputs, true );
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
	 * @return array{id: string, label: string, family: string, context_tokens: int, list_price: float, output_price: float, text_limit: int, inputs: list<string>, zero_data_retention: bool, images: array{sent: bool, reason: string|null, beta: bool, max_count: int, max_side: int, tokens_per_image: int|null}}
	 */
	public function to_array(): array {
		return array(
			'id'                  => $this->id,
			'label'               => $this->label,
			'family'              => $this->family->value,
			'context_tokens'      => $this->context_tokens,
			'list_price'          => $this->price,
			'output_price'        => $this->output_price,
			'text_limit'          => $this->text_limit,
			'inputs'              => array_map( static fn ( InputType $type ): string => $type->value, $this->inputs ),
			'zero_data_retention' => $this->zero_data_retention,
			'images'              => $this->images->to_array(),
		);
	}
}
