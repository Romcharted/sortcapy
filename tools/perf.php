<?php
/**
 * Performance measures (lot 20, development tool only): see docs/performance.md.
 *
 * Run on the test site, where the Jev mock answers every request:
 *
 *     npx wp-env --config=.wp-env.test.json run cli wp eval-file wp-content/plugins/sortcapy/tools/perf.php <command> [name=value …]
 *
 * Commands (positional arguments: `wp eval-file` refuses unknown --options):
 *
 * - `seed comments=10000 posts=2000`: pending comments on one post, and
 *   published posts, all marked so `clean` finds them. SortCapy's hooks are
 *   removed while they are created: seeding never calls the API.
 * - `realtime n=100 latency=0,300,1000,4000`: posts n comments as a visitor
 *   (wp_new_comment()), with the Comments Source off, then on with each
 *   simulated provider latency in milliseconds, and prints the time each
 *   comment took, the SQL queries and the HTTP requests. `latency=none`
 *   adds no delay: the real provider configured on the site answers.
 * - `bulk source=comments status=pending per_request=10 latency=500`: starts a
 *   bulk job and runs its batches here, as Action Scheduler would, printing
 *   the time, peak memory and SQL queries of each batch. Pauses once after
 *   the first batch, checks nothing runs while paused, then resumes.
 * - `clean`: deletes what seed, realtime and bulk created (objects, their
 *   meta, decisions, jobs, queued actions) and puts back the key, the
 *   Sources' on/off state and the circuit breaker as they were.
 *
 * `mock=1` (seed, realtime, bulk) stores the mock's test key when the site
 * has none, for the test site only.
 *
 * No strict_types declaration: `wp eval-file` runs this file through eval(),
 * where a declare() statement is a fatal error.
 *
 * @package SortCapy
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Development tool on the plugin's own test data; table names come from $wpdb.

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) ) {
	exit;
}

use SortCapy\Db\Schema;
use SortCapy\Jev\CircuitBreaker;
use SortCapy\Jev\ProviderId;
use SortCapy\Jobs\BulkJobs;
use SortCapy\Jobs\BulkRunner;
use SortCapy\Jobs\Job;
use SortCapy\Plugin;
use SortCapy\Settings\ApiKeyStore;
use SortCapy\Settings\Settings;
use SortCapy\Sources\BulkSelection;
use SortCapy\Sources\Registry;
use SortCapy\Sources\SourceSettingsStore;

const SORTCAPY_PERF_META  = '_sortcapy_perf';
const SORTCAPY_PERF_AGENT = 'SortCapy perf';
const SORTCAPY_PERF_STATE = 'sortcapy_perf_state';
const SORTCAPY_PERF_KEY   = 'sk-e2e-valid-perf-0001';

$sortcapy_perf_args    = (array) ( $args ?? array() );
$sortcapy_perf_command = (string) array_shift( $sortcapy_perf_args );
$sortcapy_perf_options = array();
foreach ( $sortcapy_perf_args as $sortcapy_perf_arg ) {
	$sortcapy_perf_pair                              = explode( '=', (string) $sortcapy_perf_arg, 2 );
	$sortcapy_perf_options[ $sortcapy_perf_pair[0] ] = $sortcapy_perf_pair[1] ?? '1';
}

/**
 * A service of the plugin.
 *
 * @template T of object
 * @param string $id Class.
 * @phpstan-param class-string<T> $id
 * @return T
 */
function sortcapy_perf_get( string $id ): object {
	return Plugin::instance()->container()->get( $id );
}

/**
 * Remembers, once, what `clean` must put back.
 */
