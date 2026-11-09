<?php
/**
 * Calibration: suggestion, preview, per-category thresholds.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Capabilities;
use SortCapy\Db\Schema;
use SortCapy\Sources\Registry;
use SortCapy\Stats\Calibration;
use SortCapy\Tests\Integration\Support\FakeHttp;
use SortCapy\Tests\Integration\Support\SourceTestCase;
use WP_REST_Request;

require_once __DIR__ . '/Support/SourceTestCase.php';

// phpcs:disable WordPress.DB -- Test fixtures in the plugin's own tables.

/**
 * Checked answers of the Comments source, written by hand:
 *
 * - spam: 20 at 0.90 right, 15 at 0.70 right, 5 at 0.65 wrong. From 0.70 up,
 *   35 of 35 are right: spam may act alone from 0.70 (now 0.85, a drop of 0.15).
 * - ham: 25 at 0.92 right, 5 at 0.80 wrong. Never 95 % on 30 answers.
 * - Whole source: from 0.85 up, 45 of 45 right; below, never 95 %. Between
 *   the review threshold and 0.85 there are only 25 answers: no suggestion.
 *
 * @covers \SortCapy\Stats\Calibration
 * @covers \SortCapy\Rest\QualityController
 */
final class CalibrationTest extends SourceTestCase {

