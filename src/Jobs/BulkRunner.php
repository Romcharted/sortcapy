<?php
/**
 * Classifies one batch of a bulk job.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jobs;

use InvalidArgumentException;
use SortCapy\Db\DecisionRepository;
use SortCapy\Db\JobRepository;
use SortCapy\Db\MetaMirror;
use SortCapy\Jev\CircuitBreaker;
use SortCapy\Jev\Client;
use SortCapy\Jev\Clock;
use SortCapy\Jev\ErrorKind;
use SortCapy\Jev\JevException;
use SortCapy\Jev\ProviderId;
use SortCapy\Jev\RequestOptions;
use SortCapy\Jev\Result;
use SortCapy\Pipeline\Decision;
use SortCapy\Pipeline\DecisionPolicy;
use SortCapy\Pipeline\RealtimeGate;
use SortCapy\Review\ReviewGuard;
use SortCapy\Settings\Settings;
use SortCapy\Sources\BulkSelection;
use SortCapy\Sources\Images\ImagePreparer;
use SortCapy\Sources\Images\SourceImages;
use SortCapy\Sources\Item;
use SortCapy\Sources\Registry;
use SortCapy\Sources\SourceSettingsStore;

/**
 * One run handles at most one batch (batch_size objects) within a time
 * budget, under the job's lock, so the browser's tick and an Action
 * Scheduler batch never classify the same object twice:
 *
 * - the cursor moves after every object, and an object this job already
 *   stored a decision for is skipped (a run killed between the request and
 *   the cursor update does not pay twice);
 * - a rate limit (429, 529, or the circuit breaker opened by one) sets
 *   next_allowed_at from Retry-After (60 s by default) and halves the batch;
 * - a refused key (401, 402, 403), a missing one, or the circuit breaker
 *   opened by a refused key stops the job cleanly;
 * - content the provider declines to judge (safety filter, moderation) is
 *   recorded for review and the job moves on;
 * - a temporary error (5xx, timeout, network) waits 60 s and the object is
 *   tried again; an error the object itself causes (400, 422, unreadable
 *   answer) counts it as failed and moves on;
 * - five errors in a row stop the job, which can be resumed;
 * - with per_request above 1, consecutive objects share one request (see
 *   Pack); when that request fails because of its content, each object is
 *   sent again on its own, and an object whose answers are missing too.
 */
final class BulkRunner {

	/**
	 * Time budget of an Action Scheduler batch, in seconds (its runner stops
	 * after 30 s; one request may still take REQUEST_TIMEOUT after it).
	 */
	public const SCHEDULER_BUDGET = 15.0;

	/**
	 * Time budget of a tick from the browser, in seconds.
	 */
	public const TICK_BUDGET = 5.0;

	/**
	 * Timeout of one request, in seconds.
	 */
	public const REQUEST_TIMEOUT = 10.0;

	/**
	 * Default and largest batch size.
	 */
	public const BATCH_SIZE = 50;

	/**
	 * Smallest batch size after rate limits.
	 */
	public const MIN_BATCH_SIZE = 5;

	/**
	 * Errors in a row that stop the job.
	 */
	public const MAX_CONSECUTIVE_FAILURES = 5;

	/**
	 * Wait after a rate limit without Retry-After, or a temporary error.
	 */
	public const DEFAULT_WAIT = 60;

	/**
	 * Errors that stop the job: the key or the account must be fixed first.
	 */
	private const STOPPING = array( ErrorKind::Authentication, ErrorKind::PaymentRequired, ErrorKind::Forbidden, ErrorKind::NotFound, ErrorKind::NotConfigured, ErrorKind::KeyUnreadable );

	/**
	 * Errors that mean "slow down".
	 */
	private const THROTTLING = array( ErrorKind::RateLimited, ErrorKind::Overloaded, ErrorKind::CircuitOpen );

