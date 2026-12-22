<?php
/**
 * Model history, comparison and version drift.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Admin\SiteHealth;
use SortCapy\Capabilities;
use SortCapy\Db\Schema;
use SortCapy\Jev\ProviderId;
use SortCapy\Privacy\Eraser;
use SortCapy\Settings\Settings;
use SortCapy\Stats\DailyRollup;
use SortCapy\Stats\ModelComparison;
use SortCapy\Stats\ModelHistory;
use SortCapy\Tests\Integration\Support\SourceTestCase;
use WP_REST_Request;

require_once __DIR__ . '/Support/SourceTestCase.php';

// phpcs:disable WordPress.DB -- Test fixtures in the plugin's own tables.

/**
 * Jev 1.14 answered until the owner picked Jev 1.13 ten days ago.
 *
 * @covers \SortCapy\Stats\ModelHistory
 * @covers \SortCapy\Stats\ModelComparison
 */
final class ModelVersionsTest extends SourceTestCase {

	private const OLD = 'typesafe/jev-1.14-20261014';

	private const NEW = 'typesafe/jev-1.13-20260901';

	private int $owner;

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Schema::decisions_table() );
		$wpdb->query( 'DELETE FROM ' . Schema::feedback_table() );
		$wpdb->query( 'DELETE FROM ' . Schema::stats_daily_table() );
		delete_option( ModelHistory::OPTION );
		delete_option( DailyRollup::OPTION );
		update_option( 'timezone_string', 'UTC' );

		get_role( 'administrator' )->add_cap( Capabilities::REVIEW );
		$this->owner = self::factory()->user->create(
			array(
				'role'       => 'administrator',
				'user_email' => 'owner@example.org',
			)
		);
		wp_set_current_user( $this->owner );

		$now = (int) $this->clock->time;
		for ( $day = 20; $day >= 11; $day-- ) {
			$this->decision( self::OLD, $now - $day * DAY_IN_SECONDS, 'auto', 400, 12000 );
			$this->decision( self::OLD, $now - $day * DAY_IN_SECONDS + 60, 'suggested', 500, 12000 );
		}

		// Jev 1.14 was selected; the owner switches to Jev 1.13, ten days ago.
		$this->container_get( ModelHistory::class )->without_recording(
			fn () => $this->container_get( Settings::class )->update( ProviderId::OpenRouter, 'typesafe/jev-1.14' )
		);
		$this->clock->time = (float) ( $now - 10 * DAY_IN_SECONDS );
		$this->container_get( Settings::class )->update( ProviderId::OpenRouter, 'typesafe/jev-1.13' );
		$this->clock->time = (float) $now;

		for ( $day = 9; $day >= 1; $day-- ) {
			$this->decision( self::NEW, $now - $day * DAY_IN_SECONDS, 'auto', 200, 8000 );
		}
	}

	public function test_the_change_is_noted_with_who_made_it(): void {
		$entries = $this->container_get( ModelHistory::class )->entries();
		$this->assertCount( 2, $entries );
		$this->assertNull( $entries[0]['at'], 'The replaced selection, with an unknown start.' );
		$this->assertSame( 'typesafe/jev-1.14', $entries[0]['model'] );
		$this->assertSame( 'typesafe/jev-1.13', $entries[1]['model'] );
		$this->assertSame( $this->owner, $entries[1]['user_id'] );

		// Saving other settings adds nothing.
		$this->container_get( Settings::class )->update( ProviderId::OpenRouter, 'typesafe/jev-1.13' );
		$this->assertCount( 2, $this->container_get( ModelHistory::class )->entries() );
	}

	public function test_versions_are_compared_before_and_after_the_change(): void {
		$report = $this->container_get( ModelComparison::class )->report( null, 30, (int) $this->clock->time );

		$models = array_column( $report['models'], null, 'model' );
		$this->assertSame( 20, $models[ self::OLD ]['decisions'] );
		$this->assertSame( 0.5, $models[ self::OLD ]['auto_share'] );
		$this->assertSame( 12000000, $models[ self::OLD ]['cost_per_1000_nanos'] );
		$this->assertSame( 9, $models[ self::NEW ]['decisions'] );
		$this->assertSame( 1.0, $models[ self::NEW ]['auto_share'] );
		$this->assertSame( 8000000, $models[ self::NEW ]['cost_per_1000_nanos'] );
		$this->assertLessThan( $models[ self::OLD ]['latency_p50'], $models[ self::NEW ]['latency_p50'] );

		$this->assertCount( 1, $report['changes'] );
		$change = $report['changes'][0];
		$this->assertSame( 'typesafe/jev-1.14', $change['previous_model'] );
		$this->assertSame( array( self::OLD ), $change['before']['models'] );
		$this->assertSame( array( self::NEW ), $change['after']['models'] );
		$this->assertSame( 20, $change['before']['decisions'] );
		$this->assertSame( 9, $change['after']['decisions'] );
		$this->assertArrayNotHasKey( 'user_id', $change );

		$this->assertFalse( $report['drift']['detected'] );
	}

	public function test_a_new_served_version_is_detected(): void {
		$this->decision( 'typesafe/jev-1.13-20261201', (int) $this->clock->time - 3600, 'auto', 200, 8000 );

		$report = $this->container_get( ModelComparison::class )->report( null, 30, (int) $this->clock->time );
		$this->assertTrue( $report['drift']['detected'] );
		$this->assertSame( 'typesafe/jev-1.13-20261201', $report['drift']['versions'][1]['model'] );

		$test = $this->container_get( SiteHealth::class )->model_version_test();
		$this->assertSame( 'recommended', $test['status'] );
	}

	public function test_a_switch_to_gemini_decision_is_compared_like_any_other_model(): void {
		$now = (int) $this->clock->time;
		// Three days ago, the owner picks Gemini Decision 1 (ZDR off, as required).
		$this->clock->time = (float) ( $now - 3 * DAY_IN_SECONDS );
		$this->container_get( Settings::class )->update( ProviderId::OpenRouter, 'google/gemini-decision-1', array( 'openrouter_zdr' => false ) );
		$this->clock->time = (float) $now;
		// From then on, only Gemini answers.
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at >= %s', Schema::decisions_table(), gmdate( 'Y-m-d H:i:s', $now - 3 * DAY_IN_SECONDS ) ) );
		for ( $day = 2; $day >= 1; $day-- ) {
			$this->decision( 'google/gemini-decision-1-20261111', $now - $day * DAY_IN_SECONDS, 'auto', 300, 31000 );
		}

		$report = $this->container_get( ModelComparison::class )->report( null, 30, $now );

		$models = array_column( $report['models'], null, 'model' );
		$this->assertSame( array( self::OLD, self::NEW, 'google/gemini-decision-1-20261111' ), array_keys( $models ) );
		$this->assertSame( 2, $models['google/gemini-decision-1-20261111']['decisions'] );
		$this->assertSame( 31000000, $models['google/gemini-decision-1-20261111']['cost_per_1000_nanos'] );
		$change = end( $report['changes'] );
		$this->assertSame( 'typesafe/jev-1.13', $change['previous_model'] );
		$this->assertSame( 'google/gemini-decision-1', $change['model'] );
		$this->assertContains( 'google/gemini-decision-1-20261111', $change['after']['models'] );
		$this->assertFalse( $report['drift']['detected'], 'A change of model is not a drift.' );
	}

	public function test_the_rest_route_never_shows_who_changed_the_model(): void {
		$response = rest_do_request( new WP_REST_Request( 'GET', '/sortcapy/v1/model-versions' ) );
		$this->assertSame( 200, $response->get_status() );
		$json = (string) wp_json_encode( $response->get_data(), JSON_UNESCAPED_SLASHES );
		$this->assertStringNotContainsString( 'user_id', $json );
		$this->assertStringContainsString( 'typesafe/jev-1.13', $json );
	}

	public function test_the_eraser_removes_the_person_from_the_history(): void {
		$this->container_get( Eraser::class )->erase( 'owner@example.org' );
		foreach ( $this->container_get( ModelHistory::class )->entries() as $entry ) {
			$this->assertSame( 0, $entry['user_id'] );
		}
	}

	private function decision( string $model, int $time, string $status, int $latency, int $cost ): void {
		global $wpdb;
		$wpdb->insert(
			Schema::decisions_table(),
			array(
				'source'         => 'comments',
				'object_type'    => 'comment',
				'object_id'      => wp_rand( 1, 100000 ),
				'context'        => 'realtime',
				'prompt_version' => 'pv-a',
				'label'          => 'ham',
				'confidence'     => 0.9,
				'provider'       => 'openrouter',
				'model'          => $model,
				'cost_nanos'     => $cost,
				'latency_ms'     => $latency,
				'status'         => $status,
				'created_at'     => gmdate( 'Y-m-d H:i:s', $time ),
			)
		);
	}
}
