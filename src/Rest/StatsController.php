<?php
/**
 * REST endpoint for the dashboard figures.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Rest;

use SortCapy\Capabilities;
use SortCapy\Pipeline\RealtimeGate;
use SortCapy\Pipeline\Shadow;
use SortCapy\Review\Stats;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * GET /sortcapy/v1/stats?days=30 (review_sortcapy): see Review\Stats.
 */
final class StatsController extends WP_REST_Controller {

	/**
	 * Builds the controller.
	 *
	 * @param Stats        $stats Report.
	 * @param RealtimeGate $gate   Whether a key is configured.
	 * @param Shadow       $shadow The shadow model's spending.
	 */
	public function __construct( private Stats $stats, private RealtimeGate $gate, private Shadow $shadow ) {
		$this->namespace = HealthController::REST_NAMESPACE;
		$this->rest_base = 'stats';
	}

	/**
	 * Registers the route.
	 */
	public function register_routes(): void {
		register_rest_route(
			HealthController::REST_NAMESPACE,
			'/stats',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(
						'days' => array(
							'description' => __( 'Number of days covered, today included.', 'sortcapy' ),
							'type'        => 'integer',
							'default'     => Stats::DEFAULT_DAYS,
							'minimum'     => 1,
							'maximum'     => Stats::MAX_DAYS,
						),
					),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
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
	 * GET /stats.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_item( $request ) {
		$days   = (int) $request['days'];
		$now    = time();
		$report = array( 'has_key' => $this->gate->is_configured() ) + $this->stats->report( $days, $now );

		$report['previous'] = $this->stats->previous( $days, $now );
		// What the shadow model spent this month, apart from the decisions'
		// cost: the Cost tile keeps the real cost alone.
		$shadow           = $this->shadow->describe();
		$report['shadow'] = array(
			'enabled'     => $shadow['enabled'],
			'model_label' => $shadow['model_label'],
			'spent_nanos' => $shadow['spent_nanos'],
			'cap_nanos'   => $shadow['cap_nanos'],
		);
		return new WP_REST_Response( $report, 200 );
	}

	/**
	 * Schema of the report.
	 *
	 * @return array<string, mixed>
	 */
	public function get_item_schema() {
		if ( $this->schema ) {
			return $this->add_additional_fields_schema( $this->schema );
		}

		$share    = array(
			'description' => __( 'Share between 0 and 1, null when there is no data.', 'sortcapy' ),
			'type'        => array( 'number', 'null' ),
		);
		$integer  = array( 'type' => 'integer' );
		$versions = array(
			'type'  => 'array',
			'items' => array(
				'type'       => 'object',
				'properties' => array(
					'model'          => array( 'type' => 'string' ),
					'prompt_version' => array( 'type' => 'string' ),
					'current'        => array(
						'description' => __( 'Whether these are the questions sent today.', 'sortcapy' ),
						'type'        => 'boolean',
					),
					'feedback'       => $integer,
					'correct'        => $integer,
					'accuracy'       => $share,
				),
			),
		);

		$this->schema = array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'sortcapy-stats',
			'type'       => 'object',
			'properties' => array(
				'has_key'     => array(
					'description' => __( 'Whether an API key is configured for the selected provider.', 'sortcapy' ),
					'type'        => 'boolean',
				),
				'period'      => array(
					'type'       => 'object',
					'properties' => array(
						'days'  => $integer,
						'since' => array(
							'type'   => 'string',
							'format' => 'date-time',
						),
						'until' => array(
							'type'   => 'string',
							'format' => 'date-time',
						),
					),
				),
				'totals'      => array(
					'type'       => 'object',
					'properties' => array(
						'decisions'  => $integer,
						'errors'     => $integer,
						'error_rate' => $share,
						'cost_nanos' => array(
							'description' => __( 'Total cost in billionths of a US dollar.', 'sortcapy' ),
							'type'        => 'integer',
						),
						'feedback'   => array(
							'description' => __( 'Reviewed decisions with a prediction (latest signal of each).', 'sortcapy' ),
							'type'        => 'integer',
						),
						'correct'    => $integer,
						'accuracy'   => $share,
					),
				),
				'by_status'   => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'status' => array( 'type' => 'string' ),
							'count'  => $integer,
						),
					),
				),
				'spam'        => array(
					'description' => __( 'Decisions of a spam category (spam, bot): applied automatically (stopped) or waiting for a human (held).', 'sortcapy' ),
					'type'        => 'object',
					'properties'  => array(
						'stopped' => $integer,
						'held'    => $integer,
					),
				),
				'by_category' => array(
					'description' => __( 'Decisions per source and category, in the order of the sources; failed calls left out.', 'sortcapy' ),
					'type'        => 'array',
					'items'       => array(
						'type'       => 'object',
						'properties' => array(
							'source'       => array( 'type' => 'string' ),
							'source_label' => array( 'type' => 'string' ),
							'category'     => array( 'type' => 'string' ),
							'label'        => array( 'type' => 'string' ),
							'decisions'    => $integer,
							'auto'         => $integer,
						),
					),
				),
				'by_day'      => array(
					'description' => __( 'Decisions per day (site time zone), empty days included.', 'sortcapy' ),
					'type'        => 'array',
					'items'       => array(
						'type'       => 'object',
						'properties' => array(
							'date'    => array(
								'type'   => 'string',
								'format' => 'date',
							),
							'total'   => $integer,
							'sources' => array(
								'type'                 => 'object',
								'additionalProperties' => $integer,
							),
							'failed'  => array(
								'description'          => __( 'Part of the decisions of each source that got no answer.', 'sortcapy' ),
								'type'                 => 'object',
								'additionalProperties' => $integer,
							),
						),
					),
				),
				'sources'     => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'id'                     => array( 'type' => 'string' ),
							'label'                  => array( 'type' => 'string' ),
							'registered'             => array( 'type' => 'boolean' ),
							'decisions'              => $integer,
							'errors'                 => $integer,
							'cost_nanos'             => $integer,
							'feedback'               => $integer,
							'correct'                => $integer,
							'accuracy'               => $share,
							'current_prompt_version' => array( 'type' => array( 'string', 'null' ) ),
							'versions'               => $versions,
						),
					),
				),
				'calibration' => array(
					'description' => __( 'Accuracy per confidence band of 0.1.', 'sortcapy' ),
					'type'        => 'array',
					'items'       => array(
						'type'       => 'object',
						'properties' => array(
							'from'            => array( 'type' => 'number' ),
							'to'              => array( 'type' => 'number' ),
							'feedback'        => $integer,
							'correct'         => $integer,
							'accuracy'        => $share,
							'mean_confidence' => array( 'type' => array( 'number', 'null' ) ),
						),
					),
				),
				'latency'     => array(
					'description' => __( 'Latency of answered calls, in milliseconds.', 'sortcapy' ),
					'type'        => 'object',
					'properties'  => array(
						'p50'         => array( 'type' => array( 'integer', 'null' ) ),
						'p95'         => array( 'type' => array( 'integer', 'null' ) ),
						'samples'     => $integer,
						'approximate' => array(
							'description' => __( 'Whether the percentiles were read from the daily statistics (a histogram) rather than from every call.', 'sortcapy' ),
							'type'        => 'boolean',
						),
					),
				),
				'errors'      => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'code'  => array( 'type' => 'string' ),
							'count' => $integer,
						),
					),
				),
				'shadow'      => array(
					'description' => __( 'What the shadow model spent this calendar month, in billionths of a US dollar, and its cap.', 'sortcapy' ),
					'type'        => 'object',
					'properties'  => array(
						'enabled'     => array( 'type' => 'boolean' ),
						'model_label' => array( 'type' => array( 'string', 'null' ) ),
						'spent_nanos' => $integer,
						'cap_nanos'   => $integer,
					),
				),
				'queue'       => array(
					'type'       => 'object',
					'properties' => array(
						'size'   => $integer,
						'oldest' => array(
							'description' => __( 'When the oldest item waiting for review was classified.', 'sortcapy' ),
							'type'        => array( 'string', 'null' ),
							'format'      => 'date-time',
						),
					),
				),
				'previous'    => array(
					'description' => __( 'The main figures of the period just before, as long. Null when there is no data from its first day.', 'sortcapy' ),
					'type'        => array( 'object', 'null' ),
					'properties'  => array(
						'decisions'    => $integer,
						'errors'       => $integer,
						'spam_stopped' => $integer,
						'cost_nanos'   => $integer,
						'feedback'     => $integer,
						'accuracy'     => $share,
					),
				),
			),
		);

		return $this->add_additional_fields_schema( $this->schema );
	}
}
