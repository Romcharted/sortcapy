<?php
/**
 * Bulk jobs that send several objects in one request.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Db\DecisionRepository;
use SortCapy\Jev\ProviderProfiles;
use SortCapy\Jobs\BulkJobs;
use SortCapy\Jobs\BulkRunner;
use SortCapy\Jobs\BulkScheduler;
use SortCapy\Jobs\Estimator;
use SortCapy\Jobs\Job;

use SortCapy\Settings\Settings;
use SortCapy\Sources\BulkSelection;
use SortCapy\Sources\Field;
use SortCapy\Sources\Source;
use SortCapy\Sources\SourceSettingsStore;
use SortCapy\Tests\Integration\Support\FakeHttp;
use SortCapy\Tests\Integration\Support\SourceTestCase;

require_once __DIR__ . '/Support/SourceTestCase.php';

/**
 * Pack, through BulkRunner and Estimator, and the "Maximum text length" field.
 */
final class BulkPackTest extends SourceTestCase {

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
	 * Answers every question of a request; a question about item n of a list
	 * is answered from that item (plus the shared fields).
	 *
	 * @param array<string, mixed>                   $args   HTTP arguments.
	 * @param callable(array<string, mixed>): string $label  Choice for one object's state.
	 * @param int                                    $tokens Input tokens billed.
	 * @param list<string>                           $drop   Question identifiers left unanswered.
	 * @return array<string, mixed>
	 */
	private static function reply( array $args, callable $label, int $tokens = 300, array $drop = array() ): array {
		$body    = json_decode( (string) $args['body'], true );
		$state   = $body['state'];
		$answers = array();
		foreach ( array_keys( $body['questions'] ) as $id ) {
			if ( in_array( $id, $drop, true ) ) {
				continue;
			}
			$object = $state;
			if ( isset( $state['items'] ) && 1 === preg_match( '/^i(\d+)_/', (string) $id, $match ) ) {
				$object = $state['items'][ (int) $match[1] - 1 ] + array_diff_key( $state, array( 'items' => true ) );
			}
			$choice         = $label( $object );
			$answers[ $id ] = array(
				'type'          => 'choice',
				'choice'        => $choice,
				'confidence'    => 0.95,
				'probabilities' => array( $choice => 0.95 ),
			);
		}
		return FakeHttp::response(
			200,
			(string) wp_json_encode(
				array(
					'model'   => 'typesafe/jev-1.14-20261014',
					'answers' => $answers,
					'usage'   => array(
						'input_tokens'  => $tokens,
						'output_tokens' => 0,
					),
				)
			)
		);
	}

	/**
	 * Spam when the text mentions bitcoin.
	 *
	 * @param array<string, mixed> $state State of one comment.
	 */
	private static function spam_or_ham( array $state ): string {
		return str_contains( (string) ( $state['text'] ?? '' ), 'bitcoin' ) ? 'spam' : 'ham';
	}

	private function source( string $id ): Source {
		$source = $this->container_get( BulkJobs::class )->source( $id );
		$this->assertNotNull( $source );
		return $source;
	}

	private function start( string $source_id, int $per_request ): Job {
		$source = $this->source( $source_id );
		$job    = $this->container_get( BulkJobs::class )->start( $source, BulkSelection::from_array( array(), $source->bulk_statuses() ), null, get_current_user_id(), $per_request );
		$this->assertInstanceOf( Job::class, $job );
		return $job;
	}

	private function run_to_end( int $id ): Job {
		$job = null;
		for ( $i = 0; $i < 20; ++$i ) {
			$job = $this->container_get( BulkRunner::class )->run( $id, BulkRunner::SCHEDULER_BUDGET );
			$this->assertNotNull( $job );
			if ( Job::RUNNING !== $job->status ) {
				break;
			}
		}
		$this->assertNotNull( $job );
		return $job;
	}

