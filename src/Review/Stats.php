<?php
/**
 * The dashboard figures.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Review;

use SortCapy\Db\DecisionQuery;
use SortCapy\Db\DecisionRepository;
use SortCapy\Db\StatsRepository;
use SortCapy\Pipeline\Decision;
use SortCapy\Pipeline\RealtimeGate;
use SortCapy\Sources\Registry;
use SortCapy\Sources\Source;
use SortCapy\Sources\SourceSettingsStore;
use SortCapy\Stats\DayBounds;
use SortCapy\Stats\LatencyHistogram;
use SortCapy\Stats\PeriodGroups;

/**
 * Builds the report shown on SortCapy > Overview and returned by
 * GET /sortcapy/v1/stats: volume, statuses, accuracy per Source broken down
 * by model and prompt version, calibration, cost, latency, errors and the
 * review queue.
 *
 * The prompt version is a hash of the questions sent: editing a category
 * description starts a new version, so accuracy is grouped by version and the
 * version currently sent is flagged.
 *
 * Volume, statuses, cost, errors and latency come from the daily groups
 * (PeriodGroups: the daily table, the raw decisions for the days it does not
 * hold yet); accuracy and calibration from the feedback table.
 *
 * @phpstan-import-type Group from \SortCapy\Db\DailyStatsRepository
 */
final class Stats {

	/**
	 * Categories counted as spam stopped on the Overview.
	 */
	public const SPAM_CATEGORIES = array( 'spam', 'bot' );

	public const DEFAULT_DAYS = 30;
	public const MAX_DAYS     = 365;

	/**
	 * Builds the service.
	 *
	 * @param StatsRepository     $stats     Aggregates.
	 * @param DecisionRepository  $decisions Review queue.
	 * @param Registry            $registry  Sources.
	 * @param SourceSettingsStore $settings  Source settings.
	 * @param PeriodGroups        $periods   Daily groups.
	 */
	public function __construct(
		private StatsRepository $stats,
		private DecisionRepository $decisions,
		private Registry $registry,
		private SourceSettingsStore $settings,
		private PeriodGroups $periods,
	) {
	}

	/**
	 * Decisions per Source and per category chosen over the last $days days
	 * (today included, days in the site's time zone), read from the daily
	 * statistics (and the raw decisions for the days they do not hold yet).
	 *
	 * The plain reading other features reuse outside REST (WP-CLI
	 * `wp sortcapy stats --by=category`, the abilities): no
	 * capability check, no text, no object. Categories come in the Source's
	 * order, then any identifier that is no longer a category; decisions
	 * without an answer (failed calls, no category) count under the id ''.
	 *
	 * @param int         $days   Period, 1 to MAX_DAYS.
	 * @param int         $now    Unix time.
	 * @param string|null $source Only this Source.
	 * @return array{period: array{days: int, since: string, until: string}, sources: list<array{id: string, label: string, decisions: int, errors: int, categories: list<array{id: string, label: string, decisions: int, auto: int, suggested: int, pending_review: int}>}>}
	 */
	public function volumes( int $days, int $now, ?string $source = null ): array {
		$days   = max( 1, min( self::MAX_DAYS, $days ) );
		$bounds = $this->periods->days();
		$today  = $bounds->date_of( $now );
		$first  = DayBounds::shift( $today, 1 - $days );
		$groups = $this->periods->load( $first, $today, $source )['groups'];

		$by_source = array();
		foreach ( $groups as $group ) {
			$by_source[ $group['source'] ][] = $group;
		}
		if ( null !== $source && ! isset( $by_source[ $source ] ) ) {
			$by_source[ $source ] = array();
		}
		ksort( $by_source );

		$sources = array();
		foreach ( $by_source as $id => $source_groups ) {
			$id       = (string) $id;
			$object   = $this->registry->get( $id );
			$names    = array();
			$counts   = array();
			$settings = null === $object ? null : $this->settings->get( $object );
			foreach ( null === $settings ? array() : $settings->categories as $category ) {
				$names[ $category->id ]  = $category->label;
				$counts[ $category->id ] = self::zero_counts();
			}
			$errors = 0;
			foreach ( $source_groups as $group ) {
				$label = Decision::ERROR === $group['status'] ? '' : $group['label'];
				if ( Decision::ERROR === $group['status'] ) {
					$errors += $group['decisions'];
				}
				$counts[ $label ]               = $counts[ $label ] ?? self::zero_counts();
				$counts[ $label ]['decisions'] += $group['decisions'];
				if ( isset( $counts[ $label ][ $group['status'] ] ) ) {
					$counts[ $label ][ $group['status'] ] += $group['decisions'];
				}
			}

			$categories = array();
			foreach ( $counts as $category => $figures ) {
				$category     = (string) $category;
				$categories[] = array(
					'id'    => $category,
					'label' => $names[ $category ] ?? ( '' === $category ? __( 'No category', 'sortcapy' ) : $category ),
				) + $figures;
			}
			$sources[] = array(
				'id'         => $id,
				'label'      => null === $object ? $id : $object->label(),
				'decisions'  => array_sum( array_column( $categories, 'decisions' ) ),
				'errors'     => $errors,
				'categories' => $categories,
			);
		}//end foreach

		return array(
			'period'  => array(
				'days'  => $days,
				'since' => gmdate( 'c', (int) strtotime( $bounds->start( $first ) . ' UTC' ) ),
				'until' => gmdate( 'c', $now ),
			),
			'sources' => $sources,
		);
	}