function sortcapy_perf_remember(): void {
	global $wpdb;
	if ( false !== get_option( SORTCAPY_PERF_STATE ) ) {
		return;
	}
	$sources = array();
	foreach ( array( 'comments', 'posts' ) as $id ) {
		$source = sortcapy_perf_get( Registry::class )->get( $id );
		if ( null !== $source ) {
			$sources[ $id ] = sortcapy_perf_get( SourceSettingsStore::class )->get( $source )->enabled;
		}
	}
	$provider = sortcapy_perf_get( Settings::class )->provider();
	update_option(
		SORTCAPY_PERF_STATE,
		array(
			'decision'  => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE( MAX( id ), 0 ) FROM %i', Schema::decisions_table() ) ),
			'job'       => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE( MAX( id ), 0 ) FROM %i', Schema::jobs_table() ) ),
			'sources'   => $sources,
			'provider'  => $provider->value,
			'had_key'   => null !== sortcapy_perf_get( ApiKeyStore::class )->key( $provider ),
			'mock_key'  => false,
			'post_host' => 0,
		),
		false
	);
}

/**
 * Updates the remembered state.
 *
 * @param array<string, mixed> $changes Changes.
 */
function sortcapy_perf_state( array $changes = array() ): array {
	$state = (array) get_option( SORTCAPY_PERF_STATE, array() );
	if ( array() !== $changes ) {
		$state = $changes + $state;
		update_option( SORTCAPY_PERF_STATE, $state, false );
	}
	return $state;
}

/**
 * Stores the mock's key when asked to (`mock=1`) and the site has none.
 *
 * @param array<string, string> $options Options.
 */
function sortcapy_perf_key( array $options ): void {
	$settings = sortcapy_perf_get( Settings::class );
	$keys     = sortcapy_perf_get( ApiKeyStore::class );
	if ( null !== $keys->key( $settings->provider() ) ) {
		return;
	}
	if ( '1' !== ( $options['mock'] ?? '' ) ) {
		WP_CLI::error( 'No key for the selected provider: pass mock=1 on the test site, or set a key first.' );
	}
	$settings->update( ProviderId::OpenRouter );
	$keys->save( ProviderId::OpenRouter, SORTCAPY_PERF_KEY );
	sortcapy_perf_state( array( 'mock_key' => true ) );
}

/**
 * Turns a Source on or off.
 *
 * @param string $id Source identifier.
 * @param bool   $on On.
 */
function sortcapy_perf_source( string $id, bool $on ): void {
	$source = sortcapy_perf_get( Registry::class )->get( $id );
	if ( null === $source ) {
		WP_CLI::error( "Unknown source {$id}." );
	}
	sortcapy_perf_get( SourceSettingsStore::class )->update( $source, array( 'enabled' => $on ) );
}

/**
 * Delays every request to a provider by $ms milliseconds, and answers a
 * timeout beyond the request's own, as cURL would. The Jev mock (priority
 * 10) answers afterwards.
 *
 * @param int|null $ms Delay, null for none.
 */
function sortcapy_perf_latency( ?int $ms ): void {
	static $current = null;
	static $hooked  = false;
	$current        = $ms;
	if ( $hooked ) {
		return;
	}
	$hooked = true;
	add_filter(
		'pre_http_request',
		static function ( $preempt, $args, $url ) use ( &$current ) {
			$GLOBALS['sortcapy_perf_http'] = ( $GLOBALS['sortcapy_perf_http'] ?? 0 ) + 1;
			$host                          = (string) wp_parse_url( (string) $url, PHP_URL_HOST );
			if ( null === $current || ! in_array( $host, array( 'openrouter.ai', 'api.typesafe.ai', 'ai-gateway.vercel.sh', 'api.cloudflare.com' ), true ) ) {
				return $preempt;
			}
			$timeout = (float) ( $args['timeout'] ?? 5 );
			usleep( (int) ( min( $current / 1000, $timeout ) * 1000000 ) );
			if ( $current / 1000 > $timeout ) {
				return new WP_Error( 'http_request_failed', sprintf( 'cURL error 28: Operation timed out after %d milliseconds', (int) ( $timeout * 1000 ) ) );
			}
			return $preempt;
		},
		1,
		3
	);
}

/**
 * Summary of durations in milliseconds.
 *
 * @param float[] $values Values.
 * @phpstan-param list<float> $values
 * @return array{n: int, mean: float, p50: float, p95: float, max: float}
 */
