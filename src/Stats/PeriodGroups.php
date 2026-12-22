<?php
/**
 * Daily groups of a period, from the table or the raw decisions.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Stats;

use SortCapy\Db\DailyStatsRepository;

/**
 * Days up to `sortcapy_stats_rolled_until` come from the daily table; later
 * days (today, and any day the background run has not stored yet) are
 * grouped from the raw decisions in the same shape. The figures are the same
 * either way; only the latency percentiles become approximate when stored
 * days are involved.
 *
 * @phpstan-import-type Group from DailyStatsRepository
 */
final class PeriodGroups {

	/**
	 * Builds the service.
	 *
	 * @param DailyStatsRepository $repo   Table.
	 * @param DailyRollup          $rollup Progress of the table.
	 */
	public function __construct( private DailyStatsRepository $repo, private DailyRollup $rollup ) {
	}

	/**
	 * The local days helper.
	 */
	public function days(): DayBounds {
		return $this->rollup->days();
	}

	/**
	 * First local date with data, stored or raw; null when there is none.
	 */
	public function oldest(): ?string {
		$decision = $this->repo->oldest_decision();
		$dates    = array_filter(
			array(
				$this->repo->oldest_day(),
				null === $decision ? null : $this->days()->date_of_utc( $decision ),
			)
		);
		return array() === $dates ? null : min( $dates );
	}

	/**
	 * Groups of the local days $first to $last (both included).
	 *
	 * @param string      $first  First local date.
	 * @param string      $last   Last local date.
	 * @param string|null $source Only this Source.
	 * @return array{groups: list<Group>, stored: bool}
	 */
	public function load( string $first, string $last, ?string $source = null ): array {
		$until     = $this->rollup->rolled_until();
		$stored_to = null === $until ? null : min( $until, $last );
		$groups    = array();
		$stored    = false;

		if ( null !== $stored_to && $stored_to >= $first ) {
			$groups = $this->repo->stored_groups( $first, $stored_to, $source );
			$stored = true;
			$first  = DayBounds::shift( $stored_to, 1 );
		}
		if ( $first <= $last ) {
			$groups = array_merge( $groups, $this->repo->raw_groups( $this->rollup->days()->bounds( DayBounds::range( $first, $last ) ), $source ) );
		}

		return array(
			'groups' => $groups,
			'stored' => $stored,
		);
	}

	/**
	 * Merged latency histogram of some groups.
	 *
	 * @param array[] $groups Groups.
	 * @phpstan-param list<Group> $groups
	 * @return list<int>
	 */
	public static function latency( array $groups ): array {
		$counts = array_fill( 0, LatencyHistogram::size(), 0 );
		foreach ( $groups as $group ) {
			$counts = LatencyHistogram::merge( $counts, $group['latency'] );
		}
		return $counts;
	}
}