	/**
	 * Builds the runner.
	 *
	 * @param JobRepository       $jobs      Jobs.
	 * @param Registry            $registry  Sources.
	 * @param SourceSettingsStore $sources   Source settings.
	 * @param Settings            $settings  Provider settings.
	 * @param Client              $client    Jev client.
	 * @param DecisionPolicy      $policy    Thresholds.
	 * @param DecisionRepository  $decisions Decisions.
	 * @param MetaMirror          $meta      Meta mirror.
	 * @param ReviewGuard         $guard     Raised while a Source acts.
	 * @param CircuitBreaker      $breaker   Circuit breaker.
	 * @param Clock               $clock     Clock.
	 * @param SourceImages        $images    Images of an item (lot 20.3).
	 */
	public function __construct(
		private JobRepository $jobs,
		private Registry $registry,
		private SourceSettingsStore $sources,
		private Settings $settings,
		private Client $client,
		private DecisionPolicy $policy,
		private DecisionRepository $decisions,
		private MetaMirror $meta,
		private ReviewGuard $guard,
		private CircuitBreaker $breaker,
		private Clock $clock,
		private SourceImages $images,
	) {
	}

	/**
	 * Request options of a bulk request: no retry inside the request, the
	 * job waits and tries again itself.
	 */
	public static function options(): RequestOptions {
		return new RequestOptions( timeout: self::REQUEST_TIMEOUT, budget: self::REQUEST_TIMEOUT + 0.5, max_retries: 0 );
	}

	/**
	 * Runs one batch if the job is running, due and not locked.
	 *
	 * @param int   $job_id Job identifier.
	 * @param float $budget Seconds after which no new object is started.
	 * @return Job|null The job afterwards.
	 */
	public function run( int $job_id, float $budget ): ?Job {
		$job = $this->jobs->get( $job_id );
		$now = (int) $this->clock->now();
		if ( null === $job || Job::RUNNING !== $job->status || $job->next_allowed_at > $now ) {
			return $job;
		}

		$token = $this->jobs->lock( $job_id, $now, $now + (int) ceil( $budget + self::REQUEST_TIMEOUT + 5 ) );
		if ( null === $token ) {
			return $job;
		}
		try {
			$this->batch( $job, $budget );
		} finally {
			$this->jobs->unlock( $job_id, $token );
		}
		return $this->jobs->get( $job_id );
	}

