<?php
/**
 * Threshold suggestions from human feedback.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Stats;

/**
 * Suggests thresholds from what humans checked, with a rule simple enough to
 * explain on screen:
 *
 * - automatic threshold: the lowest threshold (0.50 to 0.95, step 0.05) at
 *   or above which at least 95 % of the checked answers were right, measured
 *   on at least 30 of them;
 * - review threshold: the lowest threshold (0.30 up to the automatic one,
 *   step 0.05) such that at least 80 % of the checked answers between it and
 *   the automatic threshold were right (the zone where a conservative action
 *   is applied), on at least 30 of them.
 *
 * Without enough feedback there is no suggestion, and the result says how
 * many checked answers are missing. Suggestions are on the 0.05 grid, so
 * always within the setting's bounds (0 to 1).
 *
 * Bins are confidence bins of 0.01 (0 to 99), as CalibrationRepository
 * returns them.
 *
 * @phpstan-type Bins array<int, array{total: int, correct: int, confidence_sum?: float}>
 * @phpstan-type Suggestion array{threshold: float|null, basis: int, correct: int, precision: float|null, reason: string|null, missing: int}
 */
final class ThresholdAdvisor {

	public const TARGET_AUTO   = 0.95;
	public const TARGET_REVIEW = 0.80;
	public const MIN_FEEDBACK  = 30;
	public const STEP          = 0.05;
	public const AUTO_MIN      = 0.50;
	public const AUTO_MAX      = 0.95;
	public const FLOOR_MIN     = 0.30;

	/**
	 * A lowered automatic threshold beyond this gap is flagged in the preview.
	 */
	public const BIG_DROP = 0.10;

	/**
	 * Not enough checked answers.
	 */
	public const NOT_ENOUGH = 'not_enough';

	/**
	 * Enough checked answers, but never precise enough.
	 */
	public const NOT_PRECISE = 'not_precise';

	/**
	 * First bin at or above a threshold.
	 *
	 * @param float $threshold Threshold between 0 and 1.
	 */
	public static function bin( float $threshold ): int {
		return max( 0, min( 100, (int) ceil( round( $threshold * 100, 6 ) ) ) );
	}

	/**
	 * Checked answers with a confidence in [$from, $to) ($to null: up to 1).
	 *
	 * @param array $bins Bins.
	 * @param float $from Lowest confidence, included.
	 * @param float $to   Highest confidence, excluded (null: none).
	 * @phpstan-param Bins $bins
	 * @return array{total: int, correct: int}
	 */
	public static function count( array $bins, float $from, ?float $to = null ): array {
		$low   = self::bin( $from );
		$high  = null === $to ? 100 : self::bin( $to );
		$total = 0;
		$right = 0;
		foreach ( $bins as $bin => $counts ) {
			if ( $bin >= $low && $bin < $high ) {
				$total += $counts['total'];
				$right += $counts['correct'];
			}
		}
		return array(
			'total'   => $total,
			'correct' => $right,
		);
	}

	/**
	 * Suggested automatic threshold.
	 *
	 * @param array $bins Bins.
	 * @phpstan-param Bins $bins
	 * @return Suggestion
	 */
	public static function suggest_auto( array $bins ): array {
		$enough = false;
		foreach ( self::grid( self::AUTO_MIN, self::AUTO_MAX ) as $threshold ) {
			$counts = self::count( $bins, $threshold );
			if ( $counts['total'] < self::MIN_FEEDBACK ) {
				continue;
			}
			$enough = true;
			if ( $counts['correct'] / $counts['total'] >= self::TARGET_AUTO ) {
				return self::found( $threshold, $counts );
			}
		}
		return self::none( self::count( $bins, self::AUTO_MIN ), $enough );
	}

	/**
	 * Suggested review threshold, below an automatic threshold.
	 *
	 * @param array $bins Bins.
	 * @param float $auto Automatic threshold.
	 * @phpstan-param Bins $bins
	 * @return Suggestion
	 */
	public static function suggest_floor( array $bins, float $auto ): array {
		$enough = false;
		foreach ( self::grid( self::FLOOR_MIN, $auto - self::STEP ) as $threshold ) {
			$counts = self::count( $bins, $threshold, $auto );
			if ( $counts['total'] < self::MIN_FEEDBACK ) {
				continue;
			}
			$enough = true;
			if ( $counts['correct'] / $counts['total'] >= self::TARGET_REVIEW ) {
				return self::found( $threshold, $counts );
			}
		}
		return self::none( self::count( $bins, self::FLOOR_MIN, $auto ), $enough );
	}

