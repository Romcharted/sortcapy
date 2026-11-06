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
use SortCapy\Pipeline\RealtimeGate;
use SortCapy\Sources\Registry;
use SortCapy\Sources\Source;
use SortCapy\Sources\SourceSettingsStore;

/**
 * Builds the report shown on SortCapy > Dashboard and returned by
 * GET /sortcapy/v1/stats: volume, statuses, accuracy per Source broken down
 * by model and prompt version, calibration, cost, latency, errors and the
 * review queue.
 *
 * The prompt version is a hash of the questions sent: editing a category
 * description starts a new version, so accuracy is grouped by version and the
 * version currently sent is flagged.
 */
final class Stats {

	public const DEFAULT_DAYS = 30;
	public const MAX_DAYS     = 365;

	/**
	 * Builds the service.
	 *
	 * @param StatsRepository     $stats     Aggregates.
	 * @param DecisionRepository  $decisions Review queue.
	 * @param Registry            $registry  Sources.
	 * @param SourceSettingsStore $settings  Source settings.
	 */
	public function __construct(
		private StatsRepository $stats,
		private DecisionRepository $decisions,
		private Registry $registry,
		private SourceSettingsStore $settings,
	) {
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
		$offset = (int) round( (float) get_option( 'gmt_offset', 0 ) * HOUR_IN_SECONDS );
		// Midnight (site time) $days - 1 days ago, as a UTC datetime.
		$start = (int) ( floor( ( $now + $offset ) / DAY_IN_SECONDS ) - ( $days - 1 ) ) * DAY_IN_SECONDS - $offset;
		$since = gmdate( 'Y-m-d H:i:s', $start );

		$by_status = $this->stats->by_status( $since );
		$by_source = $this->stats->by_source( $since );
		$accuracy  = $this->stats->accuracy( $since );

		$decisions = array_sum( $by_status );
		$errors    = $by_status['error'] ?? 0;
		$feedback  = array_sum( array_column( $accuracy, 'feedback' ) );
		$correct   = array_sum( array_column( $accuracy, 'correct' ) );

		$queue = $this->decisions->search( DecisionQuery::queue( '', '', 1, 1 ) );

		return array(
			'period'      => array(
				'days'  => $days,
				'since' => gmdate( 'c', $start ),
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
			'by_day'      => $this->days( $this->stats->by_day( $since, $offset ), $start + $offset, $days ),
			'sources'     => $this->sources( $by_source, $accuracy ),
			'calibration' => $this->bands( $this->stats->calibration( $since ) ),
			'latency'     => $this->stats->latency( $since ),
			'errors'      => $this->stats->errors( $since ),
			'queue'       => array(
				'size'   => $queue['total'],
				'oldest' => isset( $queue['rows'][0]['created_at'] ) ? DecisionPresenter::utc( (string) $queue['rows'][0]['created_at'] ) : null,
			),
		);
	}

	/**
	 * One entry per day of the period, empty days included.
	 *
	 * @param list<array{day: string, source: string, total: int}> $rows       Rows.
	 * @param int                                                  $local_day0 First day, local midnight as a Unix time.
	 * @param int                                                  $days       Number of days.
	 * @return list<array{date: string, total: int, sources: array<string, int>}>
	 */
	private function days( array $rows, int $local_day0, int $days ): array {
		$by_day = array();
		for ( $i = 0; $i < $days; $i++ ) {
			$date            = gmdate( 'Y-m-d', $local_day0 + $i * DAY_IN_SECONDS );
			$by_day[ $date ] = array(
				'date'    => $date,
				'total'   => 0,
				'sources' => array(),
			);
		}
		foreach ( $rows as $row ) {
			if ( ! isset( $by_day[ $row['day'] ] ) ) {
				continue;
			}
			$by_day[ $row['day'] ]['total']                    += $row['total'];
			$by_day[ $row['day'] ]['sources'][ $row['source'] ] = $row['total'];
		}
		return array_values( $by_day );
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
