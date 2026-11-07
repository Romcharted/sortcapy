<?php
/**
 * Retention periods and the daily purge.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Pipeline\Scheduler;
use SortCapy\Plugin;
use SortCapy\Privacy\Purge;
use SortCapy\Settings\Settings;
use Yoast\WPTestUtils\WPIntegration\TestCase;

// phpcs:disable WordPress.DB -- Test fixtures in the plugin's own tables.

/**
 * @coversNothing
 */
final class RetentionPurgeTest extends TestCase {

	public function set_up(): void {
		parent::set_up();
		Plugin::instance()->container()->reset_all_resolved();
		delete_option( Settings::OPTION );
	}

	public function tear_down(): void {
		Plugin::instance()->container()->reset_all_resolved();
		parent::tear_down();
	}

	public function test_the_purge_follows_the_default_periods(): void {
		$fresh      = $this->decision( 2 );
		$old_answer = $this->decision( 20 );
		$old        = $this->decision( 100 );
		$waiting    = $this->decision( 100, 'pending_review' );
		$reviewed   = $this->decision( 100, 'pending_review', true );
		$feedback   = $this->feedback( 400 );
		$done_job   = $this->job( 'done', 100 );
		$paused_job = $this->job( 'paused', 100 );

		$counts = $this->purge()->purge_once( Purge::BATCH );

		$this->assertSame( 4, $counts['answers'], 'Raw answers older than 15 days are emptied.' );
		$this->assertSame( 2, $counts['decisions'] );
		$this->assertSame( 1, $counts['jobs'] );
		$this->assertSame( 0, $counts['feedback'] );
		$this->assertNotNull( $this->answers( $fresh ) );
		$this->assertNull( $this->answers( $old_answer ) );
		$this->assertTrue( $this->exists( $old_answer ), 'A 20-day-old decision is kept (90 days).' );
		$this->assertFalse( $this->exists( $old ) );
		$this->assertFalse( $this->exists( $reviewed ), 'A reviewed decision follows the period.' );
		$this->assertTrue( $this->exists( $waiting ), 'A decision still waiting for a review is kept.' );
		$this->assertTrue( $this->row_exists( 'sortcapy_feedback', $feedback ), 'Feedback is kept without limit by default.' );
		$this->assertFalse( $this->row_exists( 'sortcapy_jobs', $done_job ) );
		$this->assertTrue( $this->row_exists( 'sortcapy_jobs', $paused_job ), 'A paused job is never purged.' );
		$this->assertFalse( $counts['more'] );
	}

	public function test_custom_periods_and_feedback_limit(): void {
		$this->settings()->update_data(
			array(
				'raw_days'      => 1,
				'decision_days' => 10,
				'feedback_days' => 30,
			)
		);
		$young    = $this->decision( 5 );
		$old      = $this->decision( 11 );
		$feedback = $this->feedback( 31 );
		$recent   = $this->feedback( 5 );

		$this->purge()->purge_once( Purge::BATCH );

		$this->assertNull( $this->answers( $young ) );
		$this->assertTrue( $this->exists( $young ) );
		$this->assertFalse( $this->exists( $old ) );
		$this->assertFalse( $this->row_exists( 'sortcapy_feedback', $feedback ) );
		$this->assertTrue( $this->row_exists( 'sortcapy_feedback', $recent ) );
	}

	public function test_a_full_batch_asks_for_another_run(): void {
		$this->decision( 100 );
		$this->decision( 100 );
		$counts = $this->purge()->purge_once( 1 );
		$this->assertTrue( $counts['more'] );
		$this->purge()->purge_once( 1 );
		$this->assertSame( 0, $this->purge()->purge_once( 1 )['decisions'] );
	}

	public function test_retention_input_is_validated(): void {
		$this->expectException( \InvalidArgumentException::class );
		$this->settings()->update_data( array( 'decision_days' => 0 ) );
	}

	public function test_the_daily_action_is_scheduled_and_removed_on_deactivation(): void {
		if ( ! Scheduler::action_scheduler_ready() ) {
			$this->markTestSkipped( 'Action Scheduler is not ready.' );
		}
		as_unschedule_all_actions( Purge::HOOK );
		$this->purge()->ensure_scheduled();
		$this->assertTrue( as_has_scheduled_action( Purge::HOOK, array(), Plugin::ACTION_GROUP ) );
		$this->purge()->ensure_scheduled();
		$this->assertCount(
			1,
			as_get_scheduled_actions(
				array(
					'hook'   => Purge::HOOK,
					'status' => \ActionScheduler_Store::STATUS_PENDING,
				),
				'ids'
			)
		);

		Plugin::instance()->deactivate();
		$this->assertFalse( as_has_scheduled_action( Purge::HOOK ) );
	}

	private function purge(): Purge {
		return Plugin::instance()->container()->get( Purge::class );
	}

	private function settings(): Settings {
		return Plugin::instance()->container()->get( Settings::class );
	}

	private function decision( int $days_ago, string $status = 'auto', bool $reviewed = false ): int {
		global $wpdb;
		$date = gmdate( 'Y-m-d H:i:s', time() - $days_ago * DAY_IN_SECONDS );
		$wpdb->insert(
			$wpdb->prefix . 'sortcapy_decisions',
			array(
				'source'         => 'comments',
				'object_type'    => 'comment',
				'object_id'      => 1,
				'prompt_version' => 'test',
				'answers'        => '{"category":{}}',
				'label'          => 'spam',
				'confidence'     => 0.9,
				'provider'       => 'openrouter',
				'model'          => 'typesafe/jev-1.14',
				'status'         => $status,
				'created_at'     => $date,
				'reviewed_at'    => $reviewed ? $date : null,
			)
		);
		return (int) $wpdb->insert_id;
	}

	private function feedback( int $days_ago ): int {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'sortcapy_feedback',
			array(
				'decision_id'    => 1,
				'source'         => 'comments',
				'model'          => 'typesafe/jev-1.14',
				'prompt_version' => 'test',
				'label'          => 'spam',
				'is_correct'     => 1,
				'feedback_type'  => 'confirmed',
				'created_at'     => gmdate( 'Y-m-d H:i:s', time() - $days_ago * DAY_IN_SECONDS ),
			)
		);
		return (int) $wpdb->insert_id;
	}

	private function job( string $status, int $days_ago ): int {
		global $wpdb;
		$date = gmdate( 'Y-m-d H:i:s', time() - $days_ago * DAY_IN_SECONDS );
		$wpdb->insert(
			$wpdb->prefix . 'sortcapy_jobs',
			array(
				'source'     => 'posts',
				'status'     => $status,
				'created_at' => $date,
				'updated_at' => $date,
			)
		);
		return (int) $wpdb->insert_id;
	}

	private function answers( int $id ): ?string {
		global $wpdb;
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT answers FROM {$wpdb->prefix}sortcapy_decisions WHERE id = %d", $id ) );
		return null === $value ? null : (string) $value;
	}

	private function exists( int $id ): bool {
		return $this->row_exists( 'sortcapy_decisions', $id );
	}

	private function row_exists( string $table, int $id ): bool {
		global $wpdb;
		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}{$table} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test helper, plugin table.
	}
}
