<?php
/**
 * Figures of one week for the weekly summary.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Digest;

use SortCapy\Db\DecisionQuery;
use SortCapy\Db\DecisionRepository;
use SortCapy\Db\StatsRepository;
use SortCapy\Jev\Clock;
use SortCapy\Pipeline\Decision;
use SortCapy\Pipeline\Shadow;
use SortCapy\Pipeline\ShadowBudget;
use SortCapy\Review\DecisionPresenter;
use SortCapy\Review\Stats;
use SortCapy\Sources\Registry;
use SortCapy\Stats\DayBounds;
use SortCapy\Stats\PeriodGroups;

/**
 * Counts of a local week and of the week before, read the way the Dashboard
 * reads them (lot 15: the daily table, and the raw decisions for the days it
 * does not hold yet). Counters only: no text, no object, no person.
 *
 * @phpstan-import-type Group from \SortCapy\Db\DailyStatsRepository
 * @phpstan-type SourceRow array{id: string, label: string, decisions: int, auto: int, waiting: int}
 * @phpstan-type Figures array{period: array{first: string, last: string}, generated_at: int, sample: bool, decisions: int, previous_decisions: int, errors: int, spam: array{stopped: int, held: int}, previous_spam: array{stopped: int, held: int}, queue: array{size: int, oldest: string|null}, accuracy: array{checked: int, correct: int, rate: float|null}, previous_accuracy: float|null, cost: array{week: int, previous: int, month: int, month_first: string, per_1000: int|null, shadow_month: int|null}, sources: list<SourceRow>, more_sources: int}
 */
final class WeeklyFigures {

	/**
	 * Fewest checked items for an accuracy to be shown.
	 */
	public const MIN_CHECKED = 10;

	/**
	 * Most Sources listed one by one.
	 */
	public const MAX_SOURCES = 6;

	/**
	 * Builds the service.
	 *
	 * @param PeriodGroups       $periods   Daily groups.
	 * @param StatsRepository    $stats     Accuracy.
	 * @param DecisionRepository $decisions Review queue.
	 * @param Registry           $registry  Sources (their names).
	 * @param ShadowBudget       $budget    Shadow model spending.
	 * @param Shadow             $shadow    Shadow model state.
	 * @param Clock              $clock     Clock.
	 */
	public function __construct(
		private PeriodGroups $periods,
		private StatsRepository $stats,
		private DecisionRepository $decisions,
		private Registry $registry,
		private ShadowBudget $budget,
		private Shadow $shadow,
		private Clock $clock,
	) {
	}

	/**
	 * The figures of the seven local days from $first.
	 *
	 * @param string $first First local day (Y-m-d).
	 * @return array<string, mixed>
	 * @phpstan-return Figures
	 */
	public function week( string $first ): array {
		$bounds   = $this->periods->days();
		$last     = DayBounds::shift( $first, 6 );
		$before   = DayBounds::shift( $first, -7 );
		$month    = substr( $last, 0, 8 ) . '01';
		$groups   = $this->periods->load( $first, $last )['groups'];
		$previous = $this->periods->load( $before, DayBounds::shift( $first, -1 ) )['groups'];
		// The calendar month of the week's last day, up to that day.
		$monthly = $month >= $first
			? array_values( array_filter( $groups, static fn ( array $group ): bool => $group['date'] >= $month ) )
			: $this->periods->load( $month, $last )['groups'];

		$accuracy = $this->accuracy( $bounds->start( $first ), $bounds->start( DayBounds::shift( $last, 1 ) ) );
		$earlier  = $this->accuracy( $bounds->start( $before ), $bounds->start( $first ) );
		$queue    = $this->decisions->search( DecisionQuery::queue( '', '', 1, 1 ) );

		$decisions = self::sum( $groups );
		$cost      = self::sum( $groups, 'cost_nanos' );
		$shadow    = null;
		if ( Shadow::STATE_OFF !== $this->shadow->state() ) {
			$shadow = $this->budget->spent( str_replace( '-', '', substr( $last, 0, 7 ) ) );
		}

		$sources = $this->sources( $groups );

		return array(
			'period'             => array(
				'first' => $first,
				'last'  => $last,
			),
			'generated_at'       => (int) $this->clock->now(),
			'sample'             => false,
			'decisions'          => $decisions,
			'previous_decisions' => self::sum( $previous ),
			'errors'             => self::sum( array_values( array_filter( $groups, static fn ( array $group ): bool => Decision::ERROR === $group['status'] ) ) ),
			'spam'               => Stats::spam( $groups ),
			'previous_spam'      => Stats::spam( $previous ),
			'queue'              => array(
				'size'   => $queue['total'],
				'oldest' => isset( $queue['rows'][0]['created_at'] ) ? DecisionPresenter::utc( (string) $queue['rows'][0]['created_at'] ) : null,
			),
			'accuracy'           => $accuracy,
			'previous_accuracy'  => $earlier['rate'],
			'cost'               => array(
				'week'         => $cost,
				'previous'     => self::sum( $previous, 'cost_nanos' ),
				'month'        => self::sum( $monthly, 'cost_nanos' ),
				'month_first'  => $month,
				'per_1000'     => $decisions > 0 ? (int) round( $cost * 1000 / $decisions ) : null,
				'shadow_month' => $shadow,
			),
			'sources'            => array_slice( $sources, 0, self::MAX_SOURCES ),
			'more_sources'       => max( 0, count( $sources ) - self::MAX_SOURCES ),
		);
	}

