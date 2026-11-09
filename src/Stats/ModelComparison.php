<?php
/**
 * Comparison of model versions.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Stats;

use SortCapy\Db\StatsRepository;
use SortCapy\Pipeline\Decision;
use SortCapy\Settings\Settings;

/**
 * Compares the model versions that answered over a period, and the two
 * weeks before and after each change of the selected model:
 * decisions, error rate, accuracy (feedback), mean confidence, share acted
 * on automatically, cost per 1,000 decisions and latency.
 *
 * Every decision stores the model that actually answered (for example
 * `typesafe/jev-1.14-20261014` for the pinned `typesafe/jev-1.14`). When the
 * provider starts answering with another version while the selection did
 * not change, `drift` says so: SortCapy cannot prevent it, only show it.
 *
 * Latency is read from the histograms (approximate, "≈").
 *
 * @phpstan-import-type Group from \SortCapy\Db\DailyStatsRepository
 * @phpstan-type Metrics array{decisions: int, errors: int, error_rate: float|null, feedback: int, correct: int, accuracy: float|null, mean_confidence: float|null, auto_share: float|null, cost_nanos: int, cost_per_1000_nanos: int|null, latency_p50: int|null, latency_p95: int|null}
 */
final class ModelComparison {

	public const DEFAULT_DAYS = 90;
	public const MAX_DAYS     = 365;

	/**
	 * Days compared on each side of a change (the day of the change itself
	 * mixes both models and is left out).
	 */
	public const WINDOW_DAYS = 14;

	/**
	 * Builds the service.
	 *
	 * @param PeriodGroups    $periods  Daily groups.
	 * @param StatsRepository $stats    Feedback accuracy.
	 * @param ModelHistory    $history  Changes of the selection.
	 * @param Settings        $settings Selected provider and model.
	 */
	public function __construct(
		private PeriodGroups $periods,
		private StatsRepository $stats,
		private ModelHistory $history,
		private Settings $settings,
	) {
	}

	/**
	 * The comparison over the last $days days, for one Source or all.
	 *
	 * @param string|null $source Source identifier, null for all.
	 * @param int         $days   Period.
	 * @param int         $now    Unix time.
	 * @return array<string, mixed>
	 */
	public function report( ?string $source, int $days, int $now ): array {
		$days   = max( 1, min( self::MAX_DAYS, $days ) );
		$bounds = $this->periods->days();
		$today  = $bounds->date_of( $now );
		$first  = DayBounds::shift( $today, 1 - $days );
		$since  = $bounds->start( $first );
		$groups = $this->periods->load( $first, $today, $source )['groups'];

		$accuracy = $this->accuracy( $source, $since, null );
		$models   = array();
		foreach ( self::split( $groups, static fn ( array $group ): string => $group['provider'] . "\n" . $group['model'] ) as $key => $model_groups ) {
			list( $provider, $model ) = explode( "\n", (string) $key, 2 );
			$dates                    = array_column( $model_groups, 'date' );
			sort( $dates );
			$models[] = array(
				'provider'   => $provider,
				'model'      => $model,
				'first_seen' => $dates[0] ?? '',
				'last_seen'  => $dates[ count( $dates ) - 1 ] ?? '',
			) + self::metrics( $model_groups, $accuracy[ $model ] ?? array( 0, 0 ) );
		}
		usort( $models, static fn ( array $a, array $b ): int => array( $a['first_seen'], $a['model'] ) <=> array( $b['first_seen'], $b['model'] ) );

		$changes = array();
		foreach ( $this->history->changes() as $change ) {
			$day = $bounds->date_of_utc( $change['at'] );
			if ( $day < $first ) {
				continue;
			}
			$changes[] = $change + array(
				'before' => $this->window( $source, $groups, DayBounds::shift( $day, -self::WINDOW_DAYS ), DayBounds::shift( $day, -1 ) ),
				'after'  => $this->window( $source, $groups, DayBounds::shift( $day, 1 ), min( $today, DayBounds::shift( $day, self::WINDOW_DAYS ) ) ),
			);
		}

		$provider = $this->settings->provider();
		$selected = array(
			'provider' => $provider->value,
			'model'    => $this->settings->model( $provider ),
		);

		return array(
			'source'   => $source,
			'days'     => $days,
			'since'    => gmdate( 'c', (int) strtotime( $since . ' UTC' ) ),
			'selected' => $selected,
			'models'   => $models,
			'changes'  => $changes,
			'drift'    => $this->drift( $groups, $selected['provider'] ),
		);
	}

