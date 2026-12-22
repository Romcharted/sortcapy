<?php
/**
 * E2E fixture of the Accuracy screen, run with `wp eval-file`:
 *
 * - `setup` writes the decisions and human feedback of the Comments source
 *   over the last 30 days (prompt version `e2e-quality`), a switch from Jev
 *   1.13 to Jev 1.14 fifteen days ago in the model history, and stores the
 *   finished days in the daily statistics; prints {decisions, feedback};
 * - `teardown` removes them and empties the daily statistics.
 *
 * Checked answers (the same as tests/Integration/CalibrationTest.php):
 * spam 20 at 0.90 right, 15 at 0.70 right, 5 at 0.65 wrong; ham 25 at 0.92
 * right, 5 at 0.80 wrong. Spam may act alone from 0.70: a drop of 0.15 from
 * 0.85, which the preview flags.
 *
 * No strict_types declaration: `wp eval-file` runs this file through
 * eval(), where a declare() statement is a fatal error.
 *
 * @package SortCapy
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Test fixture in the plugin's own tables.

$sortcapy_args = (array) ( $args ?? array() );
$sortcapy_task = (string) ( $sortcapy_args[0] ?? '' );

const SORTCAPY_QUALITY_VERSION = 'e2e-quality';

/**
 * Removes what setup wrote.
 */
function sortcapy_quality_clean(): void {
	global $wpdb;
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}sortcapy_feedback WHERE prompt_version = %s", SORTCAPY_QUALITY_VERSION ) );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}sortcapy_decisions WHERE prompt_version = %s", SORTCAPY_QUALITY_VERSION ) );
	$wpdb->query( "DELETE FROM {$wpdb->prefix}sortcapy_stats_daily" );
	delete_option( 'sortcapy_stats_rolled_until' );
	delete_option( 'sortcapy_model_history' );
}

if ( 'setup' === $sortcapy_task ) {
	global $wpdb;
	sortcapy_quality_clean();
	// Feedback left by the other specs would change the suggestion: the
	// calibration of this spec rests on its own rows only (test site).
	$wpdb->query( "DELETE FROM {$wpdb->prefix}sortcapy_feedback WHERE source = 'comments'" );
	$sortcapy_now      = time();
	$sortcapy_decision = 0;
	$sortcapy_count    = 0;

	// Decisions: Jev 1.13 from 30 to 16 days ago, Jev 1.14 since 14 days.
	for ( $sortcapy_day = 30; $sortcapy_day >= 1; $sortcapy_day-- ) {
		if ( 15 === $sortcapy_day ) {
			continue;
		}
		$sortcapy_new   = $sortcapy_day < 15;
		$sortcapy_model = $sortcapy_new ? 'typesafe/jev-1.14-20261014' : 'typesafe/jev-1.13-20260815';
		$sortcapy_rows  = array(
			array( 'spam', 0.90, 'auto', 380 ),
			array( 'spam', 0.70, 'suggested', 520 ),
			array( 'ham', 0.95, 'auto', 290 ),
		);
		if ( $sortcapy_new ) {
			$sortcapy_rows[] = array( 'ham', 0.93, 'auto', 240 );
		}
		foreach ( $sortcapy_rows as $sortcapy_i => $sortcapy_row ) {
			$wpdb->insert(
				$wpdb->prefix . 'sortcapy_decisions',
				array(
					'source'         => 'comments',
					'object_type'    => 'comment',
					'object_id'      => 900000 + $sortcapy_day * 10 + $sortcapy_i,
					'context'        => 'realtime',
					'prompt_version' => SORTCAPY_QUALITY_VERSION,
					'label'          => $sortcapy_row[0],
					'confidence'     => $sortcapy_row[1],
					'provider'       => 'openrouter',
					'model'          => $sortcapy_model,
					'cost_nanos'     => $sortcapy_new ? 12000 : 15000,
					'latency_ms'     => $sortcapy_new ? $sortcapy_row[3] - 60 : $sortcapy_row[3],
					'status'         => $sortcapy_row[2],
					'created_at'     => gmdate( 'Y-m-d H:i:s', $sortcapy_now - $sortcapy_day * DAY_IN_SECONDS + $sortcapy_i * 60 ),
				)
			);
			++$sortcapy_count;
		}
	}//end for

	// Human feedback, one row per (fake) decision, over the last ten days.
	$sortcapy_feedback = array(
		array( 'spam', 0.90, true, 20 ),
		array( 'spam', 0.70, true, 15 ),
		array( 'spam', 0.65, false, 5 ),
		array( 'ham', 0.92, true, 25 ),
		array( 'ham', 0.80, false, 5 ),
	);
	$sortcapy_rows     = 0;
	foreach ( $sortcapy_feedback as $sortcapy_group ) {
		for ( $sortcapy_i = 0; $sortcapy_i < $sortcapy_group[3]; $sortcapy_i++ ) {
			$wpdb->insert(
				$wpdb->prefix . 'sortcapy_feedback',
				array(
					'decision_id'    => 800000 + ( ++$sortcapy_decision ),
					'source'         => 'comments',
					'model'          => 'typesafe/jev-1.14-20261014',
					'prompt_version' => SORTCAPY_QUALITY_VERSION,
					'predicted'      => $sortcapy_group[0],
					'label'          => $sortcapy_group[2] ? $sortcapy_group[0] : ( 'spam' === $sortcapy_group[0] ? 'ham' : 'spam' ),
					'confidence'     => $sortcapy_group[1],
					'is_correct'     => $sortcapy_group[2] ? 1 : 0,
					'feedback_type'  => $sortcapy_group[2] ? 'confirmed' : 'corrected',
					'created_at'     => gmdate( 'Y-m-d H:i:s', $sortcapy_now - ( 1 + $sortcapy_rows % 10 ) * DAY_IN_SECONDS ),
				)
			);
			++$sortcapy_rows;
		}
	}

	// The owner picked Jev 1.14 fifteen days ago.
	update_option(
		'sortcapy_model_history',
		array(
			array(
				'at'       => null,
				'provider' => 'openrouter',
				'model'    => 'typesafe/jev-1.13',
				'user_id'  => 0,
			),
			array(
				'at'       => gmdate( 'Y-m-d H:i:s', $sortcapy_now - 15 * DAY_IN_SECONDS ),
				'provider' => 'openrouter',
				'model'    => 'typesafe/jev-1.14',
				'user_id'  => 1,
			),
		),
		false
	);

	// The finished days go to the daily statistics, as the nightly run does.
	WP_CLI::runcommand( 'sortcapy stats rebuild', array( 'return' => true ) );

	echo wp_json_encode(
		array(
			'decisions' => $sortcapy_count,
			'feedback'  => $sortcapy_rows,
		)
	);
} elseif ( 'teardown' === $sortcapy_task ) {
	sortcapy_quality_clean();
	echo wp_json_encode( array( 'ok' => true ) );
}//end if
