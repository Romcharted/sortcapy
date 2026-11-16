<?php
/**
 * REST routes of the custom Sources.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Rest;

use SortCapy\Abilities\SubmitItem;
use SortCapy\Capabilities;
use SortCapy\Sources\Custom\CustomSources;
use SortCapy\Sources\Custom\Definition;
use SortCapy\Sources\Custom\Submission;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * REST routes of the custom Sources.
 *
 * - POST   /sortcapy/v1/custom-sources              creates a custom Source (manage_sortcapy)
 * - POST   /sortcapy/v1/custom-sources/{id}         changes its name, description or instructions
 * - DELETE /sortcapy/v1/custom-sources/{id}         deletes it, its settings and its items
 * - POST   /sortcapy/v1/sources/{id}/items          sends it an item (classify_sortcapy)
 * - GET    /sortcapy/v1/sources/{id}/items/{item}   the result of an item (classify_sortcapy: the
 *                                                   items the user sent; review_sortcapy: all)
 *
 * The settings of a custom Source (enabled, thresholds, categories,
 * e-mails, webhook, labels) go through POST /sortcapy/v1/sources/{id}, like
 * any Source's. Every route needs a signed-in user: the admin's cookie and
 * REST nonce, or an application password; never an anonymous request.
 */
final class CustomSourcesController {

	/**
	 * Largest request body accepted by the items route.
	 */
	public const MAX_BODY = 262144;

	/**
	 * Builds the controller.
	 *
	 * @param CustomSources     $custom     Custom Sources.
	 * @param Submission        $submission Items.
	 * @param SourcesController $sources    Describes a Source as GET /sources does.
	 */
	public function __construct(
		private CustomSources $custom,
		private Submission $submission,
		private SourcesController $sources,
	) {
	}

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		$id = '(?P<id>' . trim( Definition::ID_PATTERN, '/^$' ) . ')';

