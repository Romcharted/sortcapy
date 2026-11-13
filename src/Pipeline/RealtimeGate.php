<?php
/**
 * One classification call.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Pipeline;

use InvalidArgumentException;
use SortCapy\Jev\Client;
use SortCapy\Jev\Clock;
use SortCapy\Jev\ErrorKind;
use SortCapy\Jev\JevException;
use SortCapy\Jev\QuestionSet;
use SortCapy\Jev\RequestOptions;
use SortCapy\Settings\Settings;
use SortCapy\Sources\Images\ImagePreparer;
use SortCapy\Sources\Images\SourceImages;
use SortCapy\Sources\Item;
use SortCapy\Sources\Source;
use SortCapy\Sources\SourceSettingsStore;

/**
 * Asks Jev about one item, on the model of Akismet: a short call while the
 * visitor waits, and on any failure a Decision::deferred() instead of an
 * exception, so that the Source falls back to its conservative value (hold).
 *
 * - Real time: one 2.5 s attempt, at most one quick retry, 3 s in total.
 * - Recheck (asynchronous): 10 s per attempt, two retries, 30 s in total.
 * - While the global circuit breaker is open, the client fails at once with
 *   circuit_open: no request is sent.
 * - The decision is memoised per item for the rest of the request: core
 *   applies pre_comment_approved twice for one comment (wp_allow_comment(),
 *   then wp_check_comment_data() again after wp_filter_comment()).
 */
final class RealtimeGate {

	/**
	 * Decisions made during this request, keyed by Source and state hash.
	 *
	 * @var array<string, Decision>
	 */
	private array $memo = array();

	/**
	 * Builds the gate.
	 *
	 * @param Client              $client   Jev client.
	 * @param Settings            $settings Provider, model and key.
	 * @param SourceSettingsStore $sources  Source settings.
	 * @param DecisionPolicy      $policy   Thresholds.
	 * @param Clock               $clock    Time source.
	 * @param SourceImages        $images   Images of an item (lot 20.3).
	 */
	public function __construct(
		private Client $client,
		private Settings $settings,
		private SourceSettingsStore $sources,
		private DecisionPolicy $policy,
		private Clock $clock,
		private SourceImages $images,
	) {
	}

	/**
	 * Whether a key is configured for the selected provider. Without one,
	 * Sources are inert: holding every comment of a site that never entered a
	 * key would be worse than doing nothing.
	 */
	public function is_configured(): bool {
		try {
			$this->settings->connection();
			return true;
		} catch ( JevException $error ) {
			return ErrorKind::NotConfigured !== $error->kind;
		}
	}

	/**
	 * Classifies an item. Null when no key is configured (nothing to do).
	 *
	 * @param Source              $source  Source.
	 * @param Item                $item    Item with a non-empty state.
	 * @param string              $context Decision::CONTEXT_REALTIME or CONTEXT_RECHECK.
	 * @param RequestOptions|null $options Timeouts, when the caller can wait longer than its context allows (a custom Source item sent through REST); null for those of the context.
	 */
	public function decide( Source $source, Item $item, string $context = Decision::CONTEXT_REALTIME, ?RequestOptions $options = null ): ?Decision {
		$key = $source->id() . ':' . $context . ':' . $item->hash();
		if ( isset( $this->memo[ $key ] ) ) {
			return $this->memo[ $key ];
		}

		$settings  = $this->sources->get( $source );
		$provider  = $this->settings->provider();
		$model     = $this->settings->model( $provider );
		$questions = $source->questions( $settings );
		$version   = self::prompt_version( $questions );

		try {
			$connection = $this->settings->connection();
		} catch ( JevException $error ) {
			if ( ErrorKind::NotConfigured === $error->kind ) {
				return null;
			}
			// The key exists but cannot be read (rotated salts): an outage.
			$this->memo[ $key ] = Decision::deferred( $error->kind->value, $version, $provider->value, $model, 0, $context );
			return $this->memo[ $key ];
		}

		// Images only when the item has some (the Source's option is on) and
		// the model reads them; otherwise the text goes alone (lot 20.3).
		$images = $this->images->prepare( $source, $item, $connection->model_profile );
		$sent   = $images->count();
		$note   = $images->note;

		$start = $this->clock->now();
		try {
			list( $result, $kept ) = $this->client->system_one_with_images( $connection, $item->state, $questions, $options ?? self::options( $context ), $images->images );
			if ( ! $kept && $sent > 0 ) {
				// The provider refused the images: the text went alone.
				$sent = 0;
				$note = ImagePreparer::SKIP_REJECTED;
			}
			$decision = $this->policy->decide( $result, $settings, $version, $provider->value, $this->elapsed( $start ), $context, $source );
		} catch ( JevException $error ) {
			$decision = ErrorKind::Blocked === $error->kind
				? Decision::blocked( $version, $provider->value, $model, $this->elapsed( $start ), $context )
				: Decision::deferred( $error->kind->value, $version, $provider->value, $model, $this->elapsed( $start ), $context );
		} catch ( InvalidArgumentException ) {
			$decision = Decision::deferred( 'invalid_request', $version, $provider->value, $model, $this->elapsed( $start ), $context );
		}

		$decision           = $decision->with_images( $sent, $note );
		$this->memo[ $key ] = $decision;
		return $decision;
	}

	/**
	 * Forgets memoised decisions (long-running processes, tests).
	 */
	public function reset(): void {
		$this->memo = array();
	}

	/**
	 * Timeouts of a context.
	 *
	 * @param string $context Context.
	 */
	public static function options( string $context ): RequestOptions {
		return Decision::CONTEXT_RECHECK === $context
			? new RequestOptions( timeout: 10.0, budget: 30.0, max_retries: 2 )
			: new RequestOptions( timeout: 2.5, budget: 3.0, max_retries: 1 );
	}

	/**
	 * First 12 hex digits of the SHA-256 of the questions as sent: changes
	 * whenever a category or its description changes, so feedback can be
	 * grouped by prompt.
	 *
	 * @param QuestionSet $questions Questions.
	 */
	public static function prompt_version( QuestionSet $questions ): string {
		return substr( hash( 'sha256', (string) wp_json_encode( $questions->to_wire(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ), 0, 12 );
	}

	/**
	 * Milliseconds since $start.
	 *
	 * @param float $start Start time.
	 */
	private function elapsed( float $start ): int {
		return (int) round( max( 0.0, $this->clock->now() - $start ) * 1000 );
	}
}
