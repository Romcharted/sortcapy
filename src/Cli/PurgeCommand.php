<?php
/**
 * WP-CLI: wp sortcapy purge.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Cli;

use SortCapy\Privacy\Purge;
use SortCapy\Settings\Settings;

/**
 * Applies the retention periods now, as the daily action does.
 */
final class PurgeCommand {

	/**
	 * Builds the command.
	 *
	 * @param Purge    $purge    Purge.
	 * @param Settings $settings Settings (retention).
	 */
	public function __construct( private Purge $purge, private Settings $settings ) {
	}

	/**
	 * Deletes what is older than the retention periods.
	 *
	 * Raw answers older than the raw answer period are emptied; decisions and
	 * finished bulk jobs older than the decision period are deleted, except
	 * decisions still waiting for a review; feedback is deleted only when its
	 * period is not 0 (unlimited).
	 *
	 * Decisions are counted in the daily statistics before they are deleted:
	 * the days not stored yet are stored first.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Show what would be removed, and remove nothing.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sortcapy purge
	 *     wp sortcapy purge --dry-run
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Named arguments.
	 */
	public function __invoke( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WP-CLI signature.
		$retention = $this->settings->retention();
		\WP_CLI::log(
			sprintf(
				/* translators: 1: days for raw answers, 2: days for decisions, 3: days for feedback or "unlimited". */
				__( 'Retention: raw answers %1$d days, decisions %2$d days, feedback %3$s.', 'sortcapy' ),
				$retention->raw_days,
				$retention->decision_days,
				0 === $retention->feedback_days ? __( 'unlimited', 'sortcapy' ) : (string) $retention->feedback_days
			)
		);

		if ( ! empty( $assoc_args['dry-run'] ) ) {
			$counts = $this->purge->dry_run();
			\WP_CLI::success(
				sprintf(
					/* translators: 1: raw answers, 2: decisions, 3: jobs, 4: feedback rows. */
					__( 'Dry run, nothing removed. A purge would empty %1$d raw answers and delete %2$d decisions, %3$d jobs and %4$d feedback rows.', 'sortcapy' ),
					$counts['answers'],
					$counts['decisions'],
					$counts['jobs'],
					$counts['feedback']
				)
			);
			if ( $counts['shadow'] > 0 ) {
				/* translators: %d: number of rows. */
				\WP_CLI::log( sprintf( _n( 'It would also delete %d answer of the shadow model.', 'It would also delete %d answers of the shadow model.', $counts['shadow'], 'sortcapy' ), $counts['shadow'] ) );
			}
			return;
		}

		$totals = array(
			'answers'   => 0,
			'decisions' => 0,
			'jobs'      => 0,
			'feedback'  => 0,
			'shadow'    => 0,
		);
		do {
			$counts = $this->purge->purge_once( Purge::BATCH );
			foreach ( array_keys( $totals ) as $key ) {
				$totals[ $key ] += $counts[ $key ];
			}
		} while ( $counts['more'] );

		\WP_CLI::success(
			sprintf(
				/* translators: 1: raw answers emptied, 2: decisions deleted, 3: jobs deleted, 4: feedback rows deleted. */
				__( 'Purged: %1$d raw answers, %2$d decisions, %3$d jobs, %4$d feedback rows.', 'sortcapy' ),
				$totals['answers'],
				$totals['decisions'],
				$totals['jobs'],
				$totals['feedback']
			)
		);
		if ( $totals['shadow'] > 0 ) {
			/* translators: %d: number of rows. */
			\WP_CLI::log( sprintf( _n( 'Also deleted %d answer of the shadow model.', 'Also deleted %d answers of the shadow model.', $totals['shadow'], 'sortcapy' ), $totals['shadow'] ) );
		}
	}
}