	/**
	 * Classifies the next objects of a job.
	 *
	 * @param Job   $job    Job, running and locked.
	 * @param float $budget Time budget.
	 */
	private function batch( Job $job, float $budget ): void {
		$source = $this->registry->get( $job->source );
		if ( null === $source || ! $this->registry->is_available( $source ) || array() === $source->bulk_statuses() ) {
			$this->jobs->set_status( $job->id, Job::FAILED, 'source_unavailable' );
			return;
		}
		try {
			$connection = $this->settings->connection();
		} catch ( JevException $error ) {
			$this->jobs->set_status( $job->id, Job::FAILED, $error->kind->value );
			return;
		}

		$settings  = $this->sources->get( $source );
		$questions = $source->questions( $settings );
		$version   = RealtimeGate::prompt_version( $questions );
		$provider  = $this->settings->provider()->value;
		$price     = $this->settings->price() * 1000;
		$type      = $source->object_type();
		$selection = BulkSelection::from_array( $job->selection, $source->bulk_statuses() );

		$ids = $source->bulk_ids( $selection, $job->last_id, $job->batch_size );
		if ( array() === $ids ) {
			$this->jobs->set_status( $job->id, Job::DONE, null, array( Job::RUNNING ) );
			return;
		}

		// A generative connector reads one object per request (Pack is Jev's format).
		// Images go with one object at a time (lot 20.3).
		$with_images = $this->images->wanted( $source ) && $connection->model_profile->images->sends();
		$per_request = ProviderId::WpAiClient === $connection->profile->id || $with_images ? 1 : max( 1, min( Pack::MAX_ITEMS, $job->per_request ) );
		$max_bytes   = Pack::max_bytes( $connection->model_profile );
		$clean       = true;

		// Stores the decision about one object and moves the cursor past it.
		$store = function ( int $id, Item $item, Result $result, int $latency, int $images = 0, ?string $note = null ) use ( $job, $source, $settings, $version, $provider, $price, $type ): void {
			$decision    = $this->policy->decide( $result, $settings, $version, $provider, $latency, Decision::CONTEXT_BULK, $source )->with_images( $images, $note );
			$action      = $this->guard->run( static fn (): ?string => $source->apply_bulk( $decision, $item ) );
			$decision_id = $this->decisions->insert( $source->id(), $type, $id, $item->hash(), $decision, $action, $job->id );
			$this->meta->write( $type, $id, $decision_id, $decision, $action );
			$this->jobs->advance( $job->id, $id, JobRepository::PROCESSED, $result->usage->input_tokens, DecisionRepository::nanos( $result->usage->cost, $result->usage->input_tokens, $price ) );
		};

		// Content the provider declined to judge: a person decides, from the
		// review queue, and the job moves on.
		$blocked = function ( int $id, Item $item, int $latency ) use ( $job, $source, $version, $provider, $type, $connection ): void {
			$decision    = Decision::blocked( $version, $provider, $connection->model, $latency, Decision::CONTEXT_BULK );
			$action      = $this->guard->run( static fn (): ?string => $source->apply_bulk( $decision, $item ) );
			$decision_id = $this->decisions->insert( $source->id(), $type, $id, $item->hash(), $decision, $action, $job->id );
			$this->meta->write( $type, $id, $decision_id, $decision, $action );
			$this->jobs->advance( $job->id, $id, JobRepository::PROCESSED );
		};

		// Classifies one object on its own. False when the batch must stop.
		$single = function ( int $id, Item $item ) use ( $job, $source, $connection, $questions, $store, $blocked, &$clean ): bool {
			$images = $this->images->prepare( $source, $item, $connection->model_profile );
			$count  = $images->count();
			$note   = $images->note;
			$sent   = $this->clock->now();
			try {
				list( $result, $kept ) = $this->client->system_one_with_images( $connection, $item->state, $questions, self::options(), $images->images );
				if ( ! $kept && $count > 0 ) {
					// The provider refused the images: the text went alone.
					$count = 0;
					$note  = ImagePreparer::SKIP_REJECTED;
				}
			} catch ( JevException $error ) {
				if ( ErrorKind::Blocked === $error->kind ) {
					$blocked( $id, $item, $this->elapsed( $sent ) );
					return true;
				}
				$clean = false;
				return $this->failed( $job, $id, $error->kind, $error->retry_after );
			} catch ( InvalidArgumentException ) {
				$clean = false;
				return $this->failed( $job, $id, ErrorKind::Validation, null );
			}//end try
			$store( $id, $item, $result, $this->elapsed( $sent ), $count, $note );
			return true;
		};

		$start    = $this->clock->now();
		$position = 0;
		$count    = count( $ids );
		while ( $position < $count ) {
			if ( $position > 0 ) {
				if ( $this->clock->now() - $start >= $budget ) {
					return;
				}
				// Pause and cancel take effect between two requests.
				$current = $this->jobs->get( $job->id );
				if ( null === $current || Job::RUNNING !== $current->status ) {
					return;
				}
			}

			// The next objects, up to per_request of them to send (and the
			// skipped ones in between), in the order of the cursor.
			$chunk   = array();
			$sending = array();
			$queued  = 0;
			$bytes   = 0;
			while ( $position < $count && $queued < $per_request ) {
				$id   = $ids[ $position ];
				$item = $this->decisions->exists_for_job( $job->id, $type, $id ) ? null : $source->load( $id );
				$item = null !== $item && $with_images ? $this->images->attach( $source, $item ) : $item;
				if ( null === $item || array() === $item->state ) {
					$chunk[] = array( $id, null );
					++$position;
					continue;
				}
				$size = Pack::size( $item->state );
				if ( array() !== $sending && $bytes + $size > $max_bytes ) {
					break;
				}
				$chunk[]   = array( $id, $item );
				$sending[] = $item;
				$bytes    += $size;
				++$queued;
				++$position;
			}

			// Several objects: one request, its answers split back.
			$results = array();
			$latency = 0;
			if ( count( $sending ) > 1 ) {
				$sent = $this->clock->now();
				try {
					$packed  = $this->client->system_one( $connection, Pack::state( array_map( static fn ( Item $item ): array => $item->state, $sending ) ), Pack::questions( $questions, count( $sending ) ), self::options() );
					$latency = $this->elapsed( $sent );
					foreach ( Pack::split( $packed, $questions, count( $sending ) ) as $index => $result ) {
						if ( null !== $result ) {
							$results[ spl_object_id( $sending[ $index ] ) ] = $result;
						}
					}
				} catch ( JevException $error ) {
					if ( ! self::item_error( $error->kind ) ) {
						$clean = false;
						$this->failed( $job, (int) $chunk[0][0], $error->kind, $error->retry_after );
						return;
					}
					// An error one of the objects causes: each is sent on its own below.
				} catch ( InvalidArgumentException ) {
					// Same: each object is sent on its own.
					$results = array();
				}//end try
			}//end if

			foreach ( $chunk as list( $id, $item ) ) {
				if ( null === $item ) {
					$this->jobs->advance( $job->id, $id, JobRepository::SKIPPED );
					continue;
				}
				$result = $results[ spl_object_id( $item ) ] ?? null;
				if ( null !== $result ) {
					$store( $id, $item, $result, $latency );
					continue;
				}
				if ( ! $single( $id, $item ) ) {
					return;
				}
			}
		}//end while

		if ( $clean && $job->batch_size < self::BATCH_SIZE ) {
			// A whole batch without error: speed up again after a rate limit.
			$this->jobs->set_batch_size( $job->id, min( self::BATCH_SIZE, $job->batch_size * 2 ) );
		}
		if ( count( $ids ) < $job->batch_size ) {
			$this->jobs->set_status( $job->id, Job::DONE, null, array( Job::RUNNING ) );
		}
	}

