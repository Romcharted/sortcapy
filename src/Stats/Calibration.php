<?php
/**
 * Calibration of a Source's thresholds.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Stats;

use InvalidArgumentException;
use SortCapy\Db\CalibrationRepository;
use SortCapy\Pipeline\Decision;
use SortCapy\Pipeline\DecisionPolicy;
use SortCapy\Sources\Category;
use SortCapy\Sources\Source;
use SortCapy\Sources\SourceSettings;
use SortCapy\Sources\SourceSettingsStore;

/**
 * Builds the Accuracy screen's calibration of one Source: accuracy per
 * confidence band (whole Source and per category), suggested thresholds
 * (ThresholdAdvisor), the complete set of thresholds to apply, and a preview
 * of what any set of thresholds changes over the same period.
 *
 * What it measures is what humans checked: automatic actions are rarely
 * checked unless someone undoes them, so the accuracy of the high bands
 * tends to be underestimated, which errs on the safe side.
 *
 * @phpstan-import-type Suggestion from ThresholdAdvisor
 * @phpstan-type Thresholds array{auto_threshold: float, review_floor: float, category_thresholds: array<string, float>}
 */
final class Calibration {

	public const DEFAULT_DAYS = 90;
	public const MAX_DAYS     = 365;

	/**
	 * Builds the service.
	 *
	 * @param CalibrationRepository $repo     Histograms.
	 * @param SourceSettingsStore   $settings Source settings.
	 */
	public function __construct( private CalibrationRepository $repo, private SourceSettingsStore $settings ) {
	}

	/**
	 * The calibration of a Source over the last $days days.
	 *
	 * @param Source $source Source.
	 * @param int    $days   Period.
	 * @param int    $now    Unix time.
	 * @return array<string, mixed>
	 */
	public function report( Source $source, int $days, int $now ): array {
		$days     = max( 1, min( self::MAX_DAYS, $days ) );
		$since    = self::since( $days, $now );
		$settings = $this->settings->get( $source );
		$feedback = $this->repo->feedback_bins( $source->id(), $since );
		$all      = ThresholdAdvisor::merge( $feedback );
		$checked  = ThresholdAdvisor::count( $all, 0.0 );

		$auto  = ThresholdAdvisor::suggest_auto( $all );
		$floor = ThresholdAdvisor::suggest_floor( $all, $auto['threshold'] ?? $settings->auto_threshold );

		$categories  = array();
		$suggestions = array();
		foreach ( $settings->categories as $category ) {
			$bins                         = $feedback[ $category->id ] ?? array();
			$counts                       = ThresholdAdvisor::count( $bins, 0.0 );
			$suggestions[ $category->id ] = ThresholdAdvisor::suggest_auto( $bins );
			$categories[]                 = array(
				'id'         => $category->id,
				'label'      => $category->label,
				'feedback'   => $counts['total'],
				'correct'    => $counts['correct'],
				'accuracy'   => self::ratio( $counts['correct'], $counts['total'] ),
				'threshold'  => $settings->auto_threshold_for( $category->id ),
				'own'        => isset( $settings->category_thresholds[ $category->id ] ),
				'bands'      => ThresholdAdvisor::bands( $bins ),
				'suggestion' => $suggestions[ $category->id ],
			);
		}

		$proposed = self::proposed( $settings, $auto, $floor, $suggestions );

		return array(
			'source'     => $source->id(),
			'label'      => $source->label(),
			'days'       => $days,
			'since'      => gmdate( 'c', (int) strtotime( $since . ' UTC' ) ),
			'rules'      => array(
				'target_auto'   => ThresholdAdvisor::TARGET_AUTO,
				'target_review' => ThresholdAdvisor::TARGET_REVIEW,
				'min_feedback'  => ThresholdAdvisor::MIN_FEEDBACK,
				'step'          => ThresholdAdvisor::STEP,
				'big_drop'      => ThresholdAdvisor::BIG_DROP,
			),
			'feedback'   => $checked['total'],
			'correct'    => $checked['correct'],
			'accuracy'   => self::ratio( $checked['correct'], $checked['total'] ),
			'bands'      => ThresholdAdvisor::bands( $all ),
			'current'    => self::thresholds( $settings ),
			'suggestion' => array(
				'auto_threshold' => $auto,
				'review_floor'   => $floor,
			),
			'categories' => $categories,
			'proposed'   => $proposed,
			'changed'    => ! self::same( self::thresholds( $settings ), $proposed ),
		);
	}

