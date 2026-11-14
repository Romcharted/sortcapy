<?php
/**
 * REST endpoint POST /sortcapy/v1/editor/suggest.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Rest;

use SortCapy\Editor\Suggester;
use WP_Error;
use WP_Post;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Term suggestions for the SortCapy panel of the block editor (lot 20.4).
 *
 * POST, never GET: the text of a draft must not end up in a URL or a server
 * log. The cookie nonce (X-WP-Nonce, set by apiFetch) is checked by the REST
 * API; this route checks that the person can edit the post and that it is
 * of the type the posts Source files.
 */
final class EditorController extends WP_REST_Controller {

	/**
	 * Builds the controller.
	 *
	 * @param Suggester $suggester Suggestions.
	 */
	public function __construct( private Suggester $suggester ) {
		$this->namespace = HealthController::REST_NAMESPACE;
		$this->rest_base = 'editor';
	}

	/**
	 * Registers the route.
	 */
	public function register_routes(): void {
		register_rest_route(
			HealthController::REST_NAMESPACE,
			'/editor/suggest',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'suggest' ),
					'permission_callback' => array( $this, 'suggest_permissions_check' ),
					'args'                => self::args(),
				),
			)
		);
	}

	/**
	 * Arguments of the route.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function args(): array {
		$text = static fn ( string $description, int $max ): array => array(
			'type'        => 'string',
			'description' => $description,
			'default'     => '',
			'maxLength'   => $max,
		);
		return array(
			'post_id'        => array(
				'type'        => 'integer',
				'description' => __( 'The post being edited.', 'sortcapy' ),
				'required'    => true,
				'minimum'     => 1,
			),
			'title'          => $text( __( 'Title on screen.', 'sortcapy' ), 1000 ),
			'excerpt'        => $text( __( 'Excerpt on screen.', 'sortcapy' ), 10000 ),
			'content'        => $text( __( 'Content on screen (serialised blocks).', 'sortcapy' ), Suggester::CONTENT_MAX ),
			'terms'          => array(
				'type'        => 'array',
				'description' => __( 'Terms checked on screen.', 'sortcapy' ),
				'items'       => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'maxItems'    => 200,
				'default'     => array(),
			),
			'featured_media' => array(
				'type'        => 'integer',
				'description' => __( 'Featured image chosen on screen, 0 for none.', 'sortcapy' ),
				'minimum'     => 0,
				'default'     => 0,
			),
		);
	}

	/**
	 * Only people who can edit this post, of the type the posts Source files.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function suggest_permissions_check( $request ) {
		$post = get_post( (int) $request->get_param( 'post_id' ) );
		if ( ! $post instanceof WP_Post ) {
			return new WP_Error( 'rest_post_invalid_id', __( 'This post does not exist.', 'sortcapy' ), array( 'status' => 404 ) );
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return new WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to edit this post.', 'sortcapy' ), array( 'status' => rest_authorization_required_code() ) );
		}
		if ( $this->suggester->source()->post_type( $this->suggester->settings() ) !== $post->post_type ) {
			return new WP_Error( 'sortcapy_wrong_type', __( 'SortCapy does not file content of this type.', 'sortcapy' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * Suggests terms.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function suggest( $request ) {
		$post = get_post( (int) $request->get_param( 'post_id' ) );
		if ( ! $post instanceof WP_Post ) {
			return new WP_Error( 'rest_post_invalid_id', __( 'This post does not exist.', 'sortcapy' ), array( 'status' => 404 ) );
		}
		$string = static fn ( mixed $value ): string => is_string( $value ) ? $value : '';
		$terms  = $request->get_param( 'terms' );

		$result = $this->suggester->suggest(
			$post,
			array(
				'title'          => $string( $request->get_param( 'title' ) ),
				'excerpt'        => $string( $request->get_param( 'excerpt' ) ),
				'content'        => $string( $request->get_param( 'content' ) ),
				'terms'          => array_values( array_map( 'intval', is_array( $terms ) ? $terms : array() ) ),
				'featured_media' => (int) $request->get_param( 'featured_media' ),
			),
			get_current_user_id()
		);
		if ( $result instanceof WP_Error ) {
			$data = $result->get_error_data();
			if ( is_array( $data ) && isset( $data['retry_after'] ) ) {
				$response = rest_convert_error_to_response( $result );
				$response->header( 'Retry-After', (string) (int) $data['retry_after'] );
				return $response;
			}
			return $result;
		}
		return new WP_REST_Response( $result );
	}
}
