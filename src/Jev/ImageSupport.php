<?php
/**
 * What SortCapy sends a model in images.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jev;

/**
 * Model::$inputs says what a provider documents; this says what SortCapy
 * actually sends, in which shape and within which limits. A model that does
 * not get images says why (`reason`), and the Sources' "Send images" option
 * is greyed with that reason.
 */
final class ImageSupport {

	/**
	 * The model reads text only on this endpoint.
	 */
	public const REASON_TEXT_ONLY = 'text_only';

	/**
	 * The model reads images, but its maker calls the feature a beta that is
	 * not ready for production (Jev: TypeSafe's "Dreamer-ready" images).
	 */
	public const REASON_BETA = 'beta';

	/**
	 * The provider says the model reads images but documents no request shape
	 * for them on the endpoint SortCapy calls (Vercel's TypeSafe-compatible API).
	 */
	public const REASON_UNDOCUMENTED = 'undocumented';

	/**
	 * Builds the facts.
	 *
	 * @param ImageEncoding|null $encoding         Where images go in the request; null when the model reads none.
	 * @param bool               $enabled          Whether SortCapy sends them.
	 * @param string|null        $reason           Why not, when it does not (one of the REASON_ constants).
	 * @param int                $max_count        Most images per request.
	 * @param int                $min_side         Shortest side the model accepts, in pixels.
	 * @param int                $max_side         Longest side worth sending, in pixels.
	 * @param int                $max_bytes        Most bytes of one image, after re-encoding.
	 * @param string[]           $mimes            Image types the model reads (image/jpeg, image/png, image/webp).
	 * @phpstan-param list<string> $mimes
	 * @param int|null           $tokens_per_image Input tokens of one image at most, when the provider documents it.
	 * @param string|null        $resolution       Resolution asked for (Google's `resolution`, OpenRouter's `detail`).
	 */
	public function __construct(
		public readonly ?ImageEncoding $encoding,
		public readonly bool $enabled,
		public readonly ?string $reason = null,
		public readonly int $max_count = 0,
		public readonly int $min_side = 1,
		public readonly int $max_side = 0,
		public readonly int $max_bytes = 0,
		public readonly array $mimes = array(),
		public readonly ?int $tokens_per_image = null,
		public readonly ?string $resolution = null,
	) {
	}

	/**
	 * A model that gets no image.
	 *
	 * @param string $reason One of the REASON_ constants.
	 */
	public static function none( string $reason = self::REASON_TEXT_ONLY ): self {
		return new self( null, false, $reason );
	}

	/**
	 * Whether SortCapy sends images to this model.
	 */
	public function sends(): bool {
		return $this->enabled && null !== $this->encoding && $this->max_count > 0;
	}

	/**
	 * Input tokens of one image whose longest side is $side pixels, as the
	 * provider documents them; null when it publishes nothing (Jev).
	 * - Clef: the image is scaled to between about 65,000 pixels and about
	 *   one megapixel, one token per 32 × 32 block, 3 more for its markers,
	 *   at most 1,024 (+3). A square image is the worst case.
	 * - Gemini Decision 1: a fixed count per resolution (Google's media
	 *   resolution table: 280 tokens at `low`).
	 *
	 * @param int $side Longest side, in pixels.
	 */
	public function tokens_for( int $side ): ?int {
		if ( ! $this->sends() || null === $this->tokens_per_image ) {
			return null;
		}
		if ( ImageEncoding::CloudflareImages === $this->encoding ) {
			$blocks = (int) ceil( max( 1, min( $side, $this->max_side ) ) / 32 );
			return max( 64, min( 1024, $blocks * $blocks ) ) + 3;
		}
		return $this->tokens_per_image;
	}

	/**
	 * Why the model gets no image, in a sentence for the settings.
	 *
	 * @param string $model    Model name.
	 * @param string $provider Provider name.
	 */
	public function reason_text( string $model, string $provider ): string {
		return match ( $this->reason ) {
			self::REASON_BETA         => sprintf(
				/* translators: 1: model name, 2: provider name. */
				__( '%1$s on %2$s reads images only as a TypeSafe beta, not ready for production: SortCapy sends it text only.', 'sortcapy' ),
				$model,
				$provider
			),
			self::REASON_UNDOCUMENTED => sprintf(
				/* translators: 1: model name, 2: provider name. */
				__( '%2$s documents no way to send images to %1$s on the API SortCapy uses: SortCapy sends it text only.', 'sortcapy' ),
				$model,
				$provider
			),
			default                   => sprintf(
				/* translators: 1: model name, 2: provider name. */
				__( '%1$s on %2$s reads text only.', 'sortcapy' ),
				$model,
				$provider
			),
		};
	}

	/**
	 * Plain array (REST).
	 *
	 * @return array{sent: bool, reason: string|null, beta: bool, max_count: int, max_side: int, tokens_per_image: int|null}
	 */
	public function to_array(): array {
		return array(
			'sent'             => $this->sends(),
			'reason'           => $this->sends() ? null : $this->reason,
			'beta'             => self::REASON_BETA === $this->reason,
			'max_count'        => $this->sends() ? $this->max_count : 0,
			'max_side'         => $this->sends() ? $this->max_side : 0,
			'tokens_per_image' => $this->sends() ? $this->tokens_per_image : null,
		);
	}
}
