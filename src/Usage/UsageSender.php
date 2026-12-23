<?php
/**
 * Weekly send of the anonymous usage statistics.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Usage;

use SortCapy\Jev\Clock;
use SortCapy\Pipeline\Scheduler;
use SortCapy\Plugin;

/**
 * Nothing leaves the site without consent, checked when the send is planned
 * and again when it runs. The first summary goes one day after the consent
 * (time to change one's mind and to finish the setup), then one a week. A
 * failed send is dropped: neither retried nor reported.
 */
final class UsageSender {

	public const HOOK = 'sortcapy_usage_send';

	/**
	 * SortCapy's website, which counts the summaries without recording who
	 * sent them (see its privacy page).
	 */
	public const ENDPOINT = 'https://sortcapy.romain-sonnet.fr/plugin/usage';

	/**
	 * Identifier of the statistics on SortCapy's side, the same for every
	 * site. Empty: nothing is sent.
	 */
	public const COLLECTION = '';

	/**
	 * Environments whose figures mean nothing.
	 */
	private const IGNORED_ENVIRONMENTS = array( 'local', 'development' );

	/**
	 * Builds the sender.
	 *
	 * @param UsageStore  $store       Consent.
	 * @param UsageReport $report      Content.
	 * @param Clock       $clock       Clock.
	 * @param string      $collection  Identifier of the statistics.
	 * @param string|null $environment Environment type, null for WordPress' own.
	 */
	public function __construct(
		private UsageStore $store,
		private UsageReport $report,
		private Clock $clock,
		private string $collection = self::COLLECTION,
		private ?string $environment = null,
	) {
	}

	/**
	 * Whether a summary may leave this site.
	 */
	public function allowed(): bool {
		return $this->store->enabled()
			&& '' !== $this->collection
			&& ! in_array( $this->environment ?? wp_get_environment_type(), self::IGNORED_ENVIRONMENTS, true );
	}

	/**
	 * Follows the consent: plans the first send, or removes what is planned.
	 */
	public function follow_consent(): void {
		if ( ! $this->allowed() ) {
			self::unschedule();
			return;
		}
		$this->ensure_scheduled();
	}

	/**
	 * Plans a send when the site agreed and none is planned.
	 */
	public function ensure_scheduled(): void {
		if ( ! $this->allowed() ) {
			return;
		}
		$planned = Scheduler::action_scheduler_ready()
			? as_has_scheduled_action( self::HOOK, array(), Plugin::ACTION_GROUP )
			: false !== wp_next_scheduled( self::HOOK );
		if ( ! $planned ) {
			$this->plan( DAY_IN_SECONDS );
		}
	}

	/**
	 * Background action: sends this week's summary and plans the next one.
	 */
	public function run(): void {
		if ( ! $this->allowed() ) {
			return;
		}
		$this->plan( WEEK_IN_SECONDS );
		wp_remote_post(
			self::ENDPOINT,
			array(
				'timeout'     => 5,
				'redirection' => 0,
				// WordPress' own user agent contains the address of the site.
				'user-agent'  => 'SortCapy',
				'headers'     => array( 'Content-Type' => 'application/json' ),
				'body'        => (string) wp_json_encode( $this->payload() ),
			)
		);
	}

	/**
	 * The whole body of the request, as shown by "See what is sent".
	 *
	 * @return array{type: string, payload: array<string, mixed>}
	 */
	public function payload(): array {
		return array(
			'type'    => 'event',
			'payload' => array(
				'website'  => $this->collection,
				'hostname' => 'sortcapy-plugin',
				'url'      => '/weekly-summary',
				'name'     => 'weekly-summary',
				'data'     => $this->report->data(),
			),
		);
	}

	/**
	 * Removes what is planned (refusal, deactivation).
	 */
	public static function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) && Scheduler::action_scheduler_ready() ) {
			as_unschedule_all_actions( self::HOOK, array(), Plugin::ACTION_GROUP );
		}
		wp_unschedule_hook( self::HOOK );
	}

	/**
	 * Plans the next send in place of any pending one.
	 *
	 * @param int $delay Seconds from now.
	 */
	private function plan( int $delay ): void {
		self::unschedule();
		$when = (int) $this->clock->now() + $delay;
		if ( Scheduler::action_scheduler_ready() ) {
			as_schedule_single_action( $when, self::HOOK, array(), Plugin::ACTION_GROUP );
			return;
		}
		wp_schedule_single_event( $when, self::HOOK );
	}
}