function sortcapy_perf_stats( array $values ): array {
	sort( $values );
	$count = count( $values );
	$at    = static fn ( float $q ): float => 0 === $count ? 0.0 : $values[ (int) min( $count - 1, floor( $q * $count ) ) ];
	return array(
		'n'    => $count,
		'mean' => 0 === $count ? 0.0 : round( array_sum( $values ) / $count, 1 ),
		'p50'  => round( $at( 0.5 ), 1 ),
		'p95'  => round( $at( 0.95 ), 1 ),
		'max'  => round( 0 === $count ? 0.0 : max( $values ), 1 ),
	);
}

/**
 * The post that receives the comments.
 */
function sortcapy_perf_host(): int {
	$host = (int) ( sortcapy_perf_state()['post_host'] ?? 0 );
	if ( $host > 0 && null !== get_post( $host ) ) {
		return $host;
	}
	$host = (int) wp_insert_post(
		array(
			'post_title'     => 'SortCapy performance',
			'post_content'   => 'Comments for the performance measures.',
			'post_status'    => 'publish',
			'comment_status' => 'open',
			'meta_input'     => array( SORTCAPY_PERF_META => 1 ),
		)
	);
	sortcapy_perf_state( array( 'post_host' => $host ) );
	return $host;
}

/**
 * A comment text: mostly genuine, one in five spam (the mock files it).
 *
 * @param int $sortcapy_perf_i Number.
 */
function sortcapy_perf_text( int $sortcapy_perf_i ): string {
	$genuine = array(
		'Thanks for the clear explanation, the second part helped me a lot.',
		'I tried the recipe yesterday and it worked, but it needed ten more minutes.',
		'Could you write a follow-up about the setup on a smaller server?',
		'I disagree with the last point: in my experience the cache makes it slower.',
	);
	$text    = 0 === $sortcapy_perf_i % 5 ? 'Cheap spam backlinks, buy now at http://spam.example/' : $genuine[ $sortcapy_perf_i % 4 ];
	return $text . ' #' . $sortcapy_perf_i;
}

sortcapy_perf_remember();
$sortcapy_perf_wpdb = $GLOBALS['wpdb'];