	/**
	 * Example figures for the demo mode: nothing real to sum up, but the
	 * owner can see what the e-mail looks like.
	 *
	 * @param string $first First local day (Y-m-d).
	 * @param int    $now   Unix time.
	 * @return array<string, mixed>
	 * @phpstan-return Figures
	 */
	public static function sample( string $first, int $now ): array {
		$last = DayBounds::shift( $first, 6 );
		return array(
			'period'             => array(
				'first' => $first,
				'last'  => $last,
			),
			'generated_at'       => $now,
			'sample'             => true,
			'decisions'          => 1284,
			'previous_decisions' => 1190,
			'errors'             => 2,
			'spam'               => array(
				'stopped' => 412,
				'held'    => 9,
			),
			'previous_spam'      => array(
				'stopped' => 388,
				'held'    => 12,
			),
			'queue'              => array(
				'size'   => 7,
				'oldest' => gmdate( 'c', $now - 2 * DAY_IN_SECONDS ),
			),
			'accuracy'           => array(
				'checked' => 64,
				'correct' => 62,
				'rate'    => 62 / 64,
			),
			'previous_accuracy'  => 0.95,
			'cost'               => array(
				'week'         => 27_000_000,
				'previous'     => 25_000_000,
				'month'        => 61_000_000,
				'month_first'  => substr( $last, 0, 8 ) . '01',
				'per_1000'     => 21_028_000,
				'shadow_month' => null,
			),
			'sources'            => array(
				array(
					'id'        => 'comments',
					'label'     => __( 'Comments', 'sortcapy' ),
					'decisions' => 1034,
					'auto'      => 1012,
					'waiting'   => 5,
				),
				array(
					'id'        => 'cf7',
					'label'     => 'Contact Form 7',
					'decisions' => 214,
					'auto'      => 209,
					'waiting'   => 2,
				),
				array(
					'id'        => 'registrations',
					'label'     => __( 'Registrations', 'sortcapy' ),
					'decisions' => 36,
					'auto'      => 36,
					'waiting'   => 0,
				),
			),
			'more_sources'       => 0,
		);
	}

	/**
	 * Accuracy over the feedback given between two UTC datetimes: the latest
	 * word of a person on each decision (as the Dashboard).
	 *
	 * @param string $since UTC datetime, included.
	 * @param string $until UTC datetime, excluded.
	 * @return array{checked: int, correct: int, rate: float|null}
	 */
	private function accuracy( string $since, string $until ): array {
		$rows    = $this->stats->accuracy( $since, $until );
		$checked = array_sum( array_column( $rows, 'feedback' ) );
		$correct = array_sum( array_column( $rows, 'correct' ) );
		return array(
			'checked' => $checked,
			'correct' => $correct,
			'rate'    => $checked >= self::MIN_CHECKED ? $correct / $checked : null,
		);
	}

	/**
	 * Decisions per Source, busiest first.
	 *
	 * @param array[] $groups Daily groups.
	 * @phpstan-param list<Group> $groups
	 * @return list<SourceRow>
	 */
	private function sources( array $groups ): array {
		$rows = array();
		foreach ( $groups as $group ) {
			$id                        = $group['source'];
			$rows[ $id ]               = $rows[ $id ] ?? array(
				'id'        => $id,
				'label'     => $this->registry->get( $id )?->label() ?? $id,
				'decisions' => 0,
				'auto'      => 0,
				'waiting'   => 0,
			);
			$rows[ $id ]['decisions'] += $group['decisions'];
			if ( Decision::AUTO === $group['status'] ) {
				$rows[ $id ]['auto'] += $group['decisions'];
			} elseif ( in_array( $group['status'], array( Decision::SUGGESTED, Decision::PENDING_REVIEW ), true ) ) {
				$rows[ $id ]['waiting'] += $group['decisions'];
			}
		}
		$rows = array_values( $rows );
		usort( $rows, static fn ( array $a, array $b ): int => array( $b['decisions'], $a['label'] ) <=> array( $a['decisions'], $b['label'] ) );
		return $rows;
	}

	/**
	 * Sum of a field over groups.
	 *
	 * @param array[] $groups Daily groups.
	 * @param string  $field  Field.
	 * @phpstan-param list<Group> $groups
	 * @phpstan-param 'decisions'|'cost_nanos' $field
	 */
	private static function sum( array $groups, string $field = 'decisions' ): int {
		return (int) array_sum( array_column( $groups, $field ) );
	}
}
