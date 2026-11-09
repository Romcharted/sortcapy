<?php
/**
 * WP-CLI: statistics.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Cli;

use SortCapy\Review\Stats;
use SortCapy\Stats\DailyRollup;
use SortCapy\Stats\DayBounds;
use SortCapy\Stats\ModelComparison;

/**
 * `wp sortcapy stats`: the Dashboard figures in the terminal, and the
 * rebuild of the daily statistics.
 */
final class StatsCommand {

	/**
	 * Builds the command.
	 *
	 * @param Stats           $stats  Dashboard report.
	 * @param ModelComparison $models Model versions.
	 * @param DailyRollup     $rollup Daily statistics.
	 */
	public function __construct( private Stats $stats, private ModelComparison $models, private DailyRollup $rollup ) {
	}

	/**
	 * Shows the statistics, or rebuilds the daily statistics.
	 *
	 * Without an action, prints the figures of the period per Source, per
	 * category, per day or per model version. `rebuild` recomputes stored days from the
	 * decisions (days the retention purge has started on are skipped: their
	 * decisions are gone). `status` shows how far the daily statistics go.
	 *
	 * ## OPTIONS
	 *
	 * [<action>]
	 * : What to do.
	 * ---
	 * default: show
	 * options:
	 *   - show
	 *   - rebuild
	 *   - status
	 * ---
	 *
	 * [--days=<days>]
	 * : Days covered, today included (show).
	 * ---
	 * default: 30
	 * ---
	 *
	 * [--source=<source>]
	 * : Only this Source (show --by=category or --by=model).
	 *
	 * [--by=<by>]
	 * : Breakdown (show).
	 * ---
	 * default: source
	 * options:
	 *   - source
	 *   - category
	 *   - day
	 *   - model
	 * ---
	 *
	 * [--from=<date>]
	 * : First local date to rebuild (Y-m-d); the oldest complete day by default.
	 *
	 * [--to=<date>]
	 * : Last local date to rebuild (Y-m-d); yesterday by default.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp sortcapy stats
	 *     wp sortcapy stats --by=category --source=comments
	 *     wp sortcapy stats --by=model --days=90
	 *     wp sortcapy stats rebuild --from=2026-10-01
	 *     wp sortcapy stats status
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Named arguments.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		$action = $args[0] ?? 'show';
		if ( 'rebuild' === $action ) {
			$this->rebuild( $assoc_args );
			return;
		}
		if ( 'status' === $action ) {
			$this->status();
			return;
		}

		$days   = max( 1, min( Stats::MAX_DAYS, (int) ( $assoc_args['days'] ?? 30 ) ) );
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		$by     = (string) ( $assoc_args['by'] ?? 'source' );

		if ( 'category' === $by ) {
			$source = isset( $assoc_args['source'] ) ? (string) $assoc_args['source'] : null;
			$rows   = array();
			foreach ( $this->stats->volumes( $days, time(), $source )['sources'] as $item ) {
				foreach ( $item['categories'] as $category ) {
					$rows[] = array(
						'source'         => $item['id'],
						'category'       => '' === $category['id'] ? '-' : $category['id'],
						'label'          => $category['label'],
						'decisions'      => $category['decisions'],
						'auto'           => $category['auto'],
						'suggested'      => $category['suggested'],
						'pending_review' => $category['pending_review'],
					);
				}
			}
			\WP_CLI\Utils\format_items( $format, $rows, array( 'source', 'category', 'label', 'decisions', 'auto', 'suggested', 'pending_review' ) );
			return;
		}

		if ( 'model' === $by ) {
			$source = isset( $assoc_args['source'] ) ? (string) $assoc_args['source'] : null;
			$report = $this->models->report( $source, $days, time() );
			$rows   = array();
			foreach ( is_array( $report['models'] ) ? $report['models'] : array() as $model ) {
				$rows[] = array(
					'provider'        => $model['provider'],
					'model'           => $model['model'],
					'first_seen'      => $model['first_seen'],
					'last_seen'       => $model['last_seen'],
					'decisions'       => $model['decisions'],
					'error_rate'      => self::percent( $model['error_rate'] ),
					'accuracy'        => self::percent( $model['accuracy'] ),
					'feedback'        => $model['feedback'],
					'mean_confidence' => null === $model['mean_confidence'] ? '' : (string) $model['mean_confidence'],
					'auto_share'      => self::percent( $model['auto_share'] ),
					'cost_per_1000'   => null === $model['cost_per_1000_nanos'] ? '' : self::usd( (int) $model['cost_per_1000_nanos'] ),
					'latency_p50'     => null === $model['latency_p50'] ? '' : '~' . $model['latency_p50'] . ' ms',
					'latency_p95'     => null === $model['latency_p95'] ? '' : '~' . $model['latency_p95'] . ' ms',
				);
			}
			\WP_CLI\Utils\format_items( $format, $rows, array( 'provider', 'model', 'first_seen', 'last_seen', 'decisions', 'error_rate', 'accuracy', 'feedback', 'mean_confidence', 'auto_share', 'cost_per_1000', 'latency_p50', 'latency_p95' ) );
			if ( 'table' === $format && is_array( $report['drift'] ) && true === $report['drift']['detected'] ) {
				\WP_CLI::warning( __( 'The provider answered with more than one version of the selected model since it was chosen: compare them above, and check the calibration in SortCapy > Quality.', 'sortcapy' ) );
			}
			return;
		}//end if

		$report = $this->stats->report( $days, time() );
		if ( 'day' === $by ) {
			$rows = array();
			foreach ( $report['by_day'] as $day ) {
				$rows[] = array(
					'date'      => $day['date'],
					'decisions' => $day['total'],
				);
			}
			\WP_CLI\Utils\format_items( $format, $rows, array( 'date', 'decisions' ) );
			return;
		}

		$rows = array();
		foreach ( $report['sources'] as $source ) {
			$rows[] = array(
				'source'    => $source['id'],
				'decisions' => $source['decisions'],
				'errors'    => $source['errors'],
				'cost'      => self::usd( (int) $source['cost_nanos'] ),
				'feedback'  => $source['feedback'],
				'accuracy'  => self::percent( $source['accuracy'] ),
			);
		}
		\WP_CLI\Utils\format_items( $format, $rows, array( 'source', 'decisions', 'errors', 'cost', 'feedback', 'accuracy' ) );

		if ( 'table' === $format ) {
			$latency = $report['latency'];
			\WP_CLI::log(
				sprintf(
					/* translators: 1: "~" when approximate, 2: median latency, 3: 95th percentile, 4: number of calls. */
					__( 'Latency: p50 %1$s%2$s ms, p95 %1$s%3$s ms over %4$d calls.', 'sortcapy' ),
					$latency['approximate'] ? '~' : '',
					null === $latency['p50'] ? '-' : (string) $latency['p50'],
					null === $latency['p95'] ? '-' : (string) $latency['p95'],
					$latency['samples']
				)
			);
		}
	}

	/**
	 * `wp sortcapy stats rebuild`.
	 *
	 * @param array<string, string> $assoc_args Named arguments.
	 */
	private function rebuild( array $assoc_args ): void {
		$yesterday = DayBounds::shift( $this->rollup->today(), -1 );
		$from      = (string) ( $assoc_args['from'] ?? '' );
		$to        = (string) ( $assoc_args['to'] ?? $yesterday );
		if ( '' === $from ) {
			$from = $yesterday;
			// The oldest day whose decisions are all still there.
			while ( $this->rollup->is_complete( DayBounds::shift( $from, -1 ) ) && $from > '2000-01-01' ) {
				$from = DayBounds::shift( $from, -1 );
			}
		}
		if ( ! DayBounds::is_date( $from ) || ! DayBounds::is_date( $to ) || $from > $to ) {
			\WP_CLI::error( __( 'Give --from and --to as dates (Y-m-d), the first one not after the second.', 'sortcapy' ) );
		}

		$result = $this->rollup->rebuild( $from, $to );
		if ( array() !== $result['skipped'] ) {
			\WP_CLI::warning(
				sprintf(
					/* translators: 1: number of days, 2: first date, 3: last date. */
					__( '%1$d days kept as they are (%2$s to %3$s): the retention purge already removed some of their decisions.', 'sortcapy' ),
					count( $result['skipped'] ),
					$result['skipped'][0],
					$result['skipped'][ count( $result['skipped'] ) - 1 ]
				)
			);
		}
		\WP_CLI::success(
			sprintf(
				/* translators: %d: number of days. */
				_n( '%d day rebuilt.', '%d days rebuilt.', count( $result['rebuilt'] ), 'sortcapy' ),
				count( $result['rebuilt'] )
			)
		);
	}

	/**
	 * `wp sortcapy stats status`.
	 */
	private function status(): void {
		$until = $this->rollup->rolled_until();
		if ( null === $until ) {
			\WP_CLI::log( __( 'The daily statistics are not filled yet: the Dashboard reads every decision meanwhile.', 'sortcapy' ) );
			return;
		}
		\WP_CLI::log(
			sprintf(
				/* translators: %s: date. */
				__( 'Daily statistics stored up to %s (site time zone).', 'sortcapy' ),
				$until
			)
		);
		if ( $this->rollup->is_behind() ) {
			\WP_CLI::log( __( 'Some finished days are not stored yet; a background run is filling them, and the Dashboard reads their decisions meanwhile.', 'sortcapy' ) );
		}
	}

	/**
	 * A share as a percentage ('' when null).
	 *
	 * @param mixed $share Share between 0 and 1, or null.
	 */
	private static function percent( mixed $share ): string {
		return is_numeric( $share ) ? number_format( (float) $share * 100, 1 ) . ' %' : '';
	}

	/**
	 * Nano-dollars as dollars.
	 *
	 * @param int $nanos Nano-dollars.
	 */
	private static function usd( int $nanos ): string {
		return '$' . number_format( $nanos / 1e9, 4 );
	}
}