	/**
	 * Served versions of the selected provider since the last change of the
	 * selection (or the start of the period): more than one means the
	 * provider changed the version behind the pinned model.
	 *
	 * @param array[] $groups   Daily groups.
	 * @param string  $provider Selected provider.
	 * @phpstan-param list<Group> $groups
	 * @return array{detected: bool, since: string|null, versions: list<array{model: string, first_seen: string, last_seen: string, decisions: int}>}
	 */
	private function drift( array $groups, string $provider ): array {
		$changes = $this->history->changes();
		$since   = array() === $changes ? null : $this->periods->days()->date_of_utc( $changes[ count( $changes ) - 1 ]['at'] );

		$versions = array();
		foreach ( $groups as $group ) {
			if ( $group['provider'] !== $provider || ( null !== $since && $group['date'] <= $since ) ) {
				continue;
			}
			$model              = $group['model'];
			$versions[ $model ] = array(
				'model'      => $model,
				'first_seen' => min( $versions[ $model ]['first_seen'] ?? $group['date'], $group['date'] ),
				'last_seen'  => max( $versions[ $model ]['last_seen'] ?? $group['date'], $group['date'] ),
				'decisions'  => ( $versions[ $model ]['decisions'] ?? 0 ) + $group['decisions'],
			);
		}
		$versions = array_values( $versions );
		usort( $versions, static fn ( array $a, array $b ): int => array( $a['first_seen'], $a['model'] ) <=> array( $b['first_seen'], $b['model'] ) );

		return array(
			'detected' => count( $versions ) > 1,
			'since'    => $since,
			'versions' => $versions,
		);
	}

	/**
	 * Figures of the days $from to $to.
	 *
	 * @param string|null $source Source identifier.
	 * @param array[]     $groups Daily groups of the period.
	 * @param string      $from   First local date.
	 * @param string      $to     Last local date.
	 * @phpstan-param list<Group> $groups
	 * @return array<string, mixed>
	 */
	private function window( ?string $source, array $groups, string $from, string $to ): array {
		$bounds = $this->periods->days();
		$inside = array_values( array_filter( $groups, static fn ( array $group ): bool => $group['date'] >= $from && $group['date'] <= $to ) );
		$total  = array( 0, 0 );
		if ( $from <= $to ) {
			foreach ( $this->accuracy( $source, $bounds->start( $from ), $bounds->end( $to ) ) as $counts ) {
				$total = array( $total[0] + $counts[0], $total[1] + $counts[1] );
			}
		}
		$models = array_values( array_unique( array_column( $inside, 'model' ) ) );
		sort( $models );
		return array(
			'from'   => $from,
			'to'     => $to,
			'models' => $models,
		) + self::metrics( $inside, $total );
	}

	/**
	 * Feedback per model: model => [checked, right].
	 *
	 * @param string|null $source Source identifier.
	 * @param string      $since  UTC start.
	 * @param string|null $until  UTC end, excluded.
	 * @return array<string, array{0: int, 1: int}>
	 */
	private function accuracy( ?string $source, string $since, ?string $until ): array {
		$models = array();
		foreach ( $this->stats->accuracy( $since, $until ) as $row ) {
			if ( null !== $source && $row['source'] !== $source ) {
				continue;
			}
			$current                 = $models[ $row['model'] ] ?? array( 0, 0 );
			$models[ $row['model'] ] = array( $current[0] + $row['feedback'], $current[1] + $row['correct'] );
		}
		return $models;
	}

	/**
	 * Figures of some groups.
	 *
	 * @param array[]               $groups   Daily groups.
	 * @param array{0: int, 1: int} $feedback Checked and right answers.
	 * @phpstan-param list<Group> $groups
	 * @return Metrics
	 */
	public static function metrics( array $groups, array $feedback ): array {
		$decisions = 0;
		$errors    = 0;
		$auto      = 0;
		$cost      = 0;
		$sum       = 0.0;
		$count     = 0;
		foreach ( $groups as $group ) {
			$decisions += $group['decisions'];
			$errors    += Decision::ERROR === $group['status'] ? $group['decisions'] : 0;
			$auto      += Decision::AUTO === $group['status'] ? $group['decisions'] : 0;
			$cost      += $group['cost_nanos'];
			$sum       += $group['confidence_sum'];
			$count     += $group['confidence_count'];
		}
		$latency  = PeriodGroups::latency( $groups );
		$answered = $decisions - $errors;
		return array(
			'decisions'           => $decisions,
			'errors'              => $errors,
			'error_rate'          => $decisions > 0 ? round( $errors / $decisions, 4 ) : null,
			'feedback'            => $feedback[0],
			'correct'             => $feedback[1],
			'accuracy'            => $feedback[0] > 0 ? round( $feedback[1] / $feedback[0], 4 ) : null,
			'mean_confidence'     => $count > 0 ? round( $sum / $count, 4 ) : null,
			'auto_share'          => $answered > 0 ? round( $auto / $answered, 4 ) : null,
			'cost_nanos'          => $cost,
			'cost_per_1000_nanos' => $decisions > 0 ? (int) round( $cost * 1000 / $decisions ) : null,
			'latency_p50'         => LatencyHistogram::percentile( $latency, 0.5 ),
			'latency_p95'         => LatencyHistogram::percentile( $latency, 0.95 ),
		);
	}

	/**
	 * Groups split by a key.
	 *
	 * @param array[]  $groups Groups.
	 * @param callable $key    Key of a group.
	 * @phpstan-param list<Group> $groups
	 * @phpstan-param callable(Group): string $key
	 * @return array<string, list<Group>>
	 */
	private static function split( array $groups, callable $key ): array {
		$split = array();
		foreach ( $groups as $group ) {
			$split[ $key( $group ) ][] = $group;
		}
		return $split;
	}
}
