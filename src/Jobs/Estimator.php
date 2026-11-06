<?php
/**
 * Estimates the cost of a bulk job.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jobs;

use InvalidArgumentException;
use SortCapy\Jev\Client;
use SortCapy\Jev\ErrorKind;
use SortCapy\Jev\JevException;
use SortCapy\Settings\Settings;
use SortCapy\Sources\BulkSelection;
use SortCapy\Sources\Source;
use SortCapy\Sources\SourceSettingsStore;

/**
 * No provider publishes a tokenizer or a counting endpoint for Jev, so the
 * estimate is measured: count the selection, send a sample of it (at most
 * SAMPLE_SIZE objects, spread evenly over the selection), and multiply the
 * mean input tokens per request by the count and the unit price.
 *
 * The range is ±25 %, wider when the sample varies a lot (two standard
 * errors of the mean). The sample's answers are not stored: estimating
 * changes nothing on the site; the job classifies those objects again.
 */
final class Estimator {

	/**
	 * Most objects sent to measure the cost.
	 */
	public const SAMPLE_SIZE = 25;

	/**
	 * Smallest relative margin of the range.
	 */
	public const MIN_MARGIN = 0.25;

	/**
	 * Largest relative margin of the range.
	 */
	public const MAX_MARGIN = 1.0;

	/**
	 * Identifiers read per query while picking the sample.
	 */
	private const CHUNK = 1000;

	/**
	 * Most identifiers walked to pick the sample (a huge selection is sampled
	 * from its first part).
	 */
	private const MAX_SCAN = 50000;

	/**
	 * Builds the estimator.
	 *
	 * @param Settings            $settings Provider settings.
	 * @param SourceSettingsStore $sources  Source settings.
	 * @param Client              $client   Jev client.
	 */
	public function __construct(
		private Settings $settings,
		private SourceSettingsStore $sources,
		private Client $client,
	) {
	}

	/**
	 * Estimates the cost of classifying a selection.
	 *
	 * @param Source        $source    Source.
	 * @param BulkSelection $selection Selection.
	 * @throws JevException When no key is configured or the provider refuses the key.
	 */
	public function estimate( Source $source, BulkSelection $selection ): Estimate {
		$price = $this->settings->price();
		$count = $source->bulk_count( $selection );
		if ( 0 === $count ) {
			return new Estimate( 0, 0, 0.0, 0, 0, self::MIN_MARGIN, $price );
		}

		$connection = $this->settings->connection();
		$questions  = $source->questions( $this->sources->get( $source ) );
		$tokens     = array();
		$nanos      = 0;
		$error      = '';
		foreach ( $this->sample_ids( $source, $selection, $count ) as $id ) {
			$item = $source->load( $id );
			if ( null === $item || array() === $item->state ) {
				continue;
			}
			try {
				$result   = $this->client->system_one( $connection, $item->state, $questions, BulkRunner::options() );
				$tokens[] = $result->usage->input_tokens;
				$nanos   += (int) round( null !== $result->usage->cost ? $result->usage->cost * 1e9 : $result->usage->input_tokens * $price * 1000 );
			} catch ( JevException $exception ) {
				if ( in_array( $exception->kind, array( ErrorKind::Authentication, ErrorKind::PaymentRequired, ErrorKind::Forbidden, ErrorKind::NotFound ), true ) ) {
					throw $exception;
				}
				$error = $exception->kind->value;
				if ( ErrorKind::is_transient( $exception->kind ) || ErrorKind::CircuitOpen === $exception->kind ) {
					break;
				}
			} catch ( InvalidArgumentException ) {
				$error = ErrorKind::Validation->value;
			}//end try
		}//end foreach

		return self::from_sample( $count, $tokens, $price, $nanos, array() === $tokens ? ( '' === $error ? 'empty_sample' : $error ) : '' );
	}

	/**
	 * The range from a measured sample.
	 *
	 * @param int    $count  Objects selected.
	 * @param int[]  $tokens Input tokens of each sampled request.
	 * @param float  $price  USD per million input tokens.
	 * @param int    $nanos  What the sample cost.
	 * @param string $error  Why the sample is empty, if it is.
	 */
	public static function from_sample( int $count, array $tokens, float $price, int $nanos = 0, string $error = '' ): Estimate {
		$n = count( $tokens );
		if ( 0 === $n ) {
			return new Estimate( $count, 0, 0.0, 0, 0, self::MAX_MARGIN, $price, $nanos, $error );
		}
		$mean     = array_sum( $tokens ) / $n;
		$variance = 0.0;
		foreach ( $tokens as $value ) {
			$variance += ( $value - $mean ) ** 2;
		}
		$deviation = $n > 1 ? sqrt( $variance / ( $n - 1 ) ) : 0.0;
		$margin    = $mean > 0 ? max( self::MIN_MARGIN, min( self::MAX_MARGIN, 2 * $deviation / ( $mean * sqrt( $n ) ) ) ) : self::MIN_MARGIN;
		$central   = $mean * $count * $price * 1000;

		return new Estimate( $count, $n, $mean, (int) floor( $central * ( 1 - $margin ) ), (int) ceil( $central * ( 1 + $margin ) ), $margin, $price, $nanos );
	}

	/**
	 * Identifiers of the sample: every k-th selected object, so short and
	 * long, old and new content are all represented (deterministic, unlike a
	 * random draw, so an estimate can be checked).
	 *
	 * @param Source        $source    Source.
	 * @param BulkSelection $selection Selection.
	 * @param int           $count     Objects selected.
	 * @return list<int>
	 */
	private function sample_ids( Source $source, BulkSelection $selection, int $count ): array {
		$stride  = max( 1, intdiv( min( $count, self::MAX_SCAN ), self::SAMPLE_SIZE ) );
		$picked  = array();
		$index   = 0;
		$after   = 0;
		$scanned = 0;
		$size    = 0;
		while ( $size < self::SAMPLE_SIZE && $scanned < self::MAX_SCAN ) {
			$ids = $source->bulk_ids( $selection, $after, self::CHUNK );
			if ( array() === $ids ) {
				break;
			}
			foreach ( $ids as $id ) {
				if ( 0 === $index % $stride && $size < self::SAMPLE_SIZE ) {
					$picked[] = $id;
					++$size;
				}
				++$index;
			}
			$scanned += count( $ids );
			$after    = (int) end( $ids );
		}
		return $picked;
	}
}
