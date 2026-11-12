<?php
/**
 * Site Health tests and information.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Admin;

use SortCapy\Db\Migrator;
use SortCapy\Db\PrivacyRepository;
use SortCapy\Jev\CircuitBreaker;
use SortCapy\Pipeline\Scheduler;
use SortCapy\Plugin;
use SortCapy\Settings\ApiKeyStore;
use SortCapy\Settings\DecryptionException;
use SortCapy\Settings\Settings;
use SortCapy\Sources\Registry;
use SortCapy\Sources\SourceSettingsStore;
use SortCapy\Stats\ModelComparison;

/**
 * Tools > Site Health: four direct tests (provider key, background queue,
 * provider reachable, model version unchanged) and a SortCapy section in the
 * Info tab. The key itself
 * never appears: only where it comes from.
 */
final class SiteHealth {

	/**
	 * A queued action this late means the queue is not running.
	 */
	public const LATE_AFTER = HOUR_IN_SECONDS;

	/**
	 * Builds the checks.
	 *
	 * @param Settings            $settings Settings.
	 * @param ApiKeyStore         $keys     Keys.
	 * @param CircuitBreaker      $breaker  Provider circuit breaker.
	 * @param Registry            $registry Sources.
	 * @param SourceSettingsStore $sources  Source settings.
	 * @param PrivacyRepository   $repo     Tables (row counts).
	 * @param Migrator            $migrator Schema version.
	 * @param ModelComparison     $models   Served model versions (lot 15).
	 */
	public function __construct(
		private Settings $settings,
		private ApiKeyStore $keys,
		private CircuitBreaker $breaker,
		private Registry $registry,
		private SourceSettingsStore $sources,
		private PrivacyRepository $repo,
		private Migrator $migrator,
		private ModelComparison $models,
	) {
	}

	/**
	 * Adds the direct tests (filter `site_status_tests`).
	 *
	 * @param mixed $tests Registered tests.
	 * @return array<mixed>
	 */
	public function tests( mixed $tests ): array {
		$tests                            = is_array( $tests ) ? $tests : array();
		$direct                           = isset( $tests['direct'] ) && is_array( $tests['direct'] ) ? $tests['direct'] : array();
		$direct['sortcapy_key']           = array(
			'label' => __( 'SortCapy provider key', 'sortcapy' ),
			'test'  => array( $this, 'key_test' ),
		);
		$direct['sortcapy_queue']         = array(
			'label' => __( 'SortCapy background queue', 'sortcapy' ),
			'test'  => array( $this, 'queue_test' ),
		);
		$direct['sortcapy_provider']      = array(
			'label' => __( 'SortCapy provider availability', 'sortcapy' ),
			'test'  => array( $this, 'provider_test' ),
		);
		$direct['sortcapy_model_version'] = array(
			'label' => __( 'SortCapy model version', 'sortcapy' ),
			'test'  => array( $this, 'model_version_test' ),
		);
		$tests['direct']                  = $direct;
		return $tests;
	}

	/**
	 * Key of the selected provider: set and readable.
	 *
	 * @return array<string, mixed>
	 */
	public function key_test(): array {
		$profile = $this->settings->connection_profile();
		if ( $this->settings->demo() ) {
			return $this->result( 'sortcapy_key', 'recommended', __( 'SortCapy is in demo mode', 'sortcapy' ), __( 'The SortCapy screens show sample data and simulated results. Nothing is sorted on this site until an API key is added.', 'sortcapy' ), true );
		}
		try {
			$key = $this->keys->key( $profile->id );
		} catch ( DecryptionException ) {
			return $this->result( 'sortcapy_key', 'critical', __( 'The SortCapy API key can no longer be read', 'sortcapy' ), __( 'The security keys of wp-config.php changed since the key was saved. Enter the API key again in SortCapy > Settings.', 'sortcapy' ), true );
		}
		if ( null === $key || '' === $key ) {
			return $this->result(
				'sortcapy_key',
				'recommended',
				__( 'SortCapy is not connected to a provider', 'sortcapy' ),
				/* translators: %s: provider name. */
				sprintf( __( 'Add an API key for %s in SortCapy > Settings, or run the setup assistant: nothing is sorted until then.', 'sortcapy' ), $profile->label ),
				true
			);
		}
		if ( $profile->needs_account() && null === $this->settings->account_id( $profile->id ) ) {
			return $this->result(
				'sortcapy_key',
				'recommended',
				/* translators: %s: provider name. */
				sprintf( __( 'SortCapy needs the %s account ID', 'sortcapy' ), $profile->label ),
				/* translators: %s: provider name. */
				sprintf( __( 'The API key is set, but %s also needs the account ID. Add it in SortCapy > Settings: nothing is sorted until then.', 'sortcapy' ), $profile->label ),
				true
			);
		}
		return $this->result(
			'sortcapy_key',
			'good',
			/* translators: %s: provider name. */
			sprintf( __( 'SortCapy has an API key for %s', 'sortcapy' ), $profile->label ),
			__( 'The key is stored encrypted, or read from wp-config.php. It is never displayed or sent back to the browser.', 'sortcapy' )
		);
	}