	/**
	 * Whether two sets of thresholds are equal.
	 *
	 * @param array $a First.
	 * @param array $b Second.
	 * @phpstan-param Thresholds $a
	 * @phpstan-param Thresholds $b
	 */
	public static function same( array $a, array $b ): bool {
		if ( abs( $a['auto_threshold'] - $b['auto_threshold'] ) > 1e-9 || abs( $a['review_floor'] - $b['review_floor'] ) > 1e-9 ) {
			return false;
		}
		if ( array_keys( $a['category_thresholds'] ) !== array_keys( $b['category_thresholds'] ) ) {
			return false;
		}
		foreach ( $a['category_thresholds'] as $id => $threshold ) {
			if ( abs( $threshold - $b['category_thresholds'][ $id ] ) > 1e-9 ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * What a set of thresholds changes compared with the current one, over
	 * the last $days days: decisions acted on automatically, conservatively
	 * or held, and among the checked ones, how many automatic and
	 * conservative actions were wrong.
	 *
	 * @param Source       $source Source.
	 * @param array<mixed> $input  auto_threshold, review_floor, category_thresholds (partial).
	 * @param int          $days   Period.
	 * @param int          $now    Unix time.
	 * @return array<string, mixed>
	 * @throws InvalidArgumentException With a translated message when the thresholds are invalid.
	 */
	public function preview( Source $source, array $input, int $days, int $now ): array {
		$days      = max( 1, min( self::MAX_DAYS, $days ) );
		$since     = self::since( $days, $now );
		$current   = $this->settings->get( $source );
		$changes   = array_intersect_key( $input, array_flip( array( 'auto_threshold', 'review_floor', 'category_thresholds' ) ) );
		$candidate = SourceSettings::from_array( $changes, $current, $source->outcomes(), $source->all_settings_fields(), $source->category_fields(), $source->flag_actions(), $source->flag_fields() );

		$decisions = $this->repo->decision_bins( $source->id(), $since );
		$feedback  = $this->repo->feedback_bins( $source->id(), $since );

		return array(
			'source'   => $source->id(),
			'days'     => $days,
			'current'  => self::outcome( $current, $decisions, $feedback ) + array( 'thresholds' => self::thresholds( $current ) ),
			'proposed' => self::outcome( $candidate, $decisions, $feedback ) + array( 'thresholds' => self::thresholds( $candidate ) ),
			'changes'  => self::changes( $current, $candidate ),
		);
	}

	/**
	 * The thresholds of some settings.
	 *
	 * @param SourceSettings $settings Settings.
	 * @return Thresholds
	 */
	public static function thresholds( SourceSettings $settings ): array {
		return array(
			'auto_threshold'      => $settings->auto_threshold,
			'review_floor'        => $settings->review_floor,
			'category_thresholds' => $settings->category_thresholds,
		);
	}

	/**
	 * The complete thresholds to apply: the suggestions where there is one,
	 * the current values elsewhere, always valid (review ≤ automatic, a
	 * category's own threshold ≥ review). A category whose suggestion is the
	 * Source's threshold needs no threshold of its own.
	 *
	 * @param SourceSettings       $settings    Current settings.
	 * @param array                $auto        Suggested automatic threshold.
	 * @param array                $floor       Suggested review threshold.
	 * @param array<string, array> $suggestions Suggested threshold per category.
	 * @phpstan-param Suggestion $auto
	 * @phpstan-param Suggestion $floor
	 * @phpstan-param array<string, Suggestion> $suggestions
	 * @return Thresholds
	 */
	public static function proposed( SourceSettings $settings, array $auto, array $floor, array $suggestions ): array {
		$new_auto  = $auto['threshold'] ?? $settings->auto_threshold;
		$new_floor = min( $floor['threshold'] ?? $settings->review_floor, $new_auto );

		$own = array();
		foreach ( $settings->categories as $category ) {
			$suggested = $suggestions[ $category->id ]['threshold'] ?? null;
			if ( null !== $suggested ) {
				if ( abs( $suggested - $new_auto ) > 1e-9 ) {
					$own[ $category->id ] = max( $suggested, $new_floor );
				}
				continue;
			}
			if ( isset( $settings->category_thresholds[ $category->id ] ) ) {
				$own[ $category->id ] = max( $settings->category_thresholds[ $category->id ], $new_floor );
			}
		}
		ksort( $own );

		return array(
			'auto_threshold'      => $new_auto,
			'review_floor'        => $new_floor,
			'category_thresholds' => $own,
		);
	}

	/**
	 * Decisions and checked answers per zone under some thresholds. A label
	 * that is not a category is held for a human whatever its confidence.
	 *
	 * @param SourceSettings                                                                     $settings  Thresholds.
	 * @param array<string, array<int, int>>                                                     $decisions Decisions per category and bin.
	 * @param array<string, array<int, array{total: int, correct: int, confidence_sum?: float}>> $feedback  Checked answers per category and bin.
	 * @return array{auto: int, suggested: int, pending_review: int, checked_auto: int, wrong_auto: int, checked_suggested: int, wrong_suggested: int}
	 */
	public static function outcome( SourceSettings $settings, array $decisions, array $feedback ): array {
		$zones   = array(
			Decision::AUTO           => 0,
			Decision::SUGGESTED      => 0,
			Decision::PENDING_REVIEW => 0,
		);
		$checked = array(
			Decision::AUTO      => 0,
			Decision::SUGGESTED => 0,
		);
		$wrong   = $checked;
		foreach ( $decisions as $label => $bins ) {
			foreach ( $bins as $bin => $count ) {
				$zones[ self::zone( $settings, (string) $label, $bin ) ] += $count;
			}
		}
		foreach ( $feedback as $label => $bins ) {
			foreach ( $bins as $bin => $counts ) {
				$zone = self::zone( $settings, (string) $label, $bin );
				if ( isset( $checked[ $zone ] ) ) {
					$checked[ $zone ] += $counts['total'];
					$wrong[ $zone ]   += $counts['total'] - $counts['correct'];
				}
			}
		}
		return array(
			'auto'              => $zones[ Decision::AUTO ],
			'suggested'         => $zones[ Decision::SUGGESTED ],
			'pending_review'    => $zones[ Decision::PENDING_REVIEW ],
			'checked_auto'      => $checked[ Decision::AUTO ],
			'wrong_auto'        => $wrong[ Decision::AUTO ],
			'checked_suggested' => $checked[ Decision::SUGGESTED ],
			'wrong_suggested'   => $wrong[ Decision::SUGGESTED ],
		);
	}

	/**
	 * Each threshold that differs, with a warning when an automatic
	 * threshold goes down by more than ThresholdAdvisor::BIG_DROP.
	 *
	 * @param SourceSettings $current   Current settings.
	 * @param SourceSettings $candidate Proposed settings.
	 * @return list<array{setting: string, category: string|null, label: string, current: float, proposed: float, big_drop: bool}>
	 */
	public static function changes( SourceSettings $current, SourceSettings $candidate ): array {
		$changes = array();
		$add     = static function ( string $setting, ?Category $category, float $from, float $to ) use ( &$changes ): void {
			if ( abs( $from - $to ) < 1e-9 ) {
				return;
			}
			$changes[] = array(
				'setting'  => $setting,
				'category' => null === $category ? null : $category->id,
				'label'    => null === $category ? '' : $category->label,
				'current'  => $from,
				'proposed' => $to,
				'big_drop' => 'review_floor' !== $setting && ThresholdAdvisor::is_big_drop( $from, $to ),
			);
		};

		$add( 'auto_threshold', null, $current->auto_threshold, $candidate->auto_threshold );
		$add( 'review_floor', null, $current->review_floor, $candidate->review_floor );
		foreach ( $current->categories as $category ) {
			$add( 'category_threshold', $category, $current->auto_threshold_for( $category->id ), $candidate->auto_threshold_for( $category->id ) );
		}
		return $changes;
	}

	/**
	 * Zone of a bin: auto, suggested or pending_review.
	 *
	 * @param SourceSettings $settings Thresholds.
	 * @param string         $label    Predicted category.
	 * @param int            $bin      Confidence bin (0 to 99).
	 */
	private static function zone( SourceSettings $settings, string $label, int $bin ): string {
		if ( null === $settings->category( $label ) ) {
			return Decision::PENDING_REVIEW;
		}
		return DecisionPolicy::status( $bin / 100, $settings, $label );
	}

	/**
	 * Start of the period, a UTC datetime.
	 *
	 * @param int $days Days.
	 * @param int $now  Unix time.
	 */
	private static function since( int $days, int $now ): string {
		return gmdate( 'Y-m-d H:i:s', $now - $days * DAY_IN_SECONDS );
	}

	/**
	 * A share rounded to four decimals, null when there is nothing to divide.
	 *
	 * @param int $part  Numerator.
	 * @param int $whole Denominator.
	 */
	private static function ratio( int $part, int $whole ): ?float {
		return $whole > 0 ? round( $part / $whole, 4 ) : null;
	}
}
