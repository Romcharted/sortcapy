<?php
/**
 * REST endpoint of the anonymous usage statistics.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Rest;

use SortCapy\Capabilities;
use SortCapy\Usage\UsageSender;
use SortCapy\Usage\UsageStore;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * For `manage_sortcapy`:
 *
 * - GET  /sortcapy/v1/usage  the choice of this site and the exact content of a summary sent now
 * - POST /sortcapy/v1/usage  changes the choice (enabled, heard)
 */
final class UsageController extends WP_REST_Controller {

	/**
	 * Builds the controller.
	 *
	 * @param UsageStore  $store  Choice.
	 * @param UsageSender $sender Weekly send.
	 */
	public function __construct( private UsageStore $store, private UsageSender $sender ) {
		$this->namespace = HealthController::REST_NAMESPACE;
		$this->rest_base = 'usage';
	}

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			HealthController::REST_NAMESPACE,
			'/usage',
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
						'enabled' => array(
							'description' => __( 'Whether this site shares anonymous usage statistics.', 'sortcapy' ),
							'type'        => 'boolean',
						),
						'heard'   => array(
							'description' => __( 'How the person heard about SortCapy, empty without an answer.', 'sortcapy' ),
							'type'        => 'string',
							'enum'        => UsageStore::HEARD,
						),
					),
				),
			)
		);
	}

	/**
	 * Only people who manage SortCapy.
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
	 * GET /usage.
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
	 * POST /usage.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function update_item( $request ) {
		$enabled = $request->get_param( 'enabled' );
		$heard   = $request->get_param( 'heard' );
		$this->store->save( is_bool( $enabled ) ? $enabled : null, is_string( $heard ) ? $heard : null );
		$this->sender->follow_consent();
		return new WP_REST_Response( $this->state() );
	}

	/**
	 * Response of both routes.
	 *
	 * @return array{enabled: bool, heard: string, endpoint: string, preview: array<string, mixed>}
	 */
	private function state(): array {
		return array(
			'enabled'  => $this->store->enabled(),
			'heard'    => $this->store->heard(),
			'endpoint' => UsageSender::ENDPOINT,
			'preview'  => $this->sender->payload(),
		);
	}
}