		register_rest_route(
			HealthController::REST_NAMESPACE,
			'/custom-sources',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => $this->definition_args( true ),
				),
			)
		);

		register_rest_route(
			HealthController::REST_NAMESPACE,
			'/custom-sources/' . $id,
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => $this->definition_args( false ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(),
				),
			)
		);

		register_rest_route(
			HealthController::REST_NAMESPACE,
			'/sources/' . $id . '/items',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'submit_item' ),
					'permission_callback' => array( $this, 'can_classify' ),
					'args'                => self::rest_args( SubmitItem::input_schema( false ) ),
				),
			)
		);

		register_rest_route(
			HealthController::REST_NAMESPACE,
			'/sources/' . $id . '/items/(?P<item>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'can_classify' ),
					'args'                => array(),
				),
			)
		);
	}

	/**
	 * Only users who manage SortCapy create, change or delete a Source.
	 *
	 * @return true|WP_Error
	 */
	public function can_manage() {
		if ( current_user_can( Capabilities::MANAGE ) ) {
			return true;
		}
		return new WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to manage SortCapy.', 'sortcapy' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * Only users allowed to send items send or read them.
	 *
	 * @return true|WP_Error
	 */
	public function can_classify() {
		if ( current_user_can( Capabilities::CLASSIFY ) ) {
			return true;
		}
		return new WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to send items to SortCapy.', 'sortcapy' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * POST /custom-sources.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function create_item( WP_REST_Request $request ) {
		$source = $this->custom->create( self::definition( $request ) );
		if ( $source instanceof WP_Error ) {
			return $source;
		}
		return new WP_REST_Response( $this->sources->describe( $source ), 201 );
	}

	/**
	 * POST /custom-sources/{id}.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function update_item( WP_REST_Request $request ) {
		$source = $this->custom->update( (string) $request['id'], self::definition( $request ) );
		if ( $source instanceof WP_Error ) {
			return $source;
		}
		return new WP_REST_Response( $this->sources->describe( $source ), 200 );
	}

	/**
	 * DELETE /custom-sources/{id}.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function delete_item( WP_REST_Request $request ) {
		$deleted = $this->custom->delete( (string) $request['id'] );
		if ( $deleted instanceof WP_Error ) {
			return $deleted;
		}
		return new WP_REST_Response(
			array(
				'deleted' => true,
				'id'      => (string) $request['id'],
			),
			200
		);
	}

	/**
	 * POST /sources/{id}/items.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function submit_item( WP_REST_Request $request ) {
		if ( strlen( (string) $request->get_body() ) > self::MAX_BODY ) {
			return new WP_Error( 'sortcapy_body_too_large', __( 'The request is too large: send at most 256 KB.', 'sortcapy' ), array( 'status' => 413 ) );
		}
		$result = $this->submission->submit(
			(string) $request['id'],
			$request->get_param( 'text' ),
			$request->get_param( 'context' ) ?? array(),
			array(
				'reference' => $request->get_param( 'reference' ) ?? '',
				'mode'      => $request->get_param( 'mode' ) ?? Submission::SYNC,
			),
			Submission::VIA_REST
		);
		if ( $result instanceof WP_Error ) {
			return $result;
		}
		return new WP_REST_Response( $result, 'queued' === $result['status'] ? 202 : 200 );
	}

	/**
	 * GET /sources/{id}/items/{item}.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_item( WP_REST_Request $request ) {
		$source = $this->submission->custom( (string) $request['id'] );
		if ( $source instanceof WP_Error ) {
			return $source;
		}
		// Another user's item answers like a missing one: nothing to enumerate.
		$id     = (int) $request['item'];
		$result = $this->submission->can_read( $id, get_current_user_id() ) ? $this->submission->result( $source, $id ) : null;
		if ( null === $result ) {
			return new WP_Error( 'sortcapy_item_not_found', __( 'This item does not exist, or was deleted at the end of the retention period.', 'sortcapy' ), array( 'status' => 404 ) );
		}
		return new WP_REST_Response( $result, 200 );
	}

	/**
	 * Values of a definition present in the request.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string, mixed>
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private static function definition( WP_REST_Request $request ): array {
		$data = array();
		foreach ( array( 'name', 'description', 'instructions' ) as $key ) {
			if ( null !== $request->get_param( $key ) ) {
				$data[ $key ] = $request->get_param( $key );
			}
		}
		$id = $request->get_param( 'new_id' );
		if ( is_string( $id ) && '' !== $id ) {
			$data['id'] = $id;
		}
		return $data;
	}

	/**
	 * Arguments of a definition. The identifier of a new Source is
	 * `new_id` (`id` names the Source in the other routes), optional.
	 *
	 * @param bool $create Whether the Source is being created.
	 * @return array<string, array<string, mixed>>
	 */
	private function definition_args( bool $create ): array {
		$args = array(
			'name'         => array(
				'type'      => 'string',
				'maxLength' => Definition::NAME_MAX,
				'required'  => $create,
			),
			'description'  => array(
				'type'      => 'string',
				'maxLength' => Definition::DESCRIPTION_MAX,
			),
			'instructions' => array(
				'type'      => 'string',
				'maxLength' => Definition::INSTRUCTIONS_MAX,
				'required'  => $create,
			),
		);
		if ( $create ) {
			$args['new_id'] = array(
				'description' => __( 'Identifier of the new source (custom_…); made from the name when left out.', 'sortcapy' ),
				'type'        => 'string',
				'pattern'     => trim( Definition::ID_PATTERN, '/' ),
			);
		}
		return $args;
	}

	/**
	 * Route arguments from a JSON Schema object.
	 *
	 * @param array<string, mixed> $schema Schema.
	 * @return array<string, array<string, mixed>>
	 */
	private static function rest_args( array $schema ): array {
		$args     = array();
		$required = is_array( $schema['required'] ?? null ) ? $schema['required'] : array();
		foreach ( is_array( $schema['properties'] ?? null ) ? $schema['properties'] : array() as $name => $property ) {
			if ( is_string( $name ) && is_array( $property ) ) {
				$args[ $name ] = $property + array( 'required' => in_array( $name, $required, true ) );
			}
		}
		return $args;
	}
}
