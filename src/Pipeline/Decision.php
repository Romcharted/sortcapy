<?php
/**
 * Outcome of one classification attempt.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Pipeline;

use SortCapy\Jev\ErrorKind;
use SortCapy\Jev\Result;

/**
 * What Jev answered (or why it could not) and what the thresholds make of it.
 *
 * Statuses:
 * - auto:           confidence at or above the Source's auto_threshold; the
 *                   category's action is applied.
 * - suggested:      between review_floor and auto_threshold; a conservative
 *                   version of the action is applied.
 * - pending_review: below review_floor, or an answer that matches no category.
 * - error:          no usable answer (network, provider, circuit breaker…);
 *                   the item is held and classified again asynchronously.
 */
final class Decision {

	public const AUTO           = 'auto';
	public const SUGGESTED      = 'suggested';
	public const PENDING_REVIEW = 'pending_review';
	public const ERROR          = 'error';

	public const CONTEXT_REALTIME = 'realtime';
	public const CONTEXT_RECHECK  = 'recheck';
	public const CONTEXT_BULK     = 'bulk';

	/**
	 * A shadow model's answer (lot 20.2): never stored as a decision, never applied.
	 */
	public const CONTEXT_SHADOW = 'shadow';

	/**
	 * The background pass that classifies an item again with its images
	 * (lot 20.3), after a decision on its text.
	 */
	public const CONTEXT_IMAGES = 'images';

	/**
	 * Builds a decision.
	 *
	 * @param string      $status         One of the constants above.
	 * @param string|null $label          Category identifier chosen by Jev.
	 * @param float|null  $confidence     Confidence of that choice.
	 * @param string|null $action         The category's action (a Source outcome).
	 * @param Result|null $result         Raw result, when the call succeeded.
	 * @param string|null $error_code     ErrorKind value, when it failed.
	 * @param int         $latency_ms     Time spent waiting for the provider.
	 * @param string      $prompt_version Hash of the questions sent.
	 * @param string      $provider       Provider identifier.
	 * @param string      $model          Model that answered (or was requested).
	 * @param string      $context        realtime or recheck.
	 * @param int         $images_sent    Images sent with the text (lot 20.3).
	 * @param string|null $image_note     Why an image of the item was not sent (ImagePreparer::SKIP_ code).
	 */
	public function __construct(
		public readonly string $status,
		public readonly ?string $label,
		public readonly ?float $confidence,
		public readonly ?string $action,
		public readonly ?Result $result,
		public readonly ?string $error_code,
		public readonly int $latency_ms,
		public readonly string $prompt_version,
		public readonly string $provider,
		public readonly string $model,
		public readonly string $context = self::CONTEXT_REALTIME,
		public readonly int $images_sent = 0,
		public readonly ?string $image_note = null,
	) {
	}

	/**
	 * Copy that says which images went with the text.
	 *
	 * @param int         $sent Images sent.
	 * @param string|null $note Why an image was not sent.
	 */
	public function with_images( int $sent, ?string $note ): self {
		return new self( $this->status, $this->label, $this->confidence, $this->action, $this->result, $this->error_code, $this->latency_ms, $this->prompt_version, $this->provider, $this->model, $this->context, $sent, $note );
	}

	/**
	 * A failed attempt: the item must be held and classified again later.
	 *
	 * @param string $error_code     ErrorKind value or internal code.
	 * @param string $prompt_version Hash of the questions.
	 * @param string $provider       Provider identifier.
	 * @param string $model          Model requested.
	 * @param int    $latency_ms     Time spent.
	 * @param string $context        realtime or recheck.
	 */
	public static function deferred( string $error_code, string $prompt_version, string $provider, string $model, int $latency_ms = 0, string $context = self::CONTEXT_REALTIME ): self {
		return new self( self::ERROR, null, null, null, null, $error_code, $latency_ms, $prompt_version, $provider, $model, $context );
	}

	/**
	 * Content the provider declined to judge (ErrorKind::Blocked): a person
	 * decides, and nothing asks the provider again.
	 *
	 * @param string $prompt_version Hash of the questions.
	 * @param string $provider       Provider identifier.
	 * @param string $model          Model requested.
	 * @param int    $latency_ms     Time spent.
	 * @param string $context        realtime, recheck or bulk.
	 */
	public static function blocked( string $prompt_version, string $provider, string $model, int $latency_ms = 0, string $context = self::CONTEXT_REALTIME ): self {
		return new self( self::PENDING_REVIEW, null, null, null, null, ErrorKind::Blocked->value, $latency_ms, $prompt_version, $provider, $model, $context );
	}

	/**
	 * Whether the item has to be classified again.
	 */
	public function is_deferred(): bool {
		return self::ERROR === $this->status;
	}
}