	/**
	 * Pending comments, every third one about bitcoin.
	 *
	 * @return list<int>
	 */
	private function comments( int $count ): array {
		$ids = array();
		for ( $i = 0; $i < $count; ++$i ) {
			$ids[] = self::factory()->comment->create(
				array(
					'comment_post_ID'  => $this->post_id,
					'comment_approved' => '0',
					'comment_content'  => 0 === $i % 3 ? "Cheap bitcoin signals, join now #{$i}" : "Thanks, this helped me fix my bike #{$i}",
				)
			);
		}
		return $ids;
	}

	public function test_comments_sent_five_per_request_each_get_their_own_answer(): void {
		$ids = $this->comments( 12 );
		$this->http->respond_with( fn ( array $args ) => self::reply( $args, array( self::class, 'spam_or_ham' ) ) );

		$job = $this->run_to_end( $this->start( 'comments', 5 )->id );

		$this->assertSame( Job::DONE, $job->status );
		$this->assertSame( 5, $job->per_request );
		$this->assertSame( array( 12, 0, 0 ), array( $job->processed, $job->skipped, $job->failed ) );
		$this->assertCount( 3, $this->http->requests, '12 comments: 5 + 5 + 2.' );
		$this->assertSame( 3 * 300, $job->spent_tokens, 'Each request is counted once.' );

		$first = $this->http->sent_body( 0 );
		$this->assertCount( 5, $first['state']['items'] );
		$this->assertSame( 'i1', $first['state']['items'][0]['id'] );
		$this->assertArrayHasKey( 'site_language', $first['state'], 'Fields every comment shares are sent once.' );
		$this->assertArrayNotHasKey( 'site_language', $first['state']['items'][0] );
		$this->assertSame( array( 'i1_0', 'i2_0', 'i3_0', 'i4_0', 'i5_0' ), array_keys( $first['questions'] ) );
		$this->assertStringStartsWith( 'The state lists several items under "items". Answer only about the item whose id is "i2"', $first['questions']['i2_0']['instructions'] );

		$counts = $this->container_get( DecisionRepository::class )->count_by_object_for_job( $job->id );
		$this->assertSame( $ids, array_keys( $counts ) );
		$this->assertSame( array( 1 ), array_values( array_unique( $counts ) ) );
		foreach ( $ids as $index => $id ) {
			$this->assertSame( 0 === $index % 3 ? 'spam' : 'ham', $this->mirror( $id )['label'], "Comment {$index} gets its own answer." );
		}
		// The tokens of a request are shared out: 60 per comment.
		$this->assertSame( 60, (int) $this->decisions( $ids[0] )[0]['input_tokens'] );
	}

	public function test_a_request_refused_for_its_content_is_sent_again_one_object_at_a_time(): void {
		$this->comments( 3 );
		$this->http->respond( 400, '{"detail":{"code":"max_tokens_exceeded","message":"The request is longer than the context length."}}' );
		$this->http->respond_with( fn ( array $args ) => self::reply( $args, array( self::class, 'spam_or_ham' ) ) );

		$job = $this->run_to_end( $this->start( 'comments', 5 )->id );

		$this->assertSame( Job::DONE, $job->status );
		$this->assertSame( array( 3, 0 ), array( $job->processed, $job->failed ) );
		$this->assertCount( 4, $this->http->requests, 'One packed request, then each comment on its own.' );
		$this->assertArrayNotHasKey( 'items', $this->http->sent_body( 1 )['state'] );
	}

	public function test_an_answer_missing_from_a_packed_request_sends_each_object_again_alone(): void {
		$ids = $this->comments( 4 );
		$this->http->respond_with(
			fn ( array $args ) => isset( json_decode( (string) $args['body'], true )['state']['items'] )
				? self::reply( $args, array( self::class, 'spam_or_ham' ), 300, array( 'i4_0' ) )
				: self::reply( $args, array( self::class, 'spam_or_ham' ), 100 )
		);

		$job = $this->run_to_end( $this->start( 'comments', 5 )->id );

		// The parser refuses a response without every answer: nothing of it
		// is used, and each comment is sent again on its own.
		$this->assertSame( array( 4, 0 ), array( $job->processed, $job->failed ) );
		$this->assertCount( 1 + 4, $this->http->requests );
		$this->assertSame( array( 'spam', 'ham', 'ham', 'spam' ), array_map( fn ( int $id ): string => $this->mirror( $id )['label'], $ids ) );
		$this->assertSame( 4 * 100, $job->spent_tokens );
	}