	/**
	 * Background queue: Action Scheduler running, no SortCapy action late.
	 *
	 * @return array<string, mixed>
	 */
	public function queue_test(): array {
		if ( ! Scheduler::action_scheduler_ready() ) {
			return $this->result( 'sortcapy_queue', 'recommended', __( 'SortCapy uses WP-Cron for its background work', 'sortcapy' ), __( 'Action Scheduler is not ready, so new attempts and the daily purge rely on WP-Cron, which only runs when the site has visitors.', 'sortcapy' ) );
		}
		$late = as_get_scheduled_actions(
			array(
				'group'        => Plugin::ACTION_GROUP,
				'status'       => \ActionScheduler_Store::STATUS_PENDING,
				'date'         => gmdate( 'Y-m-d H:i:s', time() - self::LATE_AFTER ),
				'date_compare' => '<=',
				'per_page'     => 1,
			),
			'ids'
		);
		if ( array() !== $late ) {
			return $this->result( 'sortcapy_queue', 'recommended', __( 'SortCapy background actions are late', 'sortcapy' ), __( 'Some SortCapy actions should have run more than an hour ago. Check that WP-Cron runs, or look for failed actions in Tools > Scheduled Actions.', 'sortcapy' ) );
		}
		return $this->result( 'sortcapy_queue', 'good', __( 'SortCapy background actions run on time', 'sortcapy' ), __( 'New attempts, bulk jobs and the daily purge run through Action Scheduler.', 'sortcapy' ) );
	}

	/**
	 * Provider reachable: the circuit breaker is closed.
	 *
	 * @return array<string, mixed>
	 */
	public function provider_test(): array {
		if ( $this->breaker->is_key_refused() ) {
			return $this->result(
				'sortcapy_provider',
				'critical',
				sprintf(
					/* translators: %s: provider name. */
					__( '%s refused the SortCapy API key', 'sortcapy' ),
					$this->breaker->provider() ?? __( 'The provider', 'sortcapy' )
				),
				sprintf(
					/* translators: %s: time of day. */
					__( 'The provider refused the key or the account (no credit left, revoked key, missing permission), so SortCapy stopped calling it until %s instead of making every visitor wait for a failing request. Meanwhile new items wait for moderation. Fix the key in the SortCapy settings: saving it resumes the calls at once.', 'sortcapy' ),
					(string) wp_date( (string) get_option( 'time_format', 'H:i' ), (int) $this->breaker->until() )
				),
				true
			);
		}
		if ( $this->breaker->is_open() ) {
			return $this->result(
				'sortcapy_provider',
				'recommended',
				__( 'SortCapy paused its calls to the provider', 'sortcapy' ),
				sprintf(
					/* translators: %d: seconds. */
					__( 'The provider refused or failed several requests, so SortCapy waits %d seconds before trying again. Meanwhile new items wait for moderation instead of being sorted.', 'sortcapy' ),
					(int) ceil( $this->breaker->remaining() )
				)
			);
		}
		return $this->result( 'sortcapy_provider', 'good', __( 'SortCapy can reach its provider', 'sortcapy' ), __( 'No recent failure paused the calls to the provider.', 'sortcapy' ) );
	}

	/**
	 * Model version: the provider kept answering with the same version of the
	 * selected model over the last 30 days (since the last change of model).
	 *
	 * @return array<string, mixed>
	 */
	public function model_version_test(): array {
		$drift = $this->models->report( null, 30, time() )['drift'];
		if ( ! is_array( $drift ) || true !== ( $drift['detected'] ?? false ) || ! is_array( $drift['versions'] ?? null ) ) {
			return $this->result( 'sortcapy_model_version', 'good', __( 'The model version SortCapy uses did not change', 'sortcapy' ), __( 'The provider answered with one version of the selected model, so the thresholds keep their meaning.', 'sortcapy' ) );
		}
		$versions = $drift['versions'];
		$latest   = end( $versions );
		return $this->result(
			'sortcapy_model_version',
			'recommended',
			__( 'The provider changed the version of the SortCapy model', 'sortcapy' ),
			sprintf(
				/* translators: 1: model version, 2: date. */
				__( 'The provider answers with %1$s since %2$s, without a change of model in SortCapy. Compare the versions in SortCapy > Quality and check the calibration of the thresholds.', 'sortcapy' ),
				is_array( $latest ) && is_string( $latest['model'] ?? null ) ? $latest['model'] : '',
				is_array( $latest ) && is_string( $latest['first_seen'] ?? null ) ? $latest['first_seen'] : ''
			)
		);
	}