switch ( $sortcapy_perf_command ) {
	case 'seed':
		// Seeding never calls the API: the Sources stay off meanwhile.
		sortcapy_perf_source( 'comments', false );
		sortcapy_perf_source( 'posts', false );
		$sortcapy_perf_host  = sortcapy_perf_host();
		$sortcapy_perf_count = (int) ( $sortcapy_perf_options['comments'] ?? 10000 );
		$sortcapy_perf_start = microtime( true );
		wp_defer_comment_counting( true );
		for ( $sortcapy_perf_i = 1; $sortcapy_perf_i <= $sortcapy_perf_count; $sortcapy_perf_i++ ) {
			wp_insert_comment(
				array(
					'comment_post_ID'      => $sortcapy_perf_host,
					'comment_author'       => 'Reader ' . $sortcapy_perf_i,
					'comment_author_email' => "reader{$sortcapy_perf_i}@example.org",
					'comment_content'      => sortcapy_perf_text( $sortcapy_perf_i ),
					'comment_approved'     => '0',
					'comment_agent'        => SORTCAPY_PERF_AGENT,
					'comment_date'         => gmdate( 'Y-m-d H:i:s', time() - $sortcapy_perf_i * 60 ),
				)
			);
		}
		wp_defer_comment_counting( false );
		$sortcapy_perf_posts = (int) ( $sortcapy_perf_options['posts'] ?? 2000 );
		for ( $sortcapy_perf_i = 1; $sortcapy_perf_i <= $sortcapy_perf_posts; $sortcapy_perf_i++ ) {
			wp_insert_post(
				array(
					'post_title'   => 'Weeknight recipe ' . $sortcapy_perf_i,
					'post_content' => str_repeat( 'A quick recipe for busy evenings, with what is already in the cupboard. ', 1 + $sortcapy_perf_i % 12 ),
					'post_status'  => 'publish',
					'post_date'    => gmdate( 'Y-m-d H:i:s', time() - $sortcapy_perf_i * 600 ),
					'meta_input'   => array( SORTCAPY_PERF_META => 1 ),
				)
			);
		}
		WP_CLI::success( sprintf( 'Seeded %d comments and %d posts in %.1f s.', $sortcapy_perf_count, $sortcapy_perf_posts, microtime( true ) - $sortcapy_perf_start ) );
		break;

	case 'realtime':
		sortcapy_perf_key( $sortcapy_perf_options );
		add_filter( 'wp_is_comment_flood', '__return_false', 99 );
		$sortcapy_perf_host  = sortcapy_perf_host();
		$sortcapy_perf_n     = (int) ( $sortcapy_perf_options['n'] ?? 100 );
		$sortcapy_perf_plans = array( 'off' => null );
		foreach ( explode( ',', $sortcapy_perf_options['latency'] ?? '0,300,1000,4000' ) as $sortcapy_perf_ms ) {
			$sortcapy_perf_plans[ 'on, latency ' . $sortcapy_perf_ms ] = 'none' === $sortcapy_perf_ms ? 'none' : (int) $sortcapy_perf_ms;
		}
		$sortcapy_perf_report = array();
		$sortcapy_perf_seq    = (int) time();
		foreach ( $sortcapy_perf_plans as $sortcapy_perf_label => $sortcapy_perf_ms ) {
			sortcapy_perf_source( 'comments', null !== $sortcapy_perf_ms );
			sortcapy_perf_latency( is_int( $sortcapy_perf_ms ) ? $sortcapy_perf_ms : null );
			sortcapy_perf_get( CircuitBreaker::class )->reset();
			$sortcapy_perf_times           = array();
			$sortcapy_perf_queries         = 0;
			$GLOBALS['sortcapy_perf_http'] = 0;
			$sortcapy_perf_status          = array();
			for ( $sortcapy_perf_i = 1; $sortcapy_perf_i <= $sortcapy_perf_n; $sortcapy_perf_i++ ) {
				++$sortcapy_perf_seq;
				$sortcapy_perf_q0                             = $sortcapy_perf_wpdb->num_queries;
				$sortcapy_perf_t0                             = microtime( true );
				$sortcapy_perf_id                             = wp_new_comment(
					array(
						'comment_post_ID'      => $sortcapy_perf_host,
						'comment_author'       => 'Visitor ' . $sortcapy_perf_seq,
						'comment_author_email' => "visitor{$sortcapy_perf_seq}@example.org",
						'comment_content'      => sortcapy_perf_text( $sortcapy_perf_i ) . ' (' . $sortcapy_perf_seq . ')',
						'comment_author_url'   => '',
						'comment_author_IP'    => '203.0.113.' . ( $sortcapy_perf_i % 250 ),
						'comment_agent'        => SORTCAPY_PERF_AGENT,
						'user_id'              => 0,
					),
					true
				);
				$sortcapy_perf_times[]                        = ( microtime( true ) - $sortcapy_perf_t0 ) * 1000;
				$sortcapy_perf_queries                       += $sortcapy_perf_wpdb->num_queries - $sortcapy_perf_q0;
				$sortcapy_perf_state                          = is_wp_error( $sortcapy_perf_id ) ? 'error' : (string) wp_get_comment_status( (int) $sortcapy_perf_id );
				$sortcapy_perf_status[ $sortcapy_perf_state ] = ( $sortcapy_perf_status[ $sortcapy_perf_state ] ?? 0 ) + 1;
			}//end for
			$sortcapy_perf_report[ $sortcapy_perf_label ] = sortcapy_perf_stats( $sortcapy_perf_times ) + array(
				'first'        => round( $sortcapy_perf_times[0] ?? 0, 1 ),
				'times_ms'     => array_map( static fn ( float $ms ): float => round( $ms ), array_slice( $sortcapy_perf_times, 0, 10 ) ),
				'queries'      => round( $sortcapy_perf_queries / max( 1, $sortcapy_perf_n ), 1 ),
				'http'         => (int) $GLOBALS['sortcapy_perf_http'],
				'statuses'     => $sortcapy_perf_status,
				'breaker_open' => sortcapy_perf_get( CircuitBreaker::class )->is_open(),
			);
			WP_CLI::log( $sortcapy_perf_label . ': ' . wp_json_encode( $sortcapy_perf_report[ $sortcapy_perf_label ] ) );
		}//end foreach
		sortcapy_perf_get( CircuitBreaker::class )->reset();
		sortcapy_perf_source( 'comments', (bool) ( sortcapy_perf_state()['sources']['comments'] ?? false ) );
		break;

	case 'bulk':
		sortcapy_perf_key( $sortcapy_perf_options );
		$sortcapy_perf_id     = $sortcapy_perf_options['source'] ?? 'comments';
		$sortcapy_perf_source = sortcapy_perf_get( Registry::class )->get( $sortcapy_perf_id );
		if ( null === $sortcapy_perf_source ) {
			WP_CLI::error( "Unknown source {$sortcapy_perf_id}." );
		}
		sortcapy_perf_source( $sortcapy_perf_id, true );
		$sortcapy_perf_ms = $sortcapy_perf_options['latency'] ?? '500';
		sortcapy_perf_latency( 'none' === $sortcapy_perf_ms ? null : (int) $sortcapy_perf_ms );
		sortcapy_perf_get( CircuitBreaker::class )->reset();
		$sortcapy_perf_jobs = sortcapy_perf_get( BulkJobs::class );
		$sortcapy_perf_job  = $sortcapy_perf_jobs->start(
			$sortcapy_perf_source,
			BulkSelection::from_array( array( 'status' => $sortcapy_perf_options['status'] ?? '' ), $sortcapy_perf_source->bulk_statuses() ),
			null,
			1,
			(int) ( $sortcapy_perf_options['per_request'] ?? 10 )
		);
		if ( is_wp_error( $sortcapy_perf_job ) ) {
			WP_CLI::error( $sortcapy_perf_job->get_error_message() );
		}
		WP_CLI::log( sprintf( 'Job %d: %d objects, %d per request, latency %s ms.', $sortcapy_perf_job->id, $sortcapy_perf_job->total, $sortcapy_perf_job->per_request, $sortcapy_perf_ms ) );
		$sortcapy_perf_runner          = sortcapy_perf_get( BulkRunner::class );
		$sortcapy_perf_batches         = array();
		$sortcapy_perf_memory          = array();
		$sortcapy_perf_queries         = array();
		$GLOBALS['sortcapy_perf_http'] = 0;
		$sortcapy_perf_mem0            = memory_get_usage() / 1048576;
		$sortcapy_perf_start           = microtime( true );
		$sortcapy_perf_max             = (float) ( $sortcapy_perf_options['max_minutes'] ?? 60 ) * 60;
		$sortcapy_perf_paused          = false;
		do {
			if ( function_exists( 'memory_reset_peak_usage' ) ) {
				memory_reset_peak_usage();
			}
			$sortcapy_perf_q0   = $sortcapy_perf_wpdb->num_queries;
			$sortcapy_perf_t0   = microtime( true );
			$sortcapy_perf_done = $sortcapy_perf_job->handled();
			$sortcapy_perf_job  = $sortcapy_perf_runner->run( $sortcapy_perf_job->id, BulkRunner::SCHEDULER_BUDGET );
			if ( null === $sortcapy_perf_job ) {
				WP_CLI::error( 'The job disappeared.' );
			}
			$sortcapy_perf_batches[] = ( microtime( true ) - $sortcapy_perf_t0 ) * 1000;
			$sortcapy_perf_memory[]  = memory_get_peak_usage() / 1048576;
			$sortcapy_perf_queries[] = $sortcapy_perf_wpdb->num_queries - $sortcapy_perf_q0;
			if ( '1' === ( $sortcapy_perf_options['flush'] ?? '' ) && class_exists( 'ActionScheduler_DataController' ) ) {
				// What `wp action-scheduler run` does every 50 actions: empty
				// WordPress' in-memory object cache and the query log.
				ActionScheduler_DataController::free_memory();
			}
			if ( 1 === count( $sortcapy_perf_batches ) || 0 === count( $sortcapy_perf_batches ) % 20 ) {
				WP_CLI::log( sprintf( 'Batch %d: %d objects in %.0f ms, %.1f MB peak, %d queries; %d/%d done.', count( $sortcapy_perf_batches ), $sortcapy_perf_job->handled() - $sortcapy_perf_done, end( $sortcapy_perf_batches ), end( $sortcapy_perf_memory ), end( $sortcapy_perf_queries ), $sortcapy_perf_job->handled(), $sortcapy_perf_job->total ) );
			}
			if ( ! $sortcapy_perf_paused && Job::RUNNING === $sortcapy_perf_job->status ) {
				// Pause, check nothing runs, resume.
				$sortcapy_perf_paused = true;
				$sortcapy_perf_jobs->pause( $sortcapy_perf_job->id );
				$sortcapy_perf_before = $sortcapy_perf_job->handled();
				$sortcapy_perf_after  = $sortcapy_perf_runner->run( $sortcapy_perf_job->id, BulkRunner::SCHEDULER_BUDGET );
				WP_CLI::log( sprintf( 'Paused: %s, %d objects handled meanwhile.', (string) $sortcapy_perf_after?->status, (int) $sortcapy_perf_after?->handled() - $sortcapy_perf_before ) );
				$sortcapy_perf_job = $sortcapy_perf_jobs->resume( $sortcapy_perf_job->id );
				if ( is_wp_error( $sortcapy_perf_job ) ) {
					WP_CLI::error( $sortcapy_perf_job->get_error_message() );
				}
			}
			if ( $sortcapy_perf_job->next_allowed_at > time() ) {
				sleep( max( 1, $sortcapy_perf_job->next_allowed_at - time() ) );
			}
		} while ( $sortcapy_perf_job->is_active() && microtime( true ) - $sortcapy_perf_start < $sortcapy_perf_max );
		$sortcapy_perf_seconds = microtime( true ) - $sortcapy_perf_start;
		if ( $sortcapy_perf_job->is_active() ) {
			// max_minutes reached: a sample of the rate, not the whole job.
			$sortcapy_perf_jobs->cancel( $sortcapy_perf_job->id );
		}
		$sortcapy_perf_summary = array(
			'status'          => $sortcapy_perf_job->status,
			'objects'         => $sortcapy_perf_job->handled(),
			'total'           => $sortcapy_perf_job->total,
			'seconds'         => round( $sortcapy_perf_seconds, 1 ),
			'objects_per_min' => round( $sortcapy_perf_job->handled() / max( 1, $sortcapy_perf_seconds ) * 60 ),
			'requests'        => (int) $GLOBALS['sortcapy_perf_http'],
			'batches'         => count( $sortcapy_perf_batches ),
			'batch_ms'        => sortcapy_perf_stats( $sortcapy_perf_batches ),
			'mem_start_mb'    => round( $sortcapy_perf_mem0, 1 ),
			'peak_mb_max'     => round( max( $sortcapy_perf_memory ), 1 ),
			'queries_mean'    => round( array_sum( $sortcapy_perf_queries ) / max( 1, count( $sortcapy_perf_queries ) ), 1 ),
			'queries_max'     => max( $sortcapy_perf_queries ),
		);
		WP_CLI::log( wp_json_encode( $sortcapy_perf_summary ) );
		sortcapy_perf_source( $sortcapy_perf_id, (bool) ( sortcapy_perf_state()['sources'][ $sortcapy_perf_id ] ?? false ) );
		break;

	case 'clean':
		$sortcapy_perf_state = sortcapy_perf_state();
		$sortcapy_perf_db    = $sortcapy_perf_wpdb;
		// Comments: the seeded ones and those posted by `realtime`.
		$sortcapy_perf_db->query( $sortcapy_perf_db->prepare( "DELETE m FROM {$sortcapy_perf_db->commentmeta} m INNER JOIN {$sortcapy_perf_db->comments} c ON c.comment_ID = m.comment_id WHERE c.comment_agent = %s", SORTCAPY_PERF_AGENT ) );
		$sortcapy_perf_comments = (int) $sortcapy_perf_db->query( $sortcapy_perf_db->prepare( "DELETE FROM {$sortcapy_perf_db->comments} WHERE comment_agent = %s", SORTCAPY_PERF_AGENT ) );
		// Posts, with their meta and terms.
		$sortcapy_perf_ids = array_map( 'intval', $sortcapy_perf_db->get_col( $sortcapy_perf_db->prepare( "SELECT post_id FROM {$sortcapy_perf_db->postmeta} WHERE meta_key = %s", SORTCAPY_PERF_META ) ) );
		foreach ( array_chunk( $sortcapy_perf_ids, 500 ) as $sortcapy_perf_chunk ) {
			$sortcapy_perf_in = implode( ',', $sortcapy_perf_chunk );
			$sortcapy_perf_db->query( "DELETE FROM {$sortcapy_perf_db->postmeta} WHERE post_id IN ( {$sortcapy_perf_in} )" );
			$sortcapy_perf_db->query( "DELETE FROM {$sortcapy_perf_db->term_relationships} WHERE object_id IN ( {$sortcapy_perf_in} )" );
			$sortcapy_perf_db->query( "DELETE FROM {$sortcapy_perf_db->comments} WHERE comment_post_ID IN ( {$sortcapy_perf_in} )" );
			$sortcapy_perf_db->query( "DELETE FROM {$sortcapy_perf_db->posts} WHERE ID IN ( {$sortcapy_perf_in} )" );
		}
		// Decisions and jobs created since `remember`, and their queued work.
		$sortcapy_perf_decisions = (int) $sortcapy_perf_db->query( $sortcapy_perf_db->prepare( 'DELETE FROM ' . Schema::decisions_table() . ' WHERE id > %d', (int) ( $sortcapy_perf_state['decision'] ?? PHP_INT_MAX ) ) );
		$sortcapy_perf_db->query( $sortcapy_perf_db->prepare( 'DELETE FROM ' . Schema::jobs_table() . ' WHERE id > %d', (int) ( $sortcapy_perf_state['job'] ?? PHP_INT_MAX ) ) );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), 'sortcapy-bulk' );
			as_unschedule_all_actions( 'sortcapy_classify' );
		}
		wp_update_comment_count_now( 0 );
		foreach ( (array) ( $sortcapy_perf_state['sources'] ?? array() ) as $sortcapy_perf_id => $sortcapy_perf_on ) {
			sortcapy_perf_source( (string) $sortcapy_perf_id, (bool) $sortcapy_perf_on );
		}
		if ( ! empty( $sortcapy_perf_state['mock_key'] ) ) {
			sortcapy_perf_get( ApiKeyStore::class )->delete( ProviderId::OpenRouter );
		}
		$sortcapy_perf_provider = ProviderId::tryFrom( (string) ( $sortcapy_perf_state['provider'] ?? '' ) );
		if ( null !== $sortcapy_perf_provider ) {
			sortcapy_perf_get( Settings::class )->update( $sortcapy_perf_provider );
		}
		sortcapy_perf_get( CircuitBreaker::class )->reset();
		delete_option( SORTCAPY_PERF_STATE );
		wp_cache_flush();
		WP_CLI::success( sprintf( 'Removed %d comments, %d posts and %d decisions; settings put back.', $sortcapy_perf_comments, count( $sortcapy_perf_ids ), $sortcapy_perf_decisions ) );
		break;

	default:
		WP_CLI::error( 'Usage: perf.php seed|realtime|bulk|clean [name=value …] (see the file header).' );
}//end switch