	public function test_a_rate_limit_on_a_packed_request_waits_and_loses_nothing(): void {
		$this->comments( 6 );
		$this->http->respond( 429, '{"error":{"message":"Too many requests"}}', array( 'retry-after' => '30' ) );
		$this->http->respond_with( fn ( array $args ) => self::reply( $args, array( self::class, 'spam_or_ham' ) ) );
		$job = $this->start( 'comments', 5 );

		$job = $this->container_get( BulkRunner::class )->run( $job->id, BulkRunner::SCHEDULER_BUDGET );
		$this->assertNotNull( $job );
		$this->assertSame( array( Job::RUNNING, 0, 0 ), array( $job->status, $job->processed, $job->last_id ) );
		$this->assertSame( 'rate_limited', $job->last_error );

		$this->clock->time += 31;
		$job                = $this->run_to_end( $job->id );

		$this->assertSame( array( Job::DONE, 6 ), array( $job->status, $job->processed ) );
		$this->assertCount( 3, $this->http->requests, 'The refused request, then 5 + 1.' );
	}

	public function test_a_large_object_goes_alone(): void {
		self::factory()->comment->create(
			array(
				'comment_post_ID'  => $this->post_id,
				'comment_approved' => '0',
				'comment_content'  => 'Short one.',
			)
		);
		$this->container_get( SourceSettingsStore::class )->update( $this->source( 'comments' ), array( 'options' => array( Field::TEXT_LENGTH => Field::TEXT_LENGTH_MAX ) ) );
		self::factory()->comment->create(
			array(
				'comment_post_ID'  => $this->post_id,
				'comment_approved' => '0',
				'comment_content'  => str_repeat( 'A very long comment about bikes. ', 1000 ),
			)
		);
		$this->http->respond_with( fn ( array $args ) => self::reply( $args, array( self::class, 'spam_or_ham' ) ) );

		$job = $this->run_to_end( $this->start( 'comments', 5 )->id );

		$this->assertSame( 2, $job->processed );
		$this->assertCount( 2, $this->http->requests, 'Together they pass Pack::MAX_BYTES.' );
		$this->assertSame( ProviderProfiles::JEV_TEXT_LIMIT, mb_strlen( $this->http->sent_body( 1 )['state']['text'] ), 'Never more than Jev reads, whatever the setting.' );
	}

	public function test_the_estimate_sends_the_sample_as_the_job_will(): void {
		for ( $i = 0; $i < 60; ++$i ) {
			self::factory()->post->create(
				array(
					'post_title'   => 'Post ' . $i,
					'post_content' => str_repeat( 'Some words about gardening and cooking. ', 1 + ( $i * 7 ) % 45 ),
				)
			);
		}
		// Billed like Jev: a fixed part, each question, and the state once.
		$this->http->respond_with(
			function ( array $args ) {
				$body = json_decode( (string) $args['body'], true );
				return self::reply( $args, static fn (): string => 'none', 270 + 90 * count( $body['questions'] ) + intdiv( strlen( (string) wp_json_encode( $body['state'] ) ), 4 ) );
			}
		);
		$source    = $this->source( 'posts' );
		$selection = BulkSelection::from_array( array(), $source->bulk_statuses() );

		$single = $this->container_get( Estimator::class )->estimate( $source, $selection, 1 );
		$this->assertCount( 25, $this->http->requests );
		$packed = $this->container_get( Estimator::class )->estimate( $source, $selection, 5 );
		$this->assertCount( 25 + 5, $this->http->requests, 'The 25 sampled posts, 5 per request.' );
		$this->assertSame( 25, $packed->sample_size );
		$this->assertLessThan( $single->tokens_per_item * 0.8, $packed->tokens_per_item );

		$job = $this->container_get( BulkJobs::class )->start( $source, $selection, $packed, get_current_user_id(), 5 );
		$this->assertInstanceOf( Job::class, $job );
		$job = $this->run_to_end( $job->id );

		$this->assertSame( array( Job::DONE, 61 ), array( $job->status, $job->processed ) );
		$this->assertGreaterThanOrEqual( $packed->low_nanos, $job->spent_nanos );
		$this->assertLessThanOrEqual( $packed->high_nanos, $job->spent_nanos );
	}

