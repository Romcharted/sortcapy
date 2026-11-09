<?php
/**
 * REST route of Network Admin > SortCapy.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Rest;

use SortCapy\Multisite\NetworkOverview;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * GET /sortcapy/v1/network/sites: one row per site of the network, read-only.
 * Registered on multisite only, for users who can manage the network options
 * (super admins): a site administrator never sees the other sites.
 */
final class NetworkController extends WP_REST_Controller {

	/**
	 * Builds the controller.
	 *
	 * @param NetworkOverview $overview Rows.
	 */
	public function __construct( private NetworkOverview $overview ) {
		$this->namespace = HealthController::REST_NAMESPACE;
		$this->rest_base = 'network/sites';
	}

	/**
	 * Registers the route, on multisite only.
	 */
	public function register_routes(): void {
		if ( ! is_multisite() ) {
			return;
		}
		register_rest_route(
			HealthController::REST_NAMESPACE,
			'/network/sites',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					'args'                => array(
						'page'     => array(
							'description' => __( 'Page of sites.', 'sortcapy' ),
							'type'        => 'integer',
							'minimum'     => 1,
							'default'     => 1,
						),
						'per_page' => array(
							'description' => __( 'Sites per page.', 'sortcapy' ),
							'type'        => 'integer',
							'minimum'     => 1,
							'maximum'     => NetworkOverview::MAX_PER_PAGE,
							'default'     => 50,
						),
						'search'   => array(
							'description' => __( 'Words of the site address.', 'sortcapy' ),
							'type'        => 'string',
							'maxLength'   => 100,
							'default'     => '',
						),
					),
				),
			)
		);
	}

	/**
	 * Super admins only.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function get_items_permissions_check( $request ) {
		if ( current_user_can( 'manage_network_options' ) ) {
			return true;
		}
		return new WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to view the SortCapy network overview.', 'sortcapy' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * A page of sites.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_items( $request ) {
		$page     = (int) $request->get_param( 'page' );
		$per_page = (int) $request->get_param( 'per_page' );
		$data     = $this->overview->page( $page, $per_page, trim( (string) $request->get_param( 'search' ) ) );

		$response = new WP_REST_Response( $data, 200 );
		$response->header( 'X-WP-Total', (string) $data['total'] );
		$response->header( 'X-WP-TotalPages', (string) max( 1, (int) ceil( $data['total'] / max( 1, $per_page ) ) ) );
		return $response;
	}
}
