<?php
/**
 * From an answer to a decision.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Pipeline;

use SortCapy\Jev\ChoiceAnswer;
use SortCapy\Jev\Result;
use SortCapy\Settings\Settings;
use SortCapy\Sources\Source;
use SortCapy\Sources\SourceSettings;

/**
 * Applies the Source's two thresholds to Jev's confidence, following the
 * confidence-routing pattern of TypeSafe's documentation: act automatically
 * at or above auto_threshold, act conservatively between the two, hold for
 * a human below review_floor. Jev's outputs are not fully deterministic, so
 * nothing is decided on the label alone.
 */
final class DecisionPolicy {

	/**
	 * How far under the automatic threshold a capped confidence stays.
	 */
	public const CAP_MARGIN = 0.01;

	/**
	 * Builds the decision.
	 *
	 * @param Result         $result         Jev result.
	 * @param SourceSettings $settings       Source settings.
	 * @param string         $prompt_version Hash of the questions.
	 * @param string         $provider       Provider identifier.
	 * @param int            $latency_ms     Call duration.
	 * @param string         $context        realtime, recheck or bulk.
	 * @param Source|null    $source         Source whose choice() reads the answer (Source API 1.6); without one, the `category` answer.
	 */
	public function decide( Result $result, SourceSettings $settings, string $prompt_version, string $provider, int $latency_ms, string $context, ?Source $source = null ): Decision {
		if ( null !== $source ) {
			$answer = $source->choice( $result, $settings );
		} else {
			$answer = $result->answer( Source::QUESTION );
		}
		if ( ! $answer instanceof ChoiceAnswer ) {
			return new Decision( Decision::PENDING_REVIEW, null, null, null, $result, null, $latency_ms, $prompt_version, $provider, $result->model, $context );
		}

		$confidence = max( 0.0, min( 1.0, $answer->confidence() ) );
		$category   = $settings->category( $answer->choice );
		if ( null === $category ) {
			// A label that is not (or no longer) a category: a human decides.
			return new Decision( Decision::PENDING_REVIEW, $answer->choice, $confidence, null, $result, null, $latency_ms, $prompt_version, $provider, $result->model, $context );
		}

		$confidence = self::cap( $result, $confidence, $settings->auto_threshold_for( $category->id ) );
		$status     = self::status( $confidence, $settings, $category->id );
		return new Decision( $status, $category->id, $confidence, $category->action, $result, null, $latency_ms, $prompt_version, $provider, $result->model, $context );
	}

	/**
	 * The confidence a decision may act on. A generative model's declared
	 * confidence (the WordPress AI connector) stays just under the automatic
	 * threshold, so that it suggests without spamming, trashing or blocking
	 * anything alone, unless the owner lets the connector act on its own.
	 *
	 * @param Result $result     Model result.
	 * @param float  $confidence Confidence of the answer.
	 * @param float  $threshold  Threshold above which SortCapy acts alone.
	 */
	public static function cap( Result $result, float $confidence, float $threshold ): float {
		if ( ! $result->self_reported || Settings::connector_acts_alone() ) {
			return $confidence;
		}
		return min( $confidence, max( 0.0, round( $threshold - self::CAP_MARGIN, 4 ) ) );
	}

	/**
	 * Confidence band. The automatic threshold is the category's own when the
	 * owner set one (lot 15), else the Source's.
	 *
	 * @param float          $confidence  Confidence between 0 and 1.
	 * @param SourceSettings $settings    Thresholds.
	 * @param string|null    $category_id Category chosen by the model.
	 */
	public static function status( float $confidence, SourceSettings $settings, ?string $category_id = null ): string {
		if ( $confidence >= $settings->auto_threshold_for( $category_id ) ) {
			return Decision::AUTO;
		}
		if ( $confidence >= $settings->review_floor ) {
			return Decision::SUGGESTED;
		}
		return Decision::PENDING_REVIEW;
	}
}