	/**
	 * Adds the SortCapy section to the Info tab (filter `debug_information`).
	 *
	 * @param mixed $info Sections.
	 * @return array<mixed>
	 */
	public function info( mixed $info ): array {
		$info      = is_array( $info ) ? $info : array();
		$provider  = $this->settings->provider();
		$retention = $this->settings->retention();
		$counts    = $this->repo->counts();
		$enabled   = array();
		foreach ( $this->registry->all() as $source ) {
			if ( $this->registry->is_available( $source ) && $this->sources->get( $source )->enabled ) {
				$enabled[] = $source->label();
			}
		}
		$privacy = array();
		foreach ( $this->settings->privacy()->to_array() as $name => $on ) {
			$privacy[] = $name . ': ' . ( $on ? 'on' : 'off' );
		}

		$info['sortcapy'] = array(
			'label'  => __( 'SortCapy', 'sortcapy' ),
			'fields' => array(
				'version'     => array(
					'label' => __( 'Version', 'sortcapy' ),
					'value' => SORTCAPY_VERSION,
				),
				'api_version' => array(
					'label' => __( 'Source API version', 'sortcapy' ),
					'value' => SORTCAPY_API_VERSION,
				),
				'schema'      => array(
					'label' => __( 'Database schema version', 'sortcapy' ),
					'value' => (string) $this->migrator->installed_version(),
				),
				'provider'    => array(
					'label' => __( 'Provider', 'sortcapy' ),
					'value' => $this->settings->connection_profile()->label,
					'debug' => $provider->value,
				),
				'model'       => array(
					'label' => __( 'Model', 'sortcapy' ),
					'value' => $this->settings->model( $provider ),
				),
				'key_source'  => array(
					'label'   => __( 'API key', 'sortcapy' ),
					'value'   => $this->keys->source( $provider )->value,
					'private' => true,
				),
				'demo'        => array(
					'label' => __( 'Demo mode', 'sortcapy' ),
					'value' => $this->settings->demo() ? __( 'On', 'sortcapy' ) : __( 'Off', 'sortcapy' ),
					'debug' => $this->settings->demo() ? 'on' : 'off',
				),
				'privacy'     => array(
					'label' => __( 'Privacy options', 'sortcapy' ),
					'value' => implode( ', ', $privacy ),
				),
				'retention'   => array(
					'label' => __( 'Retention (days)', 'sortcapy' ),
					'value' => sprintf( 'raw answers %d, decisions %d, feedback %s', $retention->raw_days, $retention->decision_days, 0 === $retention->feedback_days ? 'unlimited' : (string) $retention->feedback_days ),
				),
				'uninstall'   => array(
					'label' => __( 'Erase data on uninstall', 'sortcapy' ),
					'value' => $this->settings->erase_on_uninstall() ? __( 'Yes', 'sortcapy' ) : __( 'No', 'sortcapy' ),
					'debug' => $this->settings->erase_on_uninstall() ? 'yes' : 'no',
				),
				'sources'     => array(
					'label' => __( 'Active sources', 'sortcapy' ),
					'value' => array() === $enabled ? __( 'None', 'sortcapy' ) : implode( ', ', $enabled ),
				),
				'rows'        => array(
					'label' => __( 'Stored rows', 'sortcapy' ),
					'value' => sprintf( 'decisions %d, feedback %d, jobs %d', $counts['decisions'], $counts['feedback'], $counts['jobs'] ),
				),
			),
		);
		return $info;
	}

	/**
	 * A Site Health result.
	 *
	 * @param string $test        Test identifier.
	 * @param string $status      good, recommended or critical.
	 * @param string $label       Title.
	 * @param string $description Explanation (plain text).
	 * @param bool   $settings    Whether to link the settings.
	 * @return array<string, mixed>
	 */
	private function result( string $test, string $status, string $label, string $description, bool $settings = false ): array {
		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'SortCapy', 'sortcapy' ),
				'color' => 'good' === $status ? 'green' : ( 'critical' === $status ? 'red' : 'orange' ),
			),
			'description' => '<p>' . esc_html( $description ) . '</p>',
			'actions'     => $settings ? sprintf( '<p><a href="%s">%s</a></p>', esc_url( admin_url( 'admin.php?page=sortcapy-settings' ) ), esc_html__( 'Open the SortCapy settings', 'sortcapy' ) ) : '',
			'test'        => $test,
		);
	}
}
