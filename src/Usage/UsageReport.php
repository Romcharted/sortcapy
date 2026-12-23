<?php
/**
 * Content of the anonymous usage statistics.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Usage;

use SortCapy\Admin\Onboarding;
use SortCapy\Db\FeedbackRepository;
use SortCapy\Db\JobRepository;
use SortCapy\Db\Schema;
use SortCapy\Digest\DigestStore;
use SortCapy\Jev\Clock;
use SortCapy\Settings\ApiKeyStore;
use SortCapy\Settings\Settings;
use SortCapy\Sources\Custom\CustomSource;
use SortCapy\Sources\Registry;
use SortCapy\Sources\SourceSettingsStore;

/**
 * What one weekly summary says: versions, what is turned on, and counts as
 * ranges. Never a text, a name, an address, a key, nor anything that tells
 * which site it comes from or links one week to the next.
 */
final class UsageReport {

	/**
	 * Days counted.
	 */
	public const DAYS = 7;

	/**
	 * Upper bound of each range of a count.
	 */
	private const RANGES = array( 100, 1000, 10000 );

	/**
	 * Builds the report.
	 *
	 * @param UsageStore          $store      Consent and answer.
	 * @param Onboarding          $onboarding Setup assistant.
	 * @param ApiKeyStore         $keys       Keys: only whether there is one.
	 * @param Settings            $settings   Provider, model, shadow model.
	 * @param Registry            $registry   Integrations.
	 * @param SourceSettingsStore $sources    Which ones are on.
	 * @param JobRepository       $jobs       Bulk jobs.
	 * @param DigestStore         $digest     Weekly summary e-mail.
	 * @param Clock               $clock      Clock.
	 */
	public function __construct(
		private UsageStore $store,
		private Onboarding $onboarding,
		private ApiKeyStore $keys,
		private Settings $settings,
		private Registry $registry,
		private SourceSettingsStore $sources,
		private JobRepository $jobs,
		private DigestStore $digest,
		private Clock $clock,
	) {
	}

	/**
	 * The figures, exactly as they are sent.
	 *
	 * @return array<string, bool|int|string>
	 */
	public function data(): array {
		$connector = Settings::connector_selected();
		$has_key   = $this->keys->any();
		$data      = array(
			'sortcapy'  => SORTCAPY_VERSION,
			'wordpress' => self::short_version( wp_get_wp_version() ),
			'php'       => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
			'language'  => get_locale(),
			'assistant' => $this->onboarding->status(),
			'key'       => $has_key,
		);
		if ( '' !== $this->store->heard() ) {
			$data['heard'] = $this->store->heard();
		}
		if ( $connector ) {
			$data['provider'] = 'wordpress_connector';
		} elseif ( $has_key ) {
			$data['provider'] = $this->settings->provider()->value;
			$data['model']    = $this->settings->model( $this->settings->provider() );
		}

		$others = 0;
		foreach ( $this->registry->all() as $source ) {
			if ( ! $this->registry->is_available( $source ) || ! $this->sources->get( $source )->enabled ) {
				continue;
			}
			// The name of an integration made on or for this site could tell which site it is.
			if ( $source instanceof CustomSource || ! str_starts_with( $source::class, 'SortCapy\\Sources\\' ) ) {
				++$others;
				continue;
			}
			$data[ 'integration_' . $source->id() ] = true;
		}
		$data['integrations_custom'] = $others;
		$data['bulk']                = array() !== $this->jobs->latest( 1 );
		$data['shadow_model']        = $this->settings->shadow()->enabled;
		$data['weekly_email']        = $this->digest->get()->enabled;
		$data['decisions_7_days']    = self::range( $this->decisions() );
		$data['corrections_7_days']  = self::range( $this->corrections() );
		return $data;
	}

	/**
	 * A count as a range, such as "1-100".
	 *
	 * @param int $count Count.
	 */
	public static function range( int $count ): string {
		if ( $count <= 0 ) {
			return '0';
		}
		$from = 1;
		foreach ( self::RANGES as $to ) {
			if ( $count <= $to ) {
				return $from . '-' . $to;
			}
			$from = $to + 1;
		}
		return $from . '+';
	}

	/**
	 * Major and minor numbers of a version: "7.2" for "7.2.1-RC1".
	 *
	 * @param string $version Version.
	 */
	public static function short_version( string $version ): string {
		return 1 === preg_match( '/^\d+\.\d+/', $version, $matches ) ? $matches[0] : 'unknown';
	}

	/**
	 * Decisions of the last days.
	 */
	private function decisions(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table, once a week.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE created_at >= %s', Schema::decisions_table(), $this->since() ) );
	}

	/**
	 * Corrections of the last days, on a SortCapy page or by a change of
	 * status in WordPress.
	 */
	private function corrections(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table, once a week.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE created_at >= %s AND feedback_type IN (%s, %s)', Schema::feedback_table(), $this->since(), FeedbackRepository::CORRECTED, FeedbackRepository::IMPLICIT_STATUS_CHANGE ) );
	}

	/**
	 * Start of the period, UTC.
	 */
	private function since(): string {
		return gmdate( 'Y-m-d H:i:s', (int) $this->clock->now() - self::DAYS * DAY_IN_SECONDS );
	}
}
