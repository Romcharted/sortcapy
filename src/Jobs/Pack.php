<?php
/**
 * Several objects in one Jev request.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jobs;

use SortCapy\Jev\Model;
use SortCapy\Jev\ProviderProfiles;
use SortCapy\Jev\QuestionSet;
use SortCapy\Jev\Result;
use SortCapy\Jev\Usage;

/**
 * Packs the states of several objects into one request, with the Source's
 * questions asked once per object, then splits the answers back.
 *
 * Jev bills a fixed part on every request (about 270 tokens) and each
 * question (about 90 tokens for a choice of four), while the state is read
 * once per request. Asking about 5 posts in one request used 36 % fewer
 * tokens than 5 requests, 10 posts 42 % fewer, with the same answers (real
 * test on 40 posts, 2026-11-07).
 *
 * - The state is `{ ...fields shared by every object, items: [ { id: "i1",
 *   ... }, ... ] }`: identical scalar fields (type, site_language…) are sent
 *   once.
 * - Question `q` of object `n` becomes `i{n}_{k}` (k: its position), and its
 *   instructions start by naming the object to look at.
 * - Tokens and cost are shared equally between the objects.
 */
final class Pack {

	/**
	 * Most objects in one request.
	 */
	public const MAX_ITEMS = 10;

	/**
	 * Most bytes of JSON states in one request to Jev. Jev reads at most 32k
	 * tokens per question (the whole state plus that question); 30 000 bytes
	 * stay below it in every language (English: about 0.22 token per byte,
	 * Chinese and Japanese: about 0.34, three bytes per character). An object
	 * larger than this is sent on its own. Other models: max_bytes().
	 */
	public const MAX_BYTES = ProviderProfiles::JEV_TEXT_LIMIT;

	/**
	 * Most bytes of JSON states in one request to a model: its text limit,
	 * which keeps the same margin under its context window.
	 *
	 * @param Model $model Model.
	 */
	public static function max_bytes( Model $model ): int {
		return $model->text_limit;
	}

	/**
	 * Size of a state, as counted against MAX_BYTES.
	 *
	 * @param array<string, mixed> $state State.
	 */
	public static function size( array $state ): int {
		return strlen( (string) wp_json_encode( $state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
	}

	/**
	 * Identifier of the n-th object (from 1).
	 *
	 * @param int $n Position.
	 */
	public static function item_id( int $n ): string {
		return 'i' . $n;
	}

	/**
	 * The state of a request about several objects.
	 *
	 * @param list<array<string, mixed>> $states States, in order.
	 * @return array<string, mixed>
	 */
	public static function state( array $states ): array {
		$shared = array();
		$first  = $states[0] ?? array();
		foreach ( $first as $key => $value ) {
			if ( 'items' === $key || ! is_scalar( $value ) ) {
				continue;
			}
			$everywhere = true;
			foreach ( $states as $state ) {
				if ( ! array_key_exists( $key, $state ) || $state[ $key ] !== $value ) {
					$everywhere = false;
					break;
				}
			}
			if ( $everywhere ) {
				$shared[ $key ] = $value;
			}
		}

		$items = array();
		foreach ( $states as $index => $state ) {
			$items[] = array( 'id' => self::item_id( $index + 1 ) ) + array_diff_key( $state, $shared );
		}
		return $shared + array( 'items' => $items );
	}

	/**
	 * The Source's questions, asked about each of `count` objects.
	 *
	 * @param QuestionSet $questions Questions about one object.
	 * @param int         $count     Objects.
	 */
	public static function questions( QuestionSet $questions, int $count ): QuestionSet {
		$packed = new QuestionSet();
		for ( $n = 1; $n <= $count; ++$n ) {
			$prefix = sprintf( 'The state lists several items under "items". Answer only about the item whose id is "%s" and ignore the others. ', self::item_id( $n ) );
			$k      = 0;
			foreach ( $questions->all() as $question ) {
				$packed->add( self::question_id( $n, $k ), $question->with_instructions( $prefix . $question->instructions ) );
				++$k;
			}
		}
		return $packed;
	}

	/**
	 * One result per object, null for an object whose answers are missing.
	 *
	 * @param Result      $result    Result of the packed request.
	 * @param QuestionSet $questions Questions about one object.
	 * @param int         $count     Objects.
	 * @return list<Result|null>
	 */
	public static function split( Result $result, QuestionSet $questions, int $count ): array {
		$input  = $result->usage->input_tokens;
		$output = $result->usage->output_tokens;
		$split  = array();
		for ( $n = 1; $n <= $count; ++$n ) {
			$answers = array();
			$k       = 0;
			foreach ( array_keys( $questions->all() ) as $id ) {
				$answer = $result->answer( self::question_id( $n, $k ) );
				if ( null === $answer ) {
					$answers = null;
					break;
				}
				$answers[ $id ] = $answer;
				++$k;
			}
			if ( null === $answers ) {
				$split[] = null;
				continue;
			}
			// The first object takes the remainder, so the sum stays exact.
			$usage   = new Usage(
				intdiv( $input, $count ) + ( 1 === $n ? $input % $count : 0 ),
				intdiv( $output, $count ) + ( 1 === $n ? $output % $count : 0 ),
				null === $result->usage->cost ? null : $result->usage->cost / $count
			);
			$split[] = new Result( $result->model, $answers, $usage );
		}//end for
		return $split;
	}

	/**
	 * Identifier of question k (from 0) about object n (from 1).
	 *
	 * @param int $n Object.
	 * @param int $k Question.
	 */
	private static function question_id( int $n, int $k ): string {
		return self::item_id( $n ) . '_' . $k;
	}
}
