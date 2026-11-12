<?php
/**
 * REST endpoints of the Quality screen.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Rest;

use InvalidArgumentException;
use SortCapy\Capabilities;
use SortCapy\Sources\Registry;
use SortCapy\Sources\Source;
use SortCapy\Sources\SourceSettingsStore;
use SortCapy\Stats\Calibration;
use SortCapy\Stats\ModelComparison;
use SortCapy\Stats\ShadowComparison;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * - GET /sortcapy/v1/calibration?source=&days= (review_sortcapy): the Sources
 *   and the calibration of one of them (Stats\Calibration::report()).
 * - POST /sortcapy/v1/calibration/{source}/preview (review_sortcapy): what a
 *   set of thresholds would change; nothing is saved. Thresholds are
 *   applied through POST /sources/{id} (manage_sortcapy).
 * - GET /sortcapy/v1/model-versions?source=&days= (review_sortcapy): the
 *   model versions that answered, before / after each change of model, and
 *   whether the provider changed the version behind the selected model
 *   (Stats\ModelComparison). Never who changed the model.
 */
final class QualityController extends WP_REST_Controller {

	/**
	 * Builds the controller.
	 *
	 * @param Calibration         $calibration Calibration.
	 * @param Registry            $registry    Sources.
	 * @param SourceSettingsStore $settings    Source settings.
	 * @param ModelComparison     $models      Model versions.
	 * @param ShadowComparison    $shadow      Active and shadow model (lot 20.2).
	 */
	public function __construct( private Calibration $calibration, private Registry $registry, private SourceSettingsStore $settings, private ModelComparison $models, private ShadowComparison $shadow ) {
		$this->namespace = HealthController::REST_NAMESPACE;
		$this->rest_base = 'calibration';
	}

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		$days = array(
			'description' => __( 'Number of days of feedback and decisions used.', 'sortcapy' ),
			'type'        => 'integer',
			'default'     => Calibration::DEFAULT_DAYS,
			'minimum'     => 1,
			'maximum'     => Calibration::MAX_DAYS,
		);

		register_rest_route(
			HealthController::REST_NAMESPACE,
			'/calibration',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(
						'source' => array(
							'description' => __( 'Source identifier; the first enabled source when missing.', 'sortcapy' ),
							'type'        => 'string',
						),
						'days'   => $days,
					),
				),
			)
		);

		register_rest_route(
			HealthController::REST_NAMESPACE,
			'/model-versions',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'model_versions' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(
						'source' => array(
							'description' => __( 'Source identifier; every source when missing.', 'sortcapy' ),
							'type'        => 'string',
						),
						'days'   => array(
							'description' => __( 'Number of days covered, today included.', 'sortcapy' ),
							'type'        => 'integer',
							'default'     => ModelComparison::DEFAULT_DAYS,
							'minimum'     => 1,
							'maximum'     => ModelComparison::MAX_DAYS,
						),
					),
				),
			)
		);

		register_rest_route(
			HealthController::REST_NAMESPACE,
			'/shadow-comparison',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'shadow_comparison' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(
						'source' => array(
							'description' => __( 'Source identifier; every source when missing.', 'sortcapy' ),
							'type'        => 'string',
						),
						'days'   => array(
							'description' => __( 'Number of days covered.', 'sortcapy' ),
							'type'        => 'integer',
							'default'     => ShadowComparison::DEFAULT_DAYS,
							'minimum'     => 1,
							'maximum'     => ShadowComparison::MAX_DAYS,
						),
					),
				),
			)
		);

		register_rest_route(
			HealthController::REST_NAMESPACE,
			'/calibration/(?P<source>[a-z0-9_]+)/preview',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'preview' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(
						'auto_threshold'      => array(
							'type'    => 'number',
							'minimum' => 0,
							'maximum' => 1,
						),
						'review_floor'        => array(
							'type'    => 'number',
							'minimum' => 0,
							'maximum' => 1,
						),
						'category_thresholds' => array(
							'type'                 => 'object',
							'additionalProperties' => array(
								'type'    => array( 'number', 'null' ),
								'minimum' => 0,
								'maximum' => 1,
							),
						),
						'days'                => $days,
					),
				),
			)
		);
	}

	/**
	 * Only users who review SortCapy decisions.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function permissions_check( $request ) {
		if ( current_user_can( Capabilities::REVIEW ) ) {
			return true;
		}
		return new WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to see SortCapy statistics.', 'sortcapy' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * GET /calibration.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_item( $request ) {
		$sources = array();
		$first   = null;
		foreach ( $this->registry->all() as $source ) {
			$enabled   = $this->settings->get( $source )->enabled;
			$sources[] = array(
				'id'      => $source->id(),
				'label'   => $source->label(),
				'enabled' => $enabled,
			);
			if ( null === $first && $enabled ) {
				$first = $source;
			}
		}

		$id = is_string( $request['source'] ) && '' !== $request['source'] ? $request['source'] : null;
		if ( null !== $id ) {
			$source = $this->registry->get( $id );
			if ( null === $source ) {
				return $this->not_found();
			}
		} else {
			$all    = $this->registry->all();
			$source = $first ?? ( array() === $all ? null : reset( $all ) );
		}

		return new WP_REST_Response(
			array(
				'sources'     => $sources,
				'calibration' => $source instanceof Source ? $this->calibration->report( $source, (int) $request['days'], time() ) : null,
			),
			200
		);
	}

	/**
	 * POST /calibration/{source}/preview.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function preview( $request ) {
		$source = $this->registry->get( (string) $request['source'] );
		if ( null === $source ) {
			return $this->not_found();
		}

		$input = array();
		foreach ( array( 'auto_threshold', 'review_floor', 'category_thresholds' ) as $name ) {
			if ( null !== $request->get_param( $name ) ) {
				$input[ $name ] = $request->get_param( $name );
			}
		}

		try {
			return new WP_REST_Response( $this->calibration->preview( $source, $input, (int) $request['days'], time() ), 200 );
		} catch ( InvalidArgumentException $error ) {
			return new WP_Error( 'sortcapy_invalid_source_settings', $error->getMessage(), array( 'status' => 400 ) );
		}
	}

	/**
	 * GET /model-versions.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function model_versions( $request ) {
		$id = is_string( $request['source'] ) && '' !== $request['source'] ? $request['source'] : null;
		if ( null !== $id && null === $this->registry->get( $id ) ) {
			return $this->not_found();
		}
		return new WP_REST_Response( $this->models->report( $id, (int) $request['days'], time() ), 200 );
	}

	/**
	 * GET /shadow-comparison: the active model and the shadow model on the
	 * same items (lot 20.2).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function shadow_comparison( $request ) {
		$id = is_string( $request['source'] ) && '' !== $request['source'] ? $request['source'] : null;
		if ( null !== $id && null === $this->registry->get( $id ) ) {
			return $this->not_found();
		}
		return new WP_REST_Response( $this->shadow->report( $id, (int) $request['days'], time() ), 200 );
	}

	/**
	 * 404 for an unknown Source.
	 */
	private function not_found(): WP_Error {
		return new WP_Error( 'sortcapy_source_not_found', __( 'This source does not exist.', 'sortcapy' ), array( 'status' => 404 ) );
	}
}