	/**
	 * Empty counters of a category.
	 *
	 * @return array{decisions: int, auto: int, suggested: int, pending_review: int}
	 */
	private static function zero_counts(): array {
		return array(
			'decisions'      => 0,
			'auto'           => 0,
			'suggested'      => 0,
			'pending_review' => 0,
		);
	}

	/**
	 * The report over the last $days days (today included).
	 *
	 * @param int $days Period, 1 to MAX_DAYS.
	 * @param int $now  Unix time.
	 * @return array<string, mixed>
	 */
	public function report( int $days, int $now ): array {
		$days   = max( 1, min( self::MAX_DAYS, $days ) );
		$bounds = $this->periods->days();
		$today  = $bounds->date_of( $now );
		$first  = DayBounds::shift( $today, 1 - $days );
		// Local midnight of the first day, as a UTC datetime.
		$since = $bounds->start( $first );

		$period    = $this->periods->load( $first, $today );
		$groups    = $period['groups'];
		$by_status = self::sum_by( $groups, 'status' );
		$by_source = $this->by_source( $groups );
		$accuracy  = $this->stats->accuracy( $since );

		$decisions = array_sum( $by_status );
		$errors    = $by_status['error'] ?? 0;
		$feedback  = array_sum( array_column( $accuracy, 'feedback' ) );
		$correct   = array_sum( array_column( $accuracy, 'correct' ) );

		$queue = $this->decisions->search( DecisionQuery::queue( '', '', 1, 1 ) );

		return array(
			'period'      => array(
				'days'  => $days,
				'since' => gmdate( 'c', (int) strtotime( $since . ' UTC' ) ),
				'until' => gmdate( 'c', $now ),
			),
			'totals'      => array(
				'decisions'  => $decisions,
				'errors'     => $errors,
				'error_rate' => self::ratio( $errors, $decisions ),
				'cost_nanos' => array_sum( array_column( $by_source, 'cost_nanos' ) ),
				'feedback'   => $feedback,
				'correct'    => $correct,
				'accuracy'   => self::ratio( $correct, $feedback ),
			),
			'by_status'   => array_map(
				static fn ( string $status, int $count ): array => array(
					'status' => $status,
					'count'  => $count,
				),
				array_keys( $by_status ),
				array_values( $by_status )
			),
			'spam'        => self::spam( $groups ),
			'by_category' => $this->by_category( $groups ),
			'by_day'      => self::days( $groups, DayBounds::range( $first, $today ) ),
			'sources'     => $this->sources( $by_source, $accuracy ),
			'calibration' => $this->bands( $this->stats->calibration( $since ) ),
			'latency'     => $this->latency( $period, $since ),
			'errors'      => self::errors( $groups ),
			'queue'       => array(
				'size'   => $queue['total'],
				'oldest' => isset( $queue['rows'][0]['created_at'] ) ? DecisionPresenter::utc( (string) $queue['rows'][0]['created_at'] ) : null,
			),
		);
	}