	/**
	 * Milliseconds since a moment of the clock.
	 *
	 * @param float $since Clock time.
	 */
	private function elapsed( float $since ): int {
		return (int) round( max( 0.0, $this->clock->now() - $since ) * 1000 );
	}

	/**
	 * Whether an error comes from the request itself (400, 422, an unreadable
	 * answer…) rather than from the key, the provider or the rate limits.
	 *
	 * @param ErrorKind $kind Error kind.
	 */
	private static function item_error( ErrorKind $kind ): bool {
		return ! in_array( $kind, self::STOPPING, true ) && ! in_array( $kind, self::THROTTLING, true ) && ! ErrorKind::is_transient( $kind );
	}

	/**
	 * Handles a request that failed.
	 *
	 * @param Job        $job         Job.
	 * @param int        $object_id   Object.
	 * @param ErrorKind  $kind        Error kind.
	 * @param float|null $retry_after Seconds the provider asked to wait.
	 * @return bool Whether the batch may go on with the next object.
	 */
	private function failed( Job $job, int $object_id, ErrorKind $kind, ?float $retry_after ): bool {
		$now = (int) $this->clock->now();

		if ( ErrorKind::CircuitOpen === $kind && $this->breaker->is_key_refused() ) {
			// Paused because the key was refused: waiting would not help.
			$kind = $this->breaker->reason() ?? $kind;
		}

		if ( in_array( $kind, self::STOPPING, true ) ) {
			$this->jobs->set_status( $job->id, Job::FAILED, $kind->value );
			return false;
		}

		if ( in_array( $kind, self::THROTTLING, true ) ) {
			$wait = $retry_after ?? ( $this->breaker->remaining() > 0 ? $this->breaker->remaining() : self::DEFAULT_WAIT );
			$this->jobs->throttle( $job->id, $now + max( 1, (int) ceil( $wait ) ), max( self::MIN_BATCH_SIZE, intdiv( $job->batch_size, 2 ) ), $kind->value );
			return false;
		}

		if ( ErrorKind::is_transient( $kind ) ) {
			// The object is tried again after the wait: nothing is lost.
			$failures = $this->jobs->throttle( $job->id, $now + self::DEFAULT_WAIT, $job->batch_size, $kind->value, true );
			if ( $failures >= self::MAX_CONSECUTIVE_FAILURES ) {
				$this->jobs->set_status( $job->id, Job::FAILED, $kind->value );
			}
			return false;
		}

		// The object itself cannot be classified: count it and move on.
		$this->jobs->advance( $job->id, $object_id, JobRepository::FAILED, 0, 0, $kind->value );
		$current = $this->jobs->get( $job->id );
		if ( null !== $current && $current->consecutive_failures >= self::MAX_CONSECUTIVE_FAILURES ) {
			$this->jobs->set_status( $job->id, Job::FAILED, $kind->value );
			return false;
		}
		return true;
	}
}
