<?php
/**
 * Limits and cache of the block editor suggestions.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Editor;

use DateTimeImmutable;
use SortCapy\Jev\Clock;

/**
 * Each click on "Suggest terms" spends the site's credit at the provider, so
 * the suggestions of the block editor panel (lot 20.4) are bounded:
 *
 * - per person: PER_USER requests every WINDOW seconds;
 * - per site: PER_DAY requests a day (site time zone);
 * - the same content asked again by the same person within CACHE_TTL seconds
 *   gets the same answer from a transient, without a request.
 *
 * The filter `sortcapy_editor_suggest_limits` changes the three numbers.
 * The counter of the day (requests, cost) is kept in one option: it is all
 * that is stored about the suggestions, with no text and no decision row.
 * The cache holds the answer (term IDs and probabilities) under a hash of the
 * request, never the text.
 */
final class SuggestLimits {

	/**
	 * Filter of the limits.
	 */
	public const FILTER = 'sortcapy_editor_suggest_limits';

	/**
	 * Option of the counter of the day.
	 */
	public const USAGE_OPTION = 'sortcapy_editor_usage';

	/**
	 * Requests per person in a window.
	 */
	public const PER_USER = 10;

	/**
	 * Window of PER_USER, in seconds.
	 */
	public const WINDOW = 600;

	/**
	 * Requests per site and per day.
	 */
	public const PER_DAY = 200;

	/**
	 * How long an answer is reused for the same content, in seconds.
	 */
	public const CACHE_TTL = 600;

	/**
	 * Prefix of the transients.
	 */
	private const PREFIX = 'sortcapy_editor_';

	/**
	 * Builds the service.
	 *
	 * @param Clock $clock Time source.
	 */
	public function __construct( private Clock $clock ) {
	}

	/**
	 * The limits, after the filter.
	 *
	 * @return array{per_user: int, window: int, per_day: int}
	 */
	public static function limits(): array {
		$defaults = array(
			'per_user' => self::PER_USER,
			'window'   => self::WINDOW,
			'per_day'  => self::PER_DAY,
		);
		/**
		 * Filters the limits of the block editor suggestions.
		 *
		 * @param array{per_user: int, window: int, per_day: int} $limits Requests per person in `window` seconds, requests per site and per day.
		 */
		$limits = apply_filters( 'sortcapy_editor_suggest_limits', $defaults );
		$limits = is_array( $limits ) ? $limits : array();
		$value  = static fn ( string $key ): int => isset( $limits[ $key ] ) && is_numeric( $limits[ $key ] ) ? max( 0, (int) $limits[ $key ] ) : $defaults[ $key ];
		return array(
			'per_user' => $value( 'per_user' ),
			'window'   => max( 1, $value( 'window' ) ),
			'per_day'  => $value( 'per_day' ),
		);
	}

	/**
	 * Seconds before this person may ask again, 0 when they may now.
	 *
	 * @param int $user_id User.
	 */
	public function wait( int $user_id ): int {
		$limits = self::limits();
		$now    = (int) $this->clock->now();

		if ( self::usage( $now )['calls'] >= $limits['per_day'] ) {
			return max( 1, self::tomorrow( $now ) - $now );
		}

		$calls = $this->recent( $user_id, $now, $limits['window'] );
		if ( count( $calls ) >= $limits['per_user'] ) {
			return array() === $calls ? $limits['window'] : max( 1, min( $calls ) + $limits['window'] - $now );
		}
		return 0;
	}

	/**
	 * Counts a request: for the person, and in the counter of the day.
	 *
	 * @param int $user_id    User.
	 * @param int $cost_nanos Cost of the request, in nanodollars.
	 */
	public function record( int $user_id, int $cost_nanos ): void {
		$limits  = self::limits();
		$now     = (int) $this->clock->now();
		$calls   = $this->recent( $user_id, $now, $limits['window'] );
		$calls[] = $now;
		set_transient( self::PREFIX . 'calls_' . $user_id, $calls, $limits['window'] );

		$usage = self::usage( $now );
		update_option(
			self::USAGE_OPTION,
			array(
				'date'       => self::day( $now ),
				'calls'      => $usage['calls'] + 1,
				'cost_nanos' => $usage['cost_nanos'] + max( 0, $cost_nanos ),
			),
			false
		);
	}