	private int $next_decision = 5000;

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Schema::decisions_table() );
		$wpdb->query( 'DELETE FROM ' . Schema::feedback_table() );
		get_role( 'administrator' )->add_cap( Capabilities::MANAGE );
		get_role( 'administrator' )->add_cap( Capabilities::REVIEW );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->enable( 'comments' );

		$this->insert_feedback( 'spam', 0.90, true, 20 );
		$this->insert_feedback( 'spam', 0.70, true, 15 );
		$this->insert_feedback( 'spam', 0.65, false, 5 );
		$this->insert_feedback( 'ham', 0.92, true, 25 );
		$this->insert_feedback( 'ham', 0.80, false, 5 );

		// Decisions the thresholds act on.
		$this->insert_decisions( 'spam', 0.70, 10 );
		$this->insert_decisions( 'spam', 0.90, 10 );
		$this->insert_decisions( 'ham', 0.95, 5 );
	}

	public function test_the_suggestion_follows_the_rule(): void {
		$report = $this->report();

		$this->assertSame( 70, $report['feedback'] );
		$this->assertSame( 0.85, $report['suggestion']['auto_threshold']['threshold'] );
		$this->assertSame( 45, $report['suggestion']['auto_threshold']['basis'] );
		$this->assertNull( $report['suggestion']['review_floor']['threshold'] );
		$this->assertSame( 'not_enough', $report['suggestion']['review_floor']['reason'] );
		$this->assertSame( 5, $report['suggestion']['review_floor']['missing'] );

		$categories = array_column( $report['categories'], null, 'id' );
		$this->assertSame( 0.7, $categories['spam']['suggestion']['threshold'] );
		$this->assertSame( 35, $categories['spam']['suggestion']['basis'] );
		$this->assertNull( $categories['ham']['suggestion']['threshold'] );
		$this->assertSame( 'not_precise', $categories['ham']['suggestion']['reason'] );

		$this->assertSame(
			array(
				'auto_threshold'      => 0.85,
				'review_floor'        => 0.6,
				'category_thresholds' => array( 'spam' => 0.7 ),
			),
			$report['proposed']
		);
		$this->assertTrue( $report['changed'] );

		// Ten bands, 1.0 in the last one.
		$this->assertCount( 10, $report['bands'] );
		$this->assertSame( 45, $report['bands'][9]['feedback'], '20 spam at 0.90 and 25 ham at 0.92.' );
		$this->assertSame( 1.0, $report['bands'][9]['accuracy'] );
		$this->assertSame( 1.0, $report['bands'][7]['accuracy'], '15 right spam at 0.70.' );
		$this->assertSame( 0.0, $report['bands'][6]['accuracy'], '5 wrong spam at 0.65.' );
		$this->assertNull( $report['bands'][2]['accuracy'], 'Nothing checked there.' );
	}

	public function test_the_preview_shows_what_changes_and_warns_of_a_big_drop(): void {
		$preview = $this->container_get( Calibration::class )->preview(
			$this->source(),
			array( 'category_thresholds' => array( 'spam' => 0.7 ) ),
			90,
			time()
		);

		$this->assertSame( 15, $preview['current']['auto'] );
		$this->assertSame( 10, $preview['current']['suggested'] );
		$this->assertSame( 25, $preview['proposed']['auto'] );
		$this->assertSame( 0, $preview['proposed']['suggested'] );
		$this->assertSame( 45, $preview['current']['checked_auto'] );
		$this->assertSame( 60, $preview['proposed']['checked_auto'] );
		$this->assertSame( 0, $preview['proposed']['wrong_auto'] );

		$this->assertCount( 1, $preview['changes'] );
		$this->assertSame( 'category_threshold', $preview['changes'][0]['setting'] );
		$this->assertSame( 'spam', $preview['changes'][0]['category'] );
		$this->assertTrue( $preview['changes'][0]['big_drop'], '0.85 to 0.70 lowers by more than 0.10.' );

		$small = $this->container_get( Calibration::class )->preview( $this->source(), array( 'category_thresholds' => array( 'spam' => 0.75 ) ), 90, time() );
		$this->assertFalse( $small['changes'][0]['big_drop'], 'A drop of exactly 0.10 is not flagged.' );
	}

	public function test_applying_the_suggestion_changes_the_next_decisions(): void {
		$report  = $this->report();
		$request = new WP_REST_Request( 'POST', '/sortcapy/v1/sources/comments' );
		$request->set_body_params( $report['proposed'] );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertEquals( (object) array( 'spam' => 0.7 ), $response->get_data()['settings']['category_thresholds'] );
		$this->assertFalse( $this->report()['changed'], 'Applied: nothing left to change.' );

		// A spam answer at 0.72 now acts alone; a legitimate one at 0.72 is still a suggestion.
		wp_set_current_user( 0 );
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.72 ) );
		$spam = $this->post_comment( 'Buy cheap watches now' );
		$this->assertSame( 'auto', $this->latest_status( $spam ) );
		$this->http->respond( 200, FakeHttp::choice_body( 'ham', 0.72 ) );
		$ham = $this->post_comment( 'Nice recipe, thanks' );
		$this->assertSame( 'suggested', $this->latest_status( $ham ) );
	}

	public function test_invalid_thresholds_are_refused(): void {
		$request = new WP_REST_Request( 'POST', '/sortcapy/v1/calibration/comments/preview' );
		$request->set_body_params(
			array(
				'review_floor'        => 0.8,
				'category_thresholds' => array( 'spam' => 0.7 ),
			)
		);
		$response = rest_do_request( $request );
		$this->assertSame( 400, $response->get_status() );

		$request = new WP_REST_Request( 'POST', '/sortcapy/v1/sources/comments' );
		$request->set_body_params( array( 'category_thresholds' => array( 'Not a slug' => 0.7 ) ) );
		$this->assertSame( 400, rest_do_request( $request )->get_status() );
	}

	public function test_reviewers_see_the_calibration(): void {
		$response = rest_do_request( new WP_REST_Request( 'GET', '/sortcapy/v1/calibration' ) );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'comments', $data['calibration']['source'] );
		$this->assertContains( 'comments', array_column( $data['sources'], 'id' ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, rest_do_request( new WP_REST_Request( 'GET', '/sortcapy/v1/calibration' ) )->get_status() );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function report(): array {
		return $this->container_get( Calibration::class )->report( $this->source(), 90, time() );
	}

	private function source(): \SortCapy\Sources\Source {
		$source = $this->container_get( Registry::class )->get( 'comments' );
		$this->assertNotNull( $source );
		return $source;
	}

	private function latest_status( int $comment_id ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM ' . Schema::decisions_table() . " WHERE object_type = 'comment' AND object_id = %d ORDER BY id DESC LIMIT 1", $comment_id ) );
	}

	private function insert_feedback( string $predicted, float $confidence, bool $right, int $count ): void {
		global $wpdb;
		for ( $i = 0; $i < $count; $i++ ) {
			$wpdb->insert(
				Schema::feedback_table(),
				array(
					'decision_id'    => ++$this->next_decision,
					'source'         => 'comments',
					'model'          => 'typesafe/jev-1.14-20261014',
					'prompt_version' => 'pv-a',
					'predicted'      => $predicted,
					'label'          => $right ? $predicted : ( 'spam' === $predicted ? 'ham' : 'spam' ),
					'confidence'     => $confidence,
					'is_correct'     => $right ? 1 : 0,
					'feedback_type'  => $right ? 'confirmed' : 'corrected',
					'created_at'     => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
				)
			);
		}
	}

	private function insert_decisions( string $label, float $confidence, int $count ): void {
		global $wpdb;
		for ( $i = 0; $i < $count; $i++ ) {
			$wpdb->insert(
				Schema::decisions_table(),
				array(
					'source'         => 'comments',
					'object_type'    => 'comment',
					'object_id'      => 900000 + $i,
					'context'        => 'realtime',
					'prompt_version' => 'pv-a',
					'label'          => $label,
					'confidence'     => $confidence,
					'provider'       => 'openrouter',
					'model'          => 'typesafe/jev-1.14-20261014',
					'status'         => 'auto',
					'created_at'     => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
				)
			);
		}
	}
}
