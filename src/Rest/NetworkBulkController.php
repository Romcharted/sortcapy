<?php
/**
 * REST routes of bulk processing on several sites.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Rest;

use SortCapy\Jobs\Pack;
use SortCapy\Multisite\NetworkBulk;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * GET /sortcapy/v1/network/bulk, POST /network/bulk/runs,
 * GET /network/bulk/runs/{id} and POST /network/bulk/runs/{id}/{operation}.
 *
 * Registered on multisite only, for users who can manage the network
 * options. Responses carry counters, costs and states per site: never an
 * item of a site.
 */
final class NetworkBulkController extends WP_REST_Controller {

	/**
	 * Builds the controller.
	 *
	 * @param NetworkBulk $bulk Network bulk runs.
	 */
	public function __construct( private NetworkBulk $bulk ) {
		$this->namespace = HealthController::REST_NAMESPACE;
		$this->rest_base = 'network/bulk';
	}

	/**
	 * Registers the routes, on multisite only.
	 */
	public function register_routes(): void {
		if ( ! is_multisite() ) {
			return;
		}
		$day = array(
			'type'    => 'string',
			'pattern' => '^(\d{4}-\d{2}-\d{2})?$',
			'default' => '',
		);
		register_rest_route(
			HealthController::REST_NAMESPACE,
			'/network/bulk',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(),
				),
			)
		);
		register_rest_route(
			HealthController::REST_NAMESPACE,
			'/network/bulk/runs',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(
						'source'       => array(
							'description' => __( 'Source identifier.', 'sortcapy' ),
							'type'        => 'string',
							'required'    => true,
							'pattern'     => '^[a-z0-9_]{1,32}$',
						),
						'sites'        => array(
							'description' => __( 'Sites to clean up.', 'sortcapy' ),
							'type'        => 'array',
							'items'       => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
							'minItems'    => 1,
							'maxItems'    => NetworkBulk::MAX_SITES,
							'required'    => true,
						),
						'status'       => array(
							'description' => __( 'Which objects, among the statuses the Source offers.', 'sortcapy' ),
							'type'        => 'string',
							'default'     => '',
						),
						'after'        => array( 'description' => __( 'First day, YYYY-MM-DD.', 'sortcapy' ) ) + $day,
						'before'       => array( 'description' => __( 'Last day, YYYY-MM-DD.', 'sortcapy' ) ) + $day,
						'unclassified' => array(
							'description' => __( 'Skip what SortCapy already classified.', 'sortcapy' ),
							'type'        => 'boolean',
							'default'     => true,
						),
						'per_request'  => array(
							'description' => __( 'Objects sent in one request.', 'sortcapy' ),
							'type'        => 'integer',
							'minimum'     => 1,
							'maximum'     => Pack::MAX_ITEMS,
							'default'     => 5,
						),
					),
				),
			)
		);
		register_rest_route(
			HealthController::REST_NAMESPACE,
			'/network/bulk/runs/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(),
				),
			)
		);
		register_rest_route(
			HealthController::REST_NAMESPACE,
			'/network/bulk/runs/(?P<id>\d+)/(?P<operation>start|tick|pause|resume|cancel)',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'operate' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(),
				),
			)
		);
	}

	/**
	 * Super admins only: a run spends the credit of every site it touches.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function permissions_check( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Signature of a permission callback.
		if ( current_user_can( 'manage_network_options' ) ) {
			return true;
		}
		return new WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to run SortCapy on the network.', 'sortcapy' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * GET /network/bulk: the Sources, the latest run and the history.
	 *
	 * @param WP_REST_Request $request Request.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_items( $request ): WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- No parameters.
		$latest = $this->bulk->latest_id();
		$run    = null === $latest ? null : $this->bulk->describe( $latest );
		return new WP_REST_Response(
			array(
				'sources'   => $this->bulk->sources(),
				'latest'    => $run instanceof WP_Error ? null : $run,
				'history'   => $this->bulk->history(),
				'max_sites' => NetworkBulk::MAX_SITES,
			)
		);
	}

	/**
	 * POST /network/bulk/runs: creates a run and estimates it on each site.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function create_item( $request ) {
		$sites = array();
		foreach ( (array) $request['sites'] as $site ) {
			if ( is_numeric( $site ) ) {
				$sites[] = (int) $site;
			}
		}
		$id = $this->bulk->create(
			(string) $request['source'],
			array(
				'status'       => $request['status'],
				'after'        => $request['after'],
				'before'       => $request['before'],
				'unclassified' => $request['unclassified'],
			),
			(int) $request['per_request'],
			$sites,
			get_current_user_id()
		);
		if ( $id instanceof WP_Error ) {
			return $id;
		}
		$run = $this->bulk->describe( $id );
		if ( $run instanceof WP_Error ) {
			return $run;
		}
		$response = new WP_REST_Response( $run );
		$response->set_status( 201 );
		return $response;
	}

	/**
	 * GET /network/bulk/runs/{id}.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_item( $request ) {
		$run = $this->bulk->describe( (int) $request['id'] );
		return $run instanceof WP_Error ? $run : new WP_REST_Response( $run );
	}

	/**
	 * POST /network/bulk/runs/{id}/{operation}.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function operate( WP_REST_Request $request ) {
		$id        = (int) $request['id'];
		$operation = (string) $request['operation'];
		$result    = match ( $operation ) {
			'start' => $this->bulk->start( $id ),
			'tick'  => $this->bulk->tick( $id ),
			default => $this->bulk->control( $id, $operation ),
		};
		if ( $result instanceof WP_Error ) {
			return $result;
		}
		$run = $this->bulk->describe( $id );
		return $run instanceof WP_Error ? $run : new WP_REST_Response( $run );
	}
}