	/**
	 * The main figures of the period just before the one of report(), as
	 * long, to compare them. Null when SortCapy has no data from the start of
	 * that period: a few days compared with a month would mislead.
	 *
	 * @param int $days Period of report(), 1 to MAX_DAYS.
	 * @param int $now  Unix time.
	 * @return array{decisions: int, errors: int, spam_stopped: int, cost_nanos: int, feedback: int, accuracy: float|null}|null
	 */
	public function previous( int $days, int $now ): ?array {
		$days   = max( 1, min( self::MAX_DAYS, $days ) );
		$bounds = $this->periods->days();
		$end    = DayBounds::shift( $bounds->date_of( $now ), 1 - $days );
		$first  = DayBounds::shift( $end, -$days );
		$oldest = $this->periods->oldest();
		if ( null === $oldest || $oldest > $first ) {
			return null;
		}

		$groups    = $this->periods->load( $first, DayBounds::shift( $end, -1 ) )['groups'];
		$by_status = self::sum_by( $groups, 'status' );
		$accuracy  = $this->stats->accuracy( $bounds->start( $first ), $bounds->start( $end ) );
		$feedback  = array_sum( array_column( $accuracy, 'feedback' ) );

		return array(
			'decisions'    => array_sum( $by_status ),
			'errors'       => $by_status['error'] ?? 0,
			'spam_stopped' => self::spam( $groups )['stopped'],
			'cost_nanos'   => array_sum( array_column( $groups, 'cost_nanos' ) ),
			'feedback'     => $feedback,
			'accuracy'     => self::ratio( array_sum( array_column( $accuracy, 'correct' ) ), $feedback ),
		);
	}

	/**
	 * Spam stopped over the period: the decisions of a spam category
	 * (`spam`, or `bot` for the registration Sources) applied
	 * automatically, and those held for a human (suggested or waiting for
	 * review). The weekly summary e-mail counts the same way.
	 *
	 * @param array[] $groups Daily groups.
	 * @phpstan-param list<Group> $groups
	 * @return array{stopped: int, held: int}
	 */
	public static function spam( array $groups ): array {
		$spam = array(
			'stopped' => 0,
			'held'    => 0,
		);
		foreach ( $groups as $group ) {
			if ( ! in_array( $group['label'], self::SPAM_CATEGORIES, true ) ) {
				continue;
			}
			if ( Decision::AUTO === $group['status'] ) {
				$spam['stopped'] += $group['decisions'];
			} elseif ( in_array( $group['status'], array( Decision::SUGGESTED, Decision::PENDING_REVIEW ), true ) ) {
				$spam['held'] += $group['decisions'];
			}
		}
		return $spam;
	}

	/**
	 * Messages per Source and category over the period, in the
	 * order of the Sources then of their categories; failed calls and empty
	 * categories are left out.
	 *
	 * @param array[] $groups Daily groups.
	 * @phpstan-param list<Group> $groups
	 * @return list<array{source: string, source_label: string, category: string, label: string, decisions: int, auto: int}>
	 */
	private function by_category( array $groups ): array {
		$counts = array();
		foreach ( $groups as $group ) {
			if ( Decision::ERROR === $group['status'] || '' === (string) $group['label'] ) {
				continue;
			}
			$key = $group['source'] . '|' . $group['label'];
			if ( ! isset( $counts[ $key ] ) ) {
				$counts[ $key ] = array(
					'source'    => (string) $group['source'],
					'category'  => (string) $group['label'],
					'decisions' => 0,
					'auto'      => 0,
				);
			}
			$counts[ $key ]['decisions'] += $group['decisions'];
			if ( Decision::AUTO === $group['status'] ) {
				$counts[ $key ]['auto'] += $group['decisions'];
			}
		}

		$order = array_flip( array_keys( $this->registry->all() ) );
		$rows  = array();
		foreach ( $counts as $count ) {
			$source   = $this->registry->get( $count['source'] );
			$settings = null === $source ? null : $this->settings->get( $source );
			$position = 0;
			$label    = $count['category'];
			foreach ( null === $settings ? array() : $settings->categories as $index => $category ) {
				if ( $category->id === $count['category'] ) {
					$position = $index;
					$label    = $category->label;
				}
			}
			$rows[] = array(
				'source'       => $count['source'],
				'source_label' => null === $source ? $count['source'] : $source->label(),
				'category'     => $count['category'],
				'label'        => $label,
				'decisions'    => $count['decisions'],
				'auto'         => $count['auto'],
				'order'        => array( $order[ $count['source'] ] ?? PHP_INT_MAX, $position, -$count['decisions'] ),
			);
		}//end foreach
		usort( $rows, static fn ( array $a, array $b ): int => $a['order'] <=> $b['order'] );

		return array_map(
			static function ( array $row ): array {
				unset( $row['order'] );
				return $row;
			},
			$rows
		);
	}