	public function test_the_text_length_is_a_setting_of_each_source(): void {
		$store = $this->container_get( SourceSettingsStore::class );
		$posts = $this->source( 'posts' );
		$field = null;
		foreach ( $posts->settings_fields() as $candidate ) {
			$field = Field::TEXT_LENGTH === $candidate->id ? $candidate : $field;
		}
		$this->assertNotNull( $field );
		$this->assertSame( array( Field::NUMBER, 2000, 200, 58000 ), array( $field->type, $field->initial, $field->min, $field->max ) );

		$long = self::factory()->post->create( array( 'post_content' => str_repeat( 'Gardening on a balcony. ', 400 ) ) );
		$item = $posts->load( $long );
		$this->assertNotNull( $item );
		$this->assertSame( 2000, mb_strlen( $item->state['text'] ), 'The default length.' );

		$store->update( $posts, array( 'options' => array( Field::TEXT_LENGTH => 500 ) ) );
		$item = $posts->load( $long );
		$this->assertNotNull( $item );
		$this->assertSame( 500, mb_strlen( $item->state['text'] ) );

		foreach ( array( 199, 58001, 'many', 12.5 ) as $invalid ) {
			try {
				$store->update( $posts, array( 'options' => array( Field::TEXT_LENGTH => $invalid ) ) );
				$this->fail( 'Refused: ' . wp_json_encode( $invalid ) );
			} catch ( \InvalidArgumentException $error ) {
				$this->assertStringContainsString( 'Maximum text length', $error->getMessage() );
			}
		}
		$this->assertSame( 500, $store->get( $posts )->option_int( Field::TEXT_LENGTH, 0 ), 'The valid value is kept.' );

		$comments = $this->source( 'comments' );
		$store->update( $comments, array( 'options' => array( Field::TEXT_LENGTH => 300 ) ) );
		$comment = self::factory()->comment->create(
			array(
				'comment_post_ID' => $this->post_id,
				'comment_content' => str_repeat( 'Long comment. ', 100 ),
			)
		);
		$item    = $comments->load( $comment );
		$this->assertNotNull( $item );
		$this->assertSame( 300, mb_strlen( $item->state['text'] ) );

		// The selected model caps the setting: Clef Flash reads 22,000 characters, Clef 58,000.
		$huge = self::factory()->post->create( array( 'post_content' => str_repeat( 'Gardening on a balcony. ', 2600 ) ) );
		$store->update( $posts, array( 'options' => array( Field::TEXT_LENGTH => 58000 ) ) );
		$lengths = array();
		foreach ( array( 'typesafe/jev-1.14.0', '@cf/cloudflare/clef-flash', '@cf/cloudflare/clef' ) as $model ) {
			update_option(
				Settings::OPTION,
				array(
					'provider' => 'cloudflare',
					'models'   => array( 'cloudflare' => $model ),
				)
			);
			$item = $posts->load( $huge );
			$this->assertNotNull( $item );
			$lengths[] = mb_strlen( $item->state['text'] );
		}
		delete_option( Settings::OPTION );
		$this->assertSame( array( 30000, 22000, 58000 ), $lengths );
	}
}