	/**
	 * Accuracy per confidence band of 0.1 (1.0 falls in the 0.9 band).
	 *
	 * @param array $bins Bins.
	 * @phpstan-param Bins $bins
	 * @return list<array{from: float, to: float, feedback: int, correct: int, accuracy: float|null, mean_confidence: float|null}>
	 */
	public static function bands( array $bins ): array {
		$bands = array();
		for ( $band = 0; $band < 10; $band++ ) {
			$total = 0;
			$right = 0;
			$sum   = 0.0;
			foreach ( $bins as $bin => $counts ) {
				if ( intdiv( $bin, 10 ) === $band ) {
					$total += $counts['total'];
					$right += $counts['correct'];
					$sum   += $counts['confidence_sum'] ?? 0.0;
				}
			}
			$bands[] = array(
				'from'            => $band / 10.0,
				'to'              => ( $band + 1 ) / 10.0,
				'feedback'        => $total,
				'correct'         => $right,
				'accuracy'        => $total > 0 ? round( $right / $total, 4 ) : null,
				'mean_confidence' => $total > 0 ? round( $sum / $total, 4 ) : null,
			);
		}
		return $bands;
	}

	/**
	 * Bins of several categories added up.
	 *
	 * @param array<string, array> $by_category Bins per category.
	 * @phpstan-param array<string, Bins> $by_category
	 * @phpstan-return Bins
	 */
	public static function merge( array $by_category ): array {
		$merged = array();
		foreach ( $by_category as $bins ) {
			foreach ( $bins as $bin => $counts ) {
				$merged[ $bin ] = array(
					'total'          => ( $merged[ $bin ]['total'] ?? 0 ) + $counts['total'],
					'correct'        => ( $merged[ $bin ]['correct'] ?? 0 ) + $counts['correct'],
					'confidence_sum' => ( $merged[ $bin ]['confidence_sum'] ?? 0.0 ) + ( $counts['confidence_sum'] ?? 0.0 ),
				);
			}
		}
		ksort( $merged );
		return $merged;
	}

	/**
	 * Whether a new automatic threshold lowers the current one by more than
	 * BIG_DROP (more items acted on without a human).
	 *
	 * @param float $current  Current threshold.
	 * @param float $proposed Proposed threshold.
	 */
	public static function is_big_drop( float $current, float $proposed ): bool {
		return $current - $proposed > self::BIG_DROP + 1e-9;
	}

	/**
	 * Thresholds from $from to $to on the 0.05 grid.
	 *
	 * @param float $from Lowest.
	 * @param float $to   Highest.
	 * @return list<float>
	 */
	private static function grid( float $from, float $to ): array {
		$grid = array();
		$step = (int) round( self::STEP * 100 );
		$last = (int) round( $to * 100 );
		for ( $percent = (int) round( $from * 100 ); $percent <= $last; $percent += $step ) {
			$grid[] = $percent / 100;
		}
		return $grid;
	}

	/**
	 * A suggestion.
	 *
	 * @param float                           $threshold Threshold.
	 * @param array{total: int, correct: int} $counts    Checked answers it rests on.
	 * @return Suggestion
	 */
	private static function found( float $threshold, array $counts ): array {
		return array(
			'threshold' => $threshold,
			'basis'     => $counts['total'],
			'correct'   => $counts['correct'],
			'precision' => round( $counts['correct'] / $counts['total'], 4 ),
			'reason'    => null,
			'missing'   => 0,
		);
	}

	/**
	 * No suggestion, and why.
	 *
	 * @param array{total: int, correct: int} $counts Checked answers in the range searched.
	 * @param bool                            $enough Whether some threshold had enough of them.
	 * @return Suggestion
	 */
	private static function none( array $counts, bool $enough ): array {
		return array(
			'threshold' => null,
			'basis'     => $counts['total'],
			'correct'   => $counts['correct'],
			'precision' => $counts['total'] > 0 ? round( $counts['correct'] / $counts['total'], 4 ) : null,
			'reason'    => $enough ? self::NOT_PRECISE : self::NOT_ENOUGH,
			'missing'   => $enough ? 0 : max( 0, self::MIN_FEEDBACK - $counts['total'] ),
		);
	}
}