	/**
	 * One entry per day of the period, empty days included. `failed` is the
	 * part of `sources` the model gave no answer for.
	 *
	 * @param array[]  $groups Daily groups.
	 * @param string[] $dates  Every local date of the period.
	 * @phpstan-param list<Group> $groups
	 * @phpstan-param list<string> $dates
	 * @return list<array{date: string, total: int, sources: array<string, int>, failed: array<string, int>}>
	 */
	private static function days( array $groups, array $dates ): array {
		$by_day = array();
		foreach ( $dates as $date ) {
			$by_day[ $date ] = array(
				'date'    => $date,
				'total'   => 0,
				'sources' => array(),
				'failed'  => array(),
			);
		}
		foreach ( $groups as $group ) {
			if ( ! isset( $by_day[ $group['date'] ] ) ) {
				continue;
			}
			$by_day[ $group['date'] ]['total']                      += $group['decisions'];
			$by_day[ $group['date'] ]['sources'][ $group['source'] ] = ( $by_day[ $group['date'] ]['sources'][ $group['source'] ] ?? 0 ) + $group['decisions'];
			if ( Decision::ERROR === $group['status'] ) {
				$by_day[ $group['date'] ]['failed'][ $group['source'] ] = ( $by_day[ $group['date'] ]['failed'][ $group['source'] ] ?? 0 ) + $group['decisions'];
			}
		}
		foreach ( $by_day as $date => $day ) {
			ksort( $by_day[ $date ]['sources'] );
			ksort( $by_day[ $date ]['failed'] );
		}
		return array_values( $by_day );
	}

	/**
	 * Decisions per value of one dimension, sorted by that value.
	 *
	 * @param array[] $groups Daily groups.
	 * @param string  $key    Dimension (status, source, model…).
	 * @phpstan-param list<Group> $groups
	 * @phpstan-param 'status'|'source'|'model'|'provider'|'prompt_version'|'label' $key
	 * @return array<string, int>
	 */
	public static function sum_by( array $groups, string $key ): array {
		$sums = array();
		foreach ( $groups as $group ) {
			$sums[ $group[ $key ] ] = ( $sums[ $group[ $key ] ] ?? 0 ) + $group['decisions'];
		}
		ksort( $sums );
		return $sums;
	}

	/**
	 * Volume, errors and cost per Source.
	 *
	 * @param array[] $groups Daily groups.
	 * @phpstan-param list<Group> $groups
	 * @return array<string, array{decisions: int, errors: int, cost_nanos: int}>
	 */
	private function by_source( array $groups ): array {
		$sources = array();
		foreach ( $groups as $group ) {
			$id                            = $group['source'];
			$sources[ $id ]                = $sources[ $id ] ?? array(
				'decisions'  => 0,
				'errors'     => 0,
				'cost_nanos' => 0,
			);
			$sources[ $id ]['decisions']  += $group['decisions'];
			$sources[ $id ]['errors']     += 'error' === $group['status'] ? $group['decisions'] : 0;
			$sources[ $id ]['cost_nanos'] += $group['cost_nanos'];
		}
		ksort( $sources );
		return $sources;
	}

	/**
	 * Failed attempts per error code, most frequent first.
	 *
	 * @param array[] $groups Daily groups.
	 * @phpstan-param list<Group> $groups
	 * @return list<array{code: string, count: int}>
	 */
	private static function errors( array $groups ): array {
		$codes = array();
		foreach ( $groups as $group ) {
			if ( 'error' !== $group['status'] ) {
				continue;
			}
			$code           = '' === $group['error_code'] ? 'unknown' : $group['error_code'];
			$codes[ $code ] = ( $codes[ $code ] ?? 0 ) + $group['decisions'];
		}
		$list = array();
		foreach ( $codes as $code => $count ) {
			$list[] = array(
				'code'  => (string) $code,
				'count' => $count,
			);
		}
		usort( $list, static fn ( array $a, array $b ): int => array( $b['count'], $a['code'] ) <=> array( $a['count'], $b['code'] ) );
		return $list;
	}

