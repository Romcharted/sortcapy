<?php
/**
 * REST routes of the setup assistant.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Rest;

use SortCapy\Admin\Onboarding;
use SortCapy\Capabilities;
use SortCapy\Settings\Settings;
use SortCapy\Sources\BulkSelection;
use SortCapy\Sources\Registry;
use SortCapy\Sources\SourceGroup;
use SortCapy\Sources\SourceSettingsStore;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * GET|POST /sortcapy/v1/onboarding: whether the assistant is still needed,
 * and its end (done or skipped), with the integrations to turn on. GET /sortcapy/v1/onboarding/estimate: the
 * integrations found on the site, what each received over the last 30 days,
 * what waits there already, and the most one item should cost.
 *
 * The estimate calls no provider: the cost of an item is the mean input
 * tokens of the decisions already stored (or a typical value) times the unit
 * price, plus a margin.
 */
final class OnboardingController extends WP_REST_Controller {

	/**
	 * Days counted for the monthly estimate.
	 */
	public const DAYS = 30;

	/**
	 * Input tokens of one typical request (instructions, categories and a
	 * short comment), used until decisions give the real mean.
	 */
	public const TYPICAL_TOKENS = 350;

	/**
	 * Relative margin added to the cost of an item.
	 */
	public const MARGIN = 0.5;

	/**
	 * Bulk selection of the items that wait for moderation, in the
	 * integrations that have one.
	 */
	public const WAITING = 'pending';

	/**
	 * Builds the controller.
	 *
	 * @param Onboarding          $onboarding      Assistant state.
	 * @param Registry            $registry        Sources.
	 * @param Settings            $settings        Settings (price).
	 * @param SourceSettingsStore $source_settings Which Sources are on.
	 */
	public function __construct(
		private Onboarding $onboarding,
		private Registry $registry,
		private Settings $settings,
		private SourceSettingsStore $source_settings,
	) {
		$this->namespace = HealthController::REST_NAMESPACE;
		$this->rest_base = 'onboarding';
	}

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			HealthController::REST_NAMESPACE,
			'/onboarding',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(
						'status'  => array(
							'description' => __( 'How the assistant ended.', 'sortcapy' ),
							'type'        => 'string',
							'enum'        => array( Onboarding::DONE, Onboarding::SKIPPED, Onboarding::PENDING ),
							'required'    => true,
						),
						'sources' => array(
							'description' => __( 'Integrations to turn on; the other ones found on the site are turned off. Nothing changes without this list.', 'sortcapy' ),
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
						),
					),
				),
			)
		);
		register_rest_route(
			HealthController::REST_NAMESPACE,
			'/onboarding/estimate',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'estimate' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(),
				),
			)
		);
	}

	/**
	 * Only users who manage SortCapy.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function permissions_check( $request ) {
		if ( current_user_can( Capabilities::MANAGE ) ) {
			return true;
		}
		return new WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to manage SortCapy.', 'sortcapy' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * GET /onboarding.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_item( $request ) {
		return new WP_REST_Response( $this->state() );
	}

	/**
	 * POST /onboarding.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function update_item( $request ) {
		$chosen = $request->get_param( 'sources' );
		if ( is_array( $chosen ) ) {
			foreach ( $this->registry->all() as $source ) {
				$enabled = in_array( $source->id(), $chosen, true );
				if ( $this->registry->is_available( $source ) && $enabled !== $this->source_settings->get( $source )->enabled ) {
					$this->source_settings->update( $source, array( 'enabled' => $enabled ) );
				}
			}
		}
		$this->onboarding->finish( (string) $request['status'] );
		return new WP_REST_Response( $this->state() );
	}

	/**
	 * GET /onboarding/estimate.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function estimate( $request ) {
		$sources = array();
		foreach ( $this->registry->all() as $source ) {
			if ( ! $this->registry->is_available( $source ) ) {
				continue;
			}
			$sources[] = array(
				'id'      => $source->id(),
				'label'   => $source->label(),
				'group'   => SourceGroup::of( $source ),
				'enabled' => $this->source_settings->get( $source )->enabled,
				'count'   => $source->recent_count( self::DAYS ),
				'waiting' => array_key_exists( self::WAITING, $source->bulk_statuses() )
					? $source->bulk_count( new BulkSelection( self::WAITING, '', '', true ) )
					: null,
			);
		}

		return new WP_REST_Response(
			array(
				'days'       => self::DAYS,
				'sources'    => $sources,
				'item_nanos' => (int) round( $this->mean_tokens() * $this->settings->price() * 1000 * ( 1 + self::MARGIN ) ),
			)
		);
	}

	/**
	 * State returned by both onboarding routes.
	 *
	 * @return array{status: string, needed: bool}
	 */
	private function state(): array {
		return array(
			'status' => $this->onboarding->status(),
			'needed' => $this->onboarding->needed(),
		);
	}

	/**
	 * Mean input tokens of the stored successful decisions, or the typical
	 * value without any.
	 */
	private function mean_tokens(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table, one aggregate.
		$mean = $wpdb->get_var( "SELECT AVG(input_tokens) FROM {$wpdb->prefix}sortcapy_decisions WHERE status <> 'error' AND input_tokens > 0" );
		return is_numeric( $mean ) && (float) $mean > 0 ? (int) round( (float) $mean ) : self::TYPICAL_TOKENS;
	}
}