	/**
	 * The answer kept for this request, if any.
	 *
	 * @param string $key Key from key().
	 * @return array<string, mixed>|null
	 */
	public function cached( string $key ): ?array {
		$value = get_transient( self::PREFIX . $key );
		return is_array( $value ) ? $value : null;
	}

	/**
	 * Keeps an answer for CACHE_TTL seconds.
	 *
	 * @param string               $key    Key from key().
	 * @param array<string, mixed> $answer Answer (no text).
	 */
	public function remember( string $key, array $answer ): void {
		set_transient( self::PREFIX . $key, $answer, self::CACHE_TTL );
	}

	/**
	 * Cache key of a request: a hash of the person and everything sent.
	 *
	 * @param int          $user_id User.
	 * @param array<mixed> $parts   State, questions version, provider, model, images.
	 */
	public static function key( int $user_id, array $parts ): string {
		return 'c' . md5( $user_id . '|' . (string) wp_json_encode( $parts ) );
	}

	/**
	 * The counter of the day: requests and their cost.
	 *
	 * @param int|null $now Unix time (now when null).
	 * @return array{calls: int, cost_nanos: int}
	 */
	public static function usage( ?int $now = null ): array {
		$now    = $now ?? time();
		$stored = get_option( self::USAGE_OPTION );
		if ( ! is_array( $stored ) || ( $stored['date'] ?? '' ) !== self::day( $now ) ) {
			return array(
				'calls'      => 0,
				'cost_nanos' => 0,
			);
		}
		return array(
			'calls'      => max( 0, (int) ( $stored['calls'] ?? 0 ) ),
			'cost_nanos' => max( 0, (int) ( $stored['cost_nanos'] ?? 0 ) ),
		);
	}

	/**
	 * Description of the "Suggest in the editor" setting, with the counter of
	 * the day.
	 */
	public static function describe(): string {
		$limits = self::limits();
		$usage  = self::usage();
		return sprintf(
			/* translators: 1: requests per person, 2: minutes, 3: requests per day, 4: requests today, 5: their cost in US dollars. */
			__( 'A SortCapy panel next to Categories and Tags in the block editor: the author asks for terms while writing and adds them in one click, before publishing. Each click is one request to the model, at most %1$s per person every %2$s minutes and %3$s a day on this site; these requests are not counted in the statistics. Requests today: %4$s ($%5$s).', 'sortcapy' ),
			number_format_i18n( $limits['per_user'] ),
			number_format_i18n( (int) ceil( $limits['window'] / 60 ) ),
			number_format_i18n( $limits['per_day'] ),
			number_format_i18n( $usage['calls'] ),
			number_format_i18n( $usage['cost_nanos'] / 1e9, 4 )
		);
	}

	/**
	 * This person's requests still in the window.
	 *
	 * @param int $user_id User.
	 * @param int $now     Unix time.
	 * @param int $window  Seconds.
	 * @return list<int>
	 */
	private function recent( int $user_id, int $now, int $window ): array {
		$stored = get_transient( self::PREFIX . 'calls_' . $user_id );
		$calls  = array();
		foreach ( is_array( $stored ) ? $stored : array() as $time ) {
			if ( is_int( $time ) && $time > $now - $window && $time <= $now ) {
				$calls[] = $time;
			}
		}
		return $calls;
	}

	/**
	 * Date of a time in the site's time zone.
	 *
	 * @param int $now Unix time.
	 */
	private static function day( int $now ): string {
		return ( new DateTimeImmutable( '@' . $now ) )->setTimezone( wp_timezone() )->format( 'Y-m-d' );
	}

	/**
	 * Next midnight in the site's time zone.
	 *
	 * @param int $now Unix time.
	 */
	private static function tomorrow( int $now ): int {
		return ( new DateTimeImmutable( '@' . $now ) )->setTimezone( wp_timezone() )->modify( 'tomorrow' )->getTimestamp();
	}
}