	/**
	 * Latency of the answered calls: exact (nearest rank) when every day
	 * comes from the raw decisions, approximate (histogram) when stored days
	 * are involved.
	 *
	 * @param array{groups: list<Group>, stored: bool} $period Period.
	 * @param string                                   $since  UTC start.
	 * @return array{p50: int|null, p95: int|null, samples: int, approximate: bool}
	 */
	private function latency( array $period, string $since ): array {
		if ( ! $period['stored'] ) {
			return $this->stats->latency( $since ) + array( 'approximate' => false );
		}
		$counts = PeriodGroups::latency( $period['groups'] );
		return array(
			'p50'         => LatencyHistogram::percentile( $counts, 0.5 ),
			'p95'         => LatencyHistogram::percentile( $counts, 0.95 ),
			'samples'     => array_sum( $counts ),
			'approximate' => true,
		);
	}

	/**
	 * Per Source: volume, cost and accuracy, with the breakdown by model and
	 * prompt version. Every registered Source is listed, then any unknown
	 * identifier found in the tables (a Source whose plugin was removed).
	 *
	 * @param array<string, array{decisions: int, errors: int, cost_nanos: int}>                              $by_source Volume per Source.
	 * @param list<array{source: string, model: string, prompt_version: string, feedback: int, correct: int}> $accuracy  Accuracy groups.
	 * @return list<array<string, mixed>>
	 */
	private function sources( array $by_source, array $accuracy ): array {
		$ids = array_keys( $this->registry->all() );
		foreach ( array_merge( array_keys( $by_source ), array_column( $accuracy, 'source' ) ) as $id ) {
			if ( ! in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
		}

		$list = array();
		foreach ( $ids as $id ) {
			$source  = $this->registry->get( $id );
			$current = null === $source ? null : $this->current_version( $source );
			$volume  = $by_source[ $id ] ?? array(
				'decisions'  => 0,
				'errors'     => 0,
				'cost_nanos' => 0,
			);

			$versions = array();
			foreach ( $accuracy as $group ) {
				if ( $group['source'] !== $id ) {
					continue;
				}
				$versions[] = array(
					'model'          => $group['model'],
					'prompt_version' => $group['prompt_version'],
					'current'        => $group['prompt_version'] === $current,
					'feedback'       => $group['feedback'],
					'correct'        => $group['correct'],
					'accuracy'       => self::ratio( $group['correct'], $group['feedback'] ),
				);
			}
			$feedback = array_sum( array_column( $versions, 'feedback' ) );
			$correct  = array_sum( array_column( $versions, 'correct' ) );

			$list[] = array(
				'id'                     => $id,
				'label'                  => null === $source ? $id : $source->label(),
				'registered'             => null !== $source,
				'decisions'              => $volume['decisions'],
				'errors'                 => $volume['errors'],
				'cost_nanos'             => $volume['cost_nanos'],
				'feedback'               => $feedback,
				'correct'                => $correct,
				'accuracy'               => self::ratio( $correct, $feedback ),
				'current_prompt_version' => $current,
				'versions'               => $versions,
			);
		}//end foreach
		return $list;
	}

	/**
	 * The ten confidence bands, empty ones included.
	 *
	 * @param array<int, array{feedback: int, correct: int, mean_confidence: float}> $bands Bands with data.
	 * @return list<array{from: float, to: float, feedback: int, correct: int, accuracy: float|null, mean_confidence: float|null}>
	 */
	private function bands( array $bands ): array {
		$list = array();
		for ( $band = 0; $band < 10; $band++ ) {
			$data   = $bands[ $band ] ?? null;
			$list[] = array(
				'from'            => $band / 10.0,
				'to'              => ( $band + 1 ) / 10.0,
				'feedback'        => $data['feedback'] ?? 0,
				'correct'         => $data['correct'] ?? 0,
				'accuracy'        => null === $data ? null : self::ratio( $data['correct'], $data['feedback'] ),
				'mean_confidence' => $data['mean_confidence'] ?? null,
			);
		}
		return $list;
	}

	/**
	 * Prompt version of the questions the Source sends today.
	 *
	 * @param Source $source Source.
	 */
	private function current_version( Source $source ): string {
		return RealtimeGate::prompt_version( $source->questions( $this->settings->get( $source ) ) );
	}

	/**
	 * A share rounded to four decimals, null when there is nothing to divide.
	 *
	 * @param int $part  Numerator.
	 * @param int $whole Denominator.
	 */
	public static function ratio( int $part, int $whole ): ?float {
		return $whole > 0 ? round( $part / $whole, 4 ) : null;
	}
}
