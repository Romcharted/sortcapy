<?php
/**
 * REST endpoints for bulk jobs.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Rest;

use SortCapy\Capabilities;
use SortCapy\Db\JobRepository;
use SortCapy\Jev\ErrorKind;
use SortCapy\Jev\JevException;
use SortCapy\Jobs\BulkJobs;
use SortCapy\Jobs\Estimate;
use SortCapy\Jobs\Estimator;
use SortCapy\Jobs\Job;
use SortCapy\Jobs\Pack;
use SortCapy\Pipeline\RealtimeGate;
use SortCapy\Settings\Settings;
use SortCapy\Sources\BulkSelection;
use SortCapy\Sources\Source;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * - GET  /sortcapy/v1/jobs                  latest jobs, and the Sources that can be classified in bulk
 * - POST /sortcapy/v1/jobs/estimate         counts a selection and measures a sample (sends it to the provider)
 * - POST /sortcapy/v1/jobs                  starts a job
 * - GET  /sortcapy/v1/jobs/{id}             one job
 * - POST /sortcapy/v1/jobs/{id}/tick        runs a short batch now (the screen calls it while open)
 * - POST /sortcapy/v1/jobs/{id}/pause|resume|cancel
 *
 * Every route requires manage_sortcapy: a job spends the site's API credit.
 */
final class JobsController extends WP_REST_Controller {

