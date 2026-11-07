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
use SortCapy\Sources\Registry;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * GET|POST /sortcapy/v1/onboarding: whether the assistant is still needed,
 * and its end (done or skipped). GET /sortcapy/v1/onboarding/estimate: the
 * monthly cost of sorting what the site received over the last 30 days.
 *
 * The estimate is made before any key exists, so it calls no provider: it
 * multiplies the number of items by the mean input tokens of the decisions
 * already stored (or a typical value) and by the unit price.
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
	 * Relative margin shown around the central estimate.
	 */
	public const MARGIN = 0.5;

	/**
	 * Builds the controller.
	 *
	 * @param Onboarding $onboarding Assistant state.
	 * @param Registry   $registry   Sources.
	 * @param Settings   $settings   Settings (price, provider, model).
	 */
	public function __construct(
		private Onboarding $onboarding,
		private Registry $registry,
		private Settings $settings,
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
						'status' => array(
							'description' => __( 'How the assistant ended.', 'sortcapy' ),
							'type'        => 'string',
							'enum'        => array( Onboarding::DONE, Onboarding::SKIPPED, Onboarding::PENDING ),
							'required'    => true,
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
		$total   = 0;
		foreach ( $this->registry->all() as $source ) {
			if ( ! $this->registry->is_available( $source ) ) {
				continue;
			}
			$count     = $source->recent_count( self::DAYS );
			$total    += $count ?? 0;
			$sources[] = array(
				'id'    => $source->id(),
				'label' => $source->label(),
				'count' => $count,
			);
		}

		$tokens  = $this->mean_tokens();
		$price   = $this->settings->price();
		$central = $total * $tokens * $price * 1000;
		$profile = $this->settings->connection_profile();

		return new WP_REST_Response(
			array(
				'days'            => self::DAYS,
				'sources'         => $sources,
				'total'           => $total,
				'tokens'          => $tokens,
				'tokens_measured' => $this->has_measured_tokens(),
				'price'           => $price,
				'provider'        => $profile->label,
				'model'           => $this->settings->model( $profile->id ),
				'per_request'     => 1,
				'low_nanos'       => (int) floor( $central * ( 1 - self::MARGIN ) ),
				'high_nanos'      => (int) ceil( $central * ( 1 + self::MARGIN ) ),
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

	/**
	 * Whether the mean comes from real decisions (any successful decision
	 * with a token count).
	 */
	private function has_measured_tokens(): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
		return null !== $wpdb->get_var( "SELECT id FROM {$wpdb->prefix}sortcapy_decisions WHERE status <> 'error' AND input_tokens > 0 LIMIT 1" );
	}
}
