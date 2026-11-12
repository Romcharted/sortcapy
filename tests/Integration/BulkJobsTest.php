<?php
/**
 * Bulk jobs: a full job, interruptions, rate limits, pause, cancel, errors.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Db\DecisionRepository;
use SortCapy\Db\JobRepository;
use SortCapy\Jobs\BulkJobs;
use SortCapy\Jobs\BulkRunner;
use SortCapy\Jobs\BulkScheduler;
use SortCapy\Jobs\Job;
use SortCapy\Sources\BulkSelection;
use SortCapy\Sources\Source;
use SortCapy\Tests\Integration\Support\FakeHttp;
use SortCapy\Tests\Integration\Support\SourceTestCase;
use WP_Error;

require_once __DIR__ . '/Support/SourceTestCase.php';

final class BulkJobsTest extends SourceTestCase {

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), BulkScheduler::GROUP );
		}
		parent::tear_down();
	}

	/**
	 * A choice answer with its usage.
	 *
	 * @return array<string, mixed>
	 */
	private static function answer( string $choice, float $confidence, int $tokens = 310, ?float $cost = 0.00001302 ): array {
		$usage = array(
			'input_tokens'  => $tokens,
			'output_tokens' => 24,
		);
		if ( null !== $cost ) {
			$usage['cost'] = $cost;
		}
		return FakeHttp::response(
			200,
			(string) wp_json_encode(
				array(
					'id'      => 'gen-bulk-test',
					'model'   => 'typesafe/jev-1.14-20261014',
					'answers' => array(
						'category' => array(
							'type'          => 'choice',
							'choice'        => $choice,
							'confidence'    => $confidence,
							'probabilities' => array( $choice => $confidence ),
						),
					),
					'usage'   => $usage,
				)
			)
		);
	}

	private function bulk(): BulkJobs {
		return $this->container_get( BulkJobs::class );
	}

	private function source( string $id ): Source {
		$source = $this->bulk()->source( $id );
		$this->assertNotNull( $source, "{$id} can be classified in bulk." );
		return $source;
	}

	/**
	 * @param array<string, mixed> $selection Selection input.
	 */
	private function start( string $source_id, array $selection = array() ): Job {
		$source = $this->source( $source_id );
		$job    = $this->bulk()->start( $source, BulkSelection::from_array( $selection, $source->bulk_statuses() ), null, get_current_user_id() );
		$this->assertInstanceOf( Job::class, $job );
		return $job;
	}

	private function job( int $id ): Job {
		$job = $this->container_get( JobRepository::class )->get( $id );
		$this->assertNotNull( $job );
		return $job;
	}

	private function run_once( int $id ): Job {
		$job = $this->container_get( BulkRunner::class )->run( $id, BulkRunner::SCHEDULER_BUDGET );
		$this->assertNotNull( $job );
		return $job;
	}

	private function run_to_end( int $id, int $max = 40 ): Job {
		$job = $this->job( $id );
		for ( $i = 0; $i < $max && Job::RUNNING === $job->status; ++$i ) {
			$job = $this->run_once( $id );
		}
		return $job;
	}

	/**
	 * @return list<int>
	 */
	private function pending_comments( int $count, string $content = 'Thanks, this helped me fix my bike.' ): array {
		$ids = array();
		for ( $i = 0; $i < $count; ++$i ) {
			$ids[] = self::factory()->comment->create(
				array(
					'comment_post_ID'  => $this->post_id,
					'comment_approved' => '0',
					'comment_content'  => $content . ' #' . $i,
				)
			);
		}
		return $ids;
	}

	public function test_a_job_classifies_200_comments_once_each(): void {
		$ids = $this->pending_comments( 200 );
		$this->http->respond_with( fn () => self::answer( 'ham', 0.95 ) );

		$job = $this->start( 'comments' );
		$this->assertSame( 200, $job->total );
		$this->assertTrue( as_has_scheduled_action( BulkScheduler::HOOK, array( $job->id ), BulkScheduler::GROUP ), 'Starting queues the first batch.' );

		$job = $this->run_to_end( $job->id );

		$this->assertSame( Job::DONE, $job->status );
		$this->assertSame( array( 200, 0, 0 ), array( $job->processed, $job->skipped, $job->failed ) );
		$this->assertCount( 200, $this->http->requests );
		$counts = $this->container_get( DecisionRepository::class )->count_by_object_for_job( $job->id );
		$this->assertSame( $ids, array_keys( $counts ) );
		$this->assertSame( array( 1 ), array_values( array_unique( $counts ) ), 'One decision per comment.' );
		$this->assertSame( 200 * 310, $job->spent_tokens );
		$this->assertSame( 200 * 13020, $job->spent_nanos );
		$this->assertSame( 'ham', $this->mirror( $ids[0] )['label'] );
		$this->assertSame( 'bulk', $this->decisions( $ids[0] )[0]['context'] );
		$this->assertNotNull( $job->finished_at );
	}

	public function test_an_interrupted_job_resumes_without_paying_twice(): void {
		global $wpdb;
		$ids = $this->pending_comments( 10 );
		$this->http->respond_with( fn () => self::answer( 'ham', 0.95 ) );
		// Approved comments and classified ones included (the job approves
		// them), so that only the job's own check, one decision per object
		// and job, prevents a second request.
		$job  = $this->start(
			'comments',
			array(
				'status'       => 'all',
				'unclassified' => false,
			)
		);
		$repo = $this->container_get( JobRepository::class );

		// A locked job (another runner is working on it) is left alone.
		$this->assertNotNull( $repo->lock( $job->id, time(), time() + 100 ) );
		$this->run_once( $job->id );
		$this->assertCount( 0, $this->http->requests );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test fixture: the lock expires.
		$wpdb->update( $wpdb->prefix . 'sortcapy_jobs', array( 'locked_until' => 0 ), array( 'id' => $job->id ) );

		$repo->set_batch_size( $job->id, 4 );
		$this->run_once( $job->id );
		$this->assertSame( 4, $this->job( $job->id )->processed );

		// The process died after storing decisions but before the cursor moved.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test fixture: rewinds the cursor.
		$wpdb->update( $wpdb->prefix . 'sortcapy_jobs', array( 'last_id' => 0 ), array( 'id' => $job->id ) );

		$job = $this->run_to_end( $job->id );

		$this->assertSame( Job::DONE, $job->status );
		$this->assertCount( 10, $this->http->requests, 'No object is sent twice.' );
		$this->assertSame( 10, $job->processed );
		$this->assertSame( 4, $job->skipped );
		$counts = $this->container_get( DecisionRepository::class )->count_by_object_for_job( $job->id );
		$this->assertSame( $ids, array_keys( $counts ) );
		$this->assertSame( array( 1 ), array_values( array_unique( $counts ) ) );
	}

	public function test_a_rate_limit_waits_then_resumes(): void {
		$this->pending_comments( 6 );
		$this->http->respond( 200, (string) self::answer( 'ham', 0.95 )['body'] );
		$this->http->respond( 200, (string) self::answer( 'ham', 0.95 )['body'] );
		$this->http->respond( 429, '{"error":{"message":"Too many requests"}}', array( 'retry-after' => '30' ) );
		$this->http->respond_with( fn () => self::answer( 'ham', 0.95 ) );
		$job = $this->start( 'comments' );

		$job = $this->run_once( $job->id );
		$this->assertSame( Job::RUNNING, $job->status );
		$this->assertSame( 2, $job->processed );
		$this->assertSame( 'rate_limited', $job->last_error );
		$this->assertSame( (int) $this->clock->now() + 30, $job->next_allowed_at );
		$this->assertSame( BulkRunner::BATCH_SIZE / 2, $job->batch_size, 'The batch is halved.' );
		$this->assertCount( 3, $this->http->requests );

		// Not due yet: nothing is sent.
		$this->run_once( $job->id );
		$this->assertCount( 3, $this->http->requests );
		$this->container_get( BulkScheduler::class )->follow( $this->job( $job->id ) );
		$next = as_next_scheduled_action( BulkScheduler::HOOK, array( $job->id ), BulkScheduler::GROUP );
		$this->assertSame( $job->next_allowed_at, $next, 'The next batch is scheduled when the wait ends.' );

		$this->clock->time += 31;
		$job                = $this->run_to_end( $job->id );

		$this->assertSame( Job::DONE, $job->status );
		$this->assertSame( 6, $job->processed );
		$this->assertCount( 7, $this->http->requests, 'The rate-limited comment is sent again; the others once.' );
	}

	public function test_pause_resume_and_cancel(): void {
		$this->pending_comments( 5 );
		$this->http->respond_with( fn () => self::answer( 'ham', 0.95 ) );
		$job  = $this->start( 'comments' );
		$bulk = $this->bulk();

		$paused = $bulk->pause( $job->id );
		$this->assertInstanceOf( Job::class, $paused );
		$this->assertSame( Job::PAUSED, $paused->status );
		$this->assertFalse( as_has_scheduled_action( BulkScheduler::HOOK, array( $job->id ), BulkScheduler::GROUP ) );
		$this->run_once( $job->id );
		$this->assertCount( 0, $this->http->requests, 'A paused job sends nothing.' );
		$this->assertInstanceOf( WP_Error::class, $bulk->pause( $job->id ) );

		$other = $bulk->start( $this->source( 'comments' ), new BulkSelection( 'pending' ), null, 1 );
		$this->assertInstanceOf( WP_Error::class, $other, 'One active job per source.' );
		$this->assertSame( 'sortcapy_job_active', $other->get_error_code() );

		$resumed = $bulk->resume( $job->id );
		$this->assertInstanceOf( Job::class, $resumed );
		$this->assertSame( Job::RUNNING, $resumed->status );
		$this->assertTrue( as_has_scheduled_action( BulkScheduler::HOOK, array( $job->id ), BulkScheduler::GROUP ) );
		$this->assertSame( Job::DONE, $this->run_to_end( $job->id )->status );

		$this->pending_comments( 3, 'Another one' );
		$second    = $this->start( 'comments' );
		$cancelled = $bulk->cancel( $second->id );
		$this->assertInstanceOf( Job::class, $cancelled );
		$this->assertSame( Job::CANCELLED, $cancelled->status );
		$this->assertFalse( as_has_scheduled_action( BulkScheduler::HOOK, array( $second->id ), BulkScheduler::GROUP ) );
		$this->assertInstanceOf( WP_Error::class, $bulk->resume( $second->id ), 'A cancelled job stays cancelled.' );
		$this->run_once( $second->id );
		$this->assertCount( 5, $this->http->requests );
	}

	public function test_a_refused_key_stops_the_job_cleanly_and_it_can_be_resumed(): void {
		$this->pending_comments( 3 );
		$this->http->respond( 401, '{"error":{"message":"Invalid API key"}}' );
		$this->http->respond_with( fn () => self::answer( 'ham', 0.95 ) );
		$job = $this->start( 'comments' );

		$job = $this->run_once( $job->id );
		$this->assertSame( Job::FAILED, $job->status );
		$this->assertSame( 'authentication', $job->last_error );
		$this->assertSame( 0, $job->handled() );
		$this->assertSame( 0, $job->last_id, 'Nothing is lost: the cursor did not move.' );
		$this->assertStringContainsString( 'rejected this API key', (string) $this->bulk()->describe( $job )['error_message'] );
		$this->run_once( $job->id );
		$this->assertCount( 1, $this->http->requests, 'A stopped job sends nothing.' );

		$this->assertInstanceOf( Job::class, $this->bulk()->resume( $job->id ) );
		$job = $this->run_to_end( $job->id );
		$this->assertSame( Job::DONE, $job->status );
		$this->assertSame( 3, $job->processed );
		$this->assertNull( $job->last_error );
	}

	public function test_content_the_provider_declines_goes_to_review_and_the_job_moves_on(): void {
		$ids = $this->pending_comments( 2 );
		$this->http->respond( 403, '{"error":{"code":403,"message":"Input flagged","metadata":{"reasons":["harassment"],"flagged_input":"…"}}}' );
		$this->http->respond_with( fn () => self::answer( 'ham', 0.95 ) );
		$job = $this->start( 'comments' );

		$job = $this->run_to_end( $job->id );

		$this->assertSame( Job::DONE, $job->status );
		$this->assertSame( 2, $job->processed );
		$this->assertSame( 0, $job->failed );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test assertion on the plugin's own table.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT object_id, status, error_code FROM {$wpdb->prefix}sortcapy_decisions WHERE job_id = %d ORDER BY object_id", $job->id ), ARRAY_A );
		$this->assertSame( 'pending_review', $rows[0]['status'] );
		$this->assertSame( 'blocked', $rows[0]['error_code'] );
		$this->assertSame( (string) $ids[0], (string) $rows[0]['object_id'] );
		$this->assertNull( $rows[1]['error_code'] );
	}

	public function test_five_temporary_errors_in_a_row_stop_the_job_without_losing_anything(): void {
		$this->pending_comments( 2 );
		$job = $this->start( 'comments' );
		for ( $i = 1; $i <= BulkRunner::MAX_CONSECUTIVE_FAILURES; ++$i ) {
			$this->http->respond( 503, '{"error":{"message":"Unavailable"}}' );
			$job = $this->run_once( $job->id );
			$this->assertSame( $i < BulkRunner::MAX_CONSECUTIVE_FAILURES ? Job::RUNNING : Job::FAILED, $job->status, "After error {$i}." );
			$this->clock->time += BulkRunner::DEFAULT_WAIT + 1;
		}
		$this->assertSame( 'server', $job->last_error );
		$this->assertSame( 0, $job->handled() );
		$this->assertSame( 0, $job->last_id );
	}

	public function test_an_unreadable_answer_counts_the_object_as_failed_and_moves_on(): void {
		$this->pending_comments( 2 );
		$this->http->respond( 200, '{"answers":"nonsense"}' );
		$this->http->respond_with( fn () => self::answer( 'ham', 0.95 ) );
		$job = $this->run_to_end( $this->start( 'comments' )->id );

		$this->assertSame( Job::DONE, $job->status );
		$this->assertSame( array( 1, 1 ), array( $job->processed, $job->failed ) );
		$this->assertSame( 'invalid_response', $job->last_error );
	}

	public function test_the_estimate_brackets_the_real_cost_on_a_fixed_set(): void {
		// 60 posts of very different lengths, and a provider that bills by length.
		for ( $i = 0; $i < 60; ++$i ) {
			self::factory()->post->create(
				array(
					'post_title'   => 'Post ' . $i,
					'post_content' => str_repeat( 'Some words about gardening and cooking. ', 1 + ( $i * 7 ) % 45 ),
				)
			);
		}
		$this->http->respond_with(
			function ( array $args ) {
				$body = json_decode( (string) $args['body'], true );
				return self::answer( 'none', 0.9, 120 + intdiv( strlen( (string) wp_json_encode( $body['state'] ) ), 4 ), null );
			}
		);
		$source    = $this->source( 'posts' );
		$selection = BulkSelection::from_array( array(), $source->bulk_statuses() );

		$estimate = $this->container_get( \SortCapy\Jobs\Estimator::class )->estimate( $source, $selection );

		$this->assertSame( 61, $estimate->count );
		$this->assertSame( 25, $estimate->sample_size );
		$this->assertCount( 25, $this->http->requests );
		$this->assertSame( 0, count( $this->container_get( DecisionRepository::class )->for_object( 'post', $this->post_id ) ), 'Estimating stores nothing.' );
		$this->assertGreaterThan( 0, $estimate->low_nanos );

		$job = $this->bulk()->start( $source, $selection, $estimate, get_current_user_id() );
		$this->assertInstanceOf( Job::class, $job );
		$job = $this->run_to_end( $job->id );

		$this->assertSame( Job::DONE, $job->status );
		$this->assertSame( 61, $job->processed );
		$this->assertGreaterThanOrEqual( $estimate->low_nanos, $job->spent_nanos );
		$this->assertLessThanOrEqual( $estimate->high_nanos, $job->spent_nanos );
		$this->assertSame( $estimate->low_nanos, $job->estimate_low_nanos );
		// No cost in the answers: the unit price, $0.042 per million tokens.
		$this->assertSame( (int) round( $job->spent_tokens * 42 ), $job->spent_nanos );
	}

	public function test_a_posts_job_adds_terms_in_add_mode_and_never_changes_a_status(): void {
		$recipes = self::factory()->category->create( array( 'name' => 'Recipes' ) );
		// Existing content: created before the Source is enabled.
		$post  = self::factory()->post->create( array( 'post_title' => 'Lemon tart' ) );
		$draft = self::factory()->post->create(
			array(
				'post_title'  => 'Draft',
				'post_status' => 'draft',
			)
		);
		$this->enable( 'posts', array( 'options' => array( 'mode' => 'assign' ) ) );
		$this->http->respond_with( fn () => self::answer( 't' . $recipes, 0.95 ) );

		$job = $this->run_to_end( $this->start( 'posts' )->id );

		$this->assertSame( 2, $job->processed, 'The two published posts; not the draft.' );
		$this->assertTrue( has_term( $recipes, 'category', $post ) );
		$this->assertSame( 'publish', get_post_status( $post ) );
		$this->assertSame( 'draft', get_post_status( $draft ) );
		$this->assertSame( '', get_post_meta( $post, '_sortcapy_held', true ) );
		$this->assertSame( 'assign', $this->container_get( \SortCapy\Db\MetaMirror::class )->read( 'post', $post )['action'] );

		// Already classified: a second job has nothing left to select.
		$source = $this->source( 'posts' );
		$this->assertSame( 0, $source->bulk_count( BulkSelection::from_array( array(), $source->bulk_statuses() ) ) );
		$this->assertSame( 2, $source->bulk_count( BulkSelection::from_array( array( 'unclassified' => false ), $source->bulk_statuses() ) ) );
		$this->assertSame(
			3,
			$source->bulk_count(
				BulkSelection::from_array(
					array(
						'status'       => 'all',
						'unclassified' => false,
					),
					$source->bulk_statuses()
				)
			)
		);
	}

	public function test_a_registrations_job_only_records_the_label(): void {
		$user = self::factory()->user->create(
			array(
				'user_login' => 'xk7qz9vw2',
				'user_email' => 'xk7qz9vw2@mailinator.example',
			)
		);
		$this->http->respond_with( fn () => self::answer( 'bot', 0.97 ) );

		$this->run_to_end( $this->start( 'registrations' )->id );

		$this->assertSame( 'bot', $this->container_get( \SortCapy\Db\MetaMirror::class )->read( 'user', $user )['label'] );
		$this->assertSame( '', get_user_meta( $user, '_sortcapy_account', true ), 'No account is held or blocked.' );
		$this->assertTrue( \SortCapy\Sources\Registrations\RegistrationsSource::can_log_in( $user ) );
		$this->assertNotEmpty( get_userdata( $user )->roles );
	}

	public function test_comments_are_selected_by_status_and_day(): void {
		$this->pending_comments( 2 );
		self::factory()->comment->create(
			array(
				'comment_post_ID'  => $this->post_id,
				'comment_approved' => '1',
				'comment_date'     => '2026-03-10 12:00:00',
			)
		);
		self::factory()->comment->create(
			array(
				'comment_post_ID'  => $this->post_id,
				'comment_approved' => 'spam',
			)
		);
		$source   = $this->source( 'comments' );
		$statuses = $source->bulk_statuses();
		$count    = static fn ( array $input ): int => $source->bulk_count( BulkSelection::from_array( $input, $statuses ) );

		$this->assertSame( 2, $count( array() ), 'Waiting for moderation by default.' );
		$this->assertSame( 1, $count( array( 'status' => 'approved' ) ) );
		$this->assertSame( 3, $count( array( 'status' => 'all' ) ), 'Spam is never selected.' );
		$this->assertSame(
			1,
			$count(
				array(
					'status' => 'all',
					'before' => '2026-03-31',
				)
			)
		);
		$this->assertSame(
			0,
			$count(
				array(
					'status' => 'approved',
					'after'  => '2026-03-11',
				)
			)
		);
		$this->assertSame(
			1,
			$count(
				array(
					'status' => 'approved',
					'after'  => '2026-03-31',
					'before' => '2026-03-10',
				)
			),
			'Swapped days are put back in order.'
		);
	}

	public function test_the_watchdog_requeues_a_running_job_and_deactivation_clears_bulk_actions(): void {
		$this->pending_comments( 1 );
		$job       = $this->start( 'comments' );
		$scheduler = $this->container_get( BulkScheduler::class );
		$scheduler->unschedule( $job->id );
		$this->assertFalse( as_has_scheduled_action( BulkScheduler::HOOK, array( $job->id ), BulkScheduler::GROUP ) );

		$scheduler->watchdog();
		$this->assertTrue( as_has_scheduled_action( BulkScheduler::HOOK, array( $job->id ), BulkScheduler::GROUP ) );

		\SortCapy\Plugin::instance()->deactivate();
		$this->assertFalse( as_has_scheduled_action( BulkScheduler::HOOK, array( $job->id ), BulkScheduler::GROUP ) );
		$this->assertSame( Job::RUNNING, $this->job( $job->id )->status, 'The job resumes after reactivation.' );
	}

	public function test_a_job_without_progress_is_shown_as_stalled(): void {
		global $wpdb;
		$this->pending_comments( 1 );
		$job = $this->start( 'comments' );
		$this->assertFalse( $this->bulk()->describe( $job )['stalled'] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test fixture: no progress for five minutes.
		$wpdb->update( $wpdb->prefix . 'sortcapy_jobs', array( 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - 300 ) ), array( 'id' => $job->id ) );
		$this->assertTrue( $this->bulk()->describe( $this->job( $job->id ) )['stalled'] );
	}
}