	/**
	 * Builds the controller.
	 *
	 * @param BulkJobs      $jobs      Job operations.
	 * @param JobRepository $repo      Jobs table.
	 * @param Estimator     $estimator Cost estimate.
	 * @param Settings      $settings  Provider settings.
	 * @param DemoGuard     $demo      Refuses changes in demo mode.
	 * @param RealtimeGate  $gate      Whether a provider is connected.
	 */
	public function __construct(
		private BulkJobs $jobs,
		private JobRepository $repo,
		private Estimator $estimator,
		private Settings $settings,
		private DemoGuard $demo,
		private RealtimeGate $gate,
	) {
		$this->namespace = HealthController::REST_NAMESPACE;
		$this->rest_base = 'jobs';
	}

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			HealthController::REST_NAMESPACE,
			'/jobs',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => $this->selection_args() + array(
						'estimate' => array(
							'description' => __( 'Estimate shown before starting, kept with the job.', 'sortcapy' ),
							'type'        => array( 'object', 'null' ),
							'properties'  => array(
								'low_nanos'  => array(
									'type'    => 'integer',
									'minimum' => 0,
								),
								'high_nanos' => array(
									'type'    => 'integer',
									'minimum' => 0,
								),
							),
						),
					),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);

		register_rest_route(
			HealthController::REST_NAMESPACE,
			'/jobs/estimate',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'estimate' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => $this->selection_args(),
				),
			)
		);

		register_rest_route(
			HealthController::REST_NAMESPACE,
			'/jobs/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);

		register_rest_route(
			HealthController::REST_NAMESPACE,
			'/jobs/(?P<id>\d+)/(?P<operation>tick|pause|resume|cancel)',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'operate' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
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
	public function permissions_check( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Signature of a permission callback.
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
	 * GET /jobs.
	 *
	 * @param WP_REST_Request $request Request.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_items( $request ): WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- No parameters.
		$sources = array();
		foreach ( $this->jobs->sources() as $source ) {
			$statuses = array();
			foreach ( $source->bulk_statuses() as $value => $label ) {
				$statuses[] = array(
					'value' => $value,
					'label' => $label,
				);
			}
			$sources[] = array(
				'id'       => $source->id(),
				'label'    => $source->label(),
				'statuses' => $statuses,
			);
		}

		return new WP_REST_Response(
			array(
				'has_key' => $this->gate->is_configured(),
				'jobs'    => array_map( array( $this->jobs, 'describe' ), $this->repo->latest() ),
				'sources' => $sources,
				'price'   => $this->settings->price(),
			)
		);
	}

	/**
	 * GET /jobs/{id}.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_item( $request ) {
		$job = $this->repo->get( (int) $request['id'] );
		if ( null === $job ) {
			return new WP_Error( 'sortcapy_job_not_found', __( 'This job does not exist.', 'sortcapy' ), array( 'status' => 404 ) );
		}
		return new WP_REST_Response( $this->jobs->describe( $job ) );
	}

	/**
	 * POST /jobs/estimate.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function estimate( WP_REST_Request $request ) {
		$source = $this->source( $request );
		if ( $source instanceof WP_Error ) {
			return $source;
		}
		try {
			$estimate = $this->estimator->estimate( $source, $this->selection( $source, $request ), (int) $request['per_request'] );
		} catch ( JevException $error ) {
			return new WP_Error(
				'sortcapy_estimate_failed',
				$error->user_message(),
				array( 'status' => ErrorKind::NotConfigured === $error->kind || ErrorKind::KeyUnreadable === $error->kind ? 400 : 502 )
			);
		}
		return new WP_REST_Response( $estimate->to_array() );
	}

	/**
	 * POST /jobs.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function create_item( $request ) {
		$refusal = $this->demo->refusal();
		if ( null !== $refusal ) {
			return $refusal;
		}
		$source = $this->source( $request );
		if ( $source instanceof WP_Error ) {
			return $source;
		}
		$given    = $request['estimate'];
		$estimate = null;
		if ( is_array( $given ) && is_numeric( $given['low_nanos'] ?? null ) && is_numeric( $given['high_nanos'] ?? null ) ) {
			$low      = max( 0, (int) $given['low_nanos'] );
			$high     = max( $low, (int) $given['high_nanos'] );
			$estimate = new Estimate( 0, 1, 0.0, $low, $high, 0.0, $this->settings->price() );
		}

		$job = $this->jobs->start( $source, $this->selection( $source, $request ), $estimate, get_current_user_id(), (int) $request['per_request'] );
		if ( $job instanceof WP_Error ) {
			return $job;
		}
		$response = new WP_REST_Response( $this->jobs->describe( $job ) );
		$response->set_status( 201 );
		return $response;
	}

	/**
	 * POST /jobs/{id}/{operation}.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function operate( WP_REST_Request $request ) {
		$refusal = $this->demo->refusal();
		if ( null !== $refusal ) {
			return $refusal;
		}
		$id     = (int) $request['id'];
		$result = match ( (string) $request['operation'] ) {
			'tick'   => $this->jobs->tick( $id ),
			'pause'  => $this->jobs->pause( $id ),
			'resume' => $this->jobs->resume( $id ),
			default  => $this->jobs->cancel( $id ),
		};
		if ( $result instanceof WP_Error ) {
			return $result;
		}
		return new WP_REST_Response( $this->jobs->describe( $result ) );
	}

	/**
	 * Schema of a job.
	 *
	 * @return array<string, mixed>
	 */
	public function get_item_schema(): array {
		if ( null !== $this->schema ) {
			return $this->add_additional_fields_schema( $this->schema );
		}
		$integer      = array( 'type' => 'integer' );
		$this->schema = array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'sortcapy_job',
			'type'       => 'object',
			'properties' => array(
				'id'              => $integer,
				'source'          => array( 'type' => 'string' ),
				'source_label'    => array( 'type' => 'string' ),
				'status'          => array(
					'type' => 'string',
					'enum' => array( Job::RUNNING, Job::PAUSED, Job::CANCELLED, Job::DONE, Job::FAILED ),
				),
				'selection'       => array( 'type' => 'object' ),
				'total'           => $integer,
				'processed'       => $integer,
				'skipped'         => $integer,
				'failed'          => $integer,
				'handled'         => $integer,
				'batch_size'      => $integer,
				'next_allowed_at' => array(
					'type'   => array( 'string', 'null' ),
					'format' => 'date-time',
				),
				'estimate'        => array( 'type' => array( 'object', 'null' ) ),
				'spent_tokens'    => $integer,
				'spent_nanos'     => $integer,
				'last_error'      => array( 'type' => array( 'string', 'null' ) ),
				'error_message'   => array( 'type' => array( 'string', 'null' ) ),
				'stalled'         => array( 'type' => 'boolean' ),
				'eta_seconds'     => array( 'type' => array( 'integer', 'null' ) ),
				'created_at'      => array(
					'type'   => 'string',
					'format' => 'date-time',
				),
				'updated_at'      => array(
					'type'   => 'string',
					'format' => 'date-time',
				),
				'finished_at'     => array(
					'type'   => array( 'string', 'null' ),
					'format' => 'date-time',
				),
			),
		);
		return $this->add_additional_fields_schema( $this->schema );
	}

	/**
	 * Arguments of a selection.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function selection_args(): array {
		$day = array(
			'type'    => 'string',
			'pattern' => '^(\d{4}-\d{2}-\d{2})?$',
			'default' => '',
		);
		return array(
			'source'       => array(
				'description' => __( 'Source identifier.', 'sortcapy' ),
				'type'        => 'string',
				'required'    => true,
				'pattern'     => '^[a-z0-9_]{1,32}$',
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
				'description' => __( 'Objects sent in one request: fewer tokens, the same questions. 1 sends each object on its own.', 'sortcapy' ),
				'type'        => 'integer',
				'minimum'     => 1,
				'maximum'     => Pack::MAX_ITEMS,
				'default'     => 1,
			),
		);
	}

	/**
	 * The requested Source, if it can be classified in bulk.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return Source|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private function source( WP_REST_Request $request ) {
		$source = $this->jobs->source( (string) $request['source'] );
		if ( null === $source ) {
			return new WP_Error( 'sortcapy_unknown_source', __( 'This source cannot be classified in bulk on this site.', 'sortcapy' ), array( 'status' => 400 ) );
		}
		return $source;
	}

	/**
	 * The selection of a request.
	 *
	 * @param Source          $source  Source.
	 * @param WP_REST_Request $request Request.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private function selection( Source $source, WP_REST_Request $request ): BulkSelection {
		return BulkSelection::from_array(
			array(
				'status'       => $request['status'],
				'after'        => $request['after'],
				'before'       => $request['before'],
				'unclassified' => $request['unclassified'],
			),
			$source->bulk_statuses()
		);
	}
}
