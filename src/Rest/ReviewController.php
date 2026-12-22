<?php
/**
 * REST endpoints for decisions and the review queue.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Rest;

use SortCapy\Capabilities;
use SortCapy\Db\DecisionQuery;
use SortCapy\Db\DecisionRepository;
use SortCapy\Pipeline\Decision;
use SortCapy\Review\DecisionPresenter;
use SortCapy\Review\Reviewer;
use SortCapy\Stats\DayBounds;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * - GET  /sortcapy/v1/decisions       decisions, newest first, filterable
 * - GET  /sortcapy/v1/decisions/{id}  one decision with its feedback rows
 * - GET  /sortcapy/v1/review          the queue: latest decision of each object
 *                                     waiting for a human, oldest first; or,
 *                                     with view=history, of every object
 * - POST /sortcapy/v1/review          confirm, correct or reclassify 1 to 100 decisions
 *
 * Every route requires review_sortcapy; each object is also checked with its
 * Source's can_review() (for comments, edit_comment). The REST nonce of
 * apiFetch protects the cookie session against CSRF.
 */
final class ReviewController extends WP_REST_Controller {

	public const MAX_IDS = 100;

	/**
	 * Views of GET /review: what waits for a person, or everything.
	 */
	public const VIEW_QUEUE   = 'queue';
	public const VIEW_HISTORY = 'history';

	/**
	 * Builds the controller.
	 *
	 * @param DecisionRepository $decisions Decisions table.
	 * @param DecisionPresenter  $presenter Row formatting.
	 * @param Reviewer           $reviewer  Review actions.
	 * @param DemoGuard          $demo      Refuses changes in demo mode.
	 * @param DayBounds          $days      Local days to UTC datetimes.
	 */
	public function __construct(
		private DecisionRepository $decisions,
		private DecisionPresenter $presenter,
		private Reviewer $reviewer,
		private DemoGuard $demo,
		private DayBounds $days,
	) {
		$this->namespace = HealthController::REST_NAMESPACE;
		$this->rest_base = 'decisions';
	}

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			HealthController::REST_NAMESPACE,
			'/decisions',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => $this->get_collection_params(),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);

		register_rest_route(
			HealthController::REST_NAMESPACE,
			'/decisions/(?P<id>\d+)',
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
			'/review',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_queue' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => $this->queue_params(),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'post_review' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => $this->review_args(),
				),
				'schema' => array( $this, 'get_queue_schema' ),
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
			__( 'Sorry, you are not allowed to review SortCapy decisions.', 'sortcapy' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * GET /decisions.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_items( $request ) {
		$page     = (int) $request['page'];
		$per_page = (int) $request['per_page'];
		$result   = $this->decisions->search(
			new DecisionQuery(
				source: (string) $request['source'],
				status: (string) $request['status'],
				label: (string) $request['label'],
				object_type: (string) $request['object_type'],
				object_id: (int) $request['object_id'],
				latest: (bool) $request['latest'],
				page: $page,
				per_page: $per_page,
				since: $this->since( $request ),
				until: $this->until( $request ),
			)
		);

		$response = new WP_REST_Response( $this->presenter->present_all( $result['rows'] ), 200 );
		$response->header( 'X-WP-Total', (string) $result['total'] );
		$response->header( 'X-WP-TotalPages', (string) (int) ceil( $result['total'] / max( 1, $per_page ) ) );
		return $response;
	}

	/**
	 * GET /decisions/{id}.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_item( $request ) {
		$row = $this->decisions->find( (int) $request['id'] );
		if ( null === $row ) {
			return new WP_Error( 'sortcapy_decision_not_found', __( 'This decision does not exist.', 'sortcapy' ), array( 'status' => 404 ) );
		}
		return new WP_REST_Response( $this->presenter->present_with_feedback( $row ), 200 );
	}

	/**
	 * GET /review.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_queue( $request ) {
		$per_page = (int) $request['per_page'];
		$query    = self::VIEW_HISTORY === $request['view']
			? DecisionQuery::history( (string) $request['source'], (string) $request['status'], (string) $request['label'], $this->since( $request ), $this->until( $request ), (int) $request['page'], $per_page )
			: DecisionQuery::queue( (string) $request['source'], (string) $request['status'], (int) $request['page'], $per_page, (string) $request['label'], (string) $request['order'] );
		$result   = $this->decisions->search( $query );
		$pages    = (int) ceil( $result['total'] / max( 1, $per_page ) );

		$response = new WP_REST_Response(
			array(
				'items'       => $this->presenter->present_all( $result['rows'] ),
				'total'       => $result['total'],
				'total_pages' => $pages,
				'waiting'     => $this->decisions->queue_size(),
				'sources'     => $this->presenter->sources(),
			),
			200
		);
		$response->header( 'X-WP-Total', (string) $result['total'] );
		$response->header( 'X-WP-TotalPages', (string) $pages );
		return $response;
	}

	/**
	 * First moment of the period asked for, '' without one.
	 *
	 * @param WP_REST_Request $request Request.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private function since( WP_REST_Request $request ): string {
		$day = (string) $request['after'];
		return '' === $day ? '' : $this->days->start( $day );
	}

	/**
	 * End of the last day of the period asked for, '' without one.
	 *
	 * @param WP_REST_Request $request Request.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private function until( WP_REST_Request $request ): string {
		$day = (string) $request['before'];
		return '' === $day ? '' : $this->days->end( $day );
	}

	/**
	 * Whether a value is empty or a real date.
	 *
	 * @param mixed $value Value of the parameter.
	 */
	public static function is_day( mixed $value ): bool {
		if ( '' === $value ) {
			return true;
		}
		return is_string( $value ) && 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts ) && checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] );
	}

	/**
	 * POST /review: one action on several decisions. Each one succeeds or
	 * fails on its own; the response lists both.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function post_review( $request ) {
		$refusal = $this->demo->refusal();
		if ( null !== $refusal ) {
			return $refusal;
		}
		$action = (string) $request['action'];
		$label  = is_string( $request['label'] ) && '' !== $request['label'] ? $request['label'] : null;
		$ids    = array_values( array_unique( array_map( 'intval', (array) $request['ids'] ) ) );

		$results = array();
		foreach ( $ids as $id ) {
			$outcome = $this->reviewer->review( $id, $action, $label, get_current_user_id() );
			if ( $outcome instanceof WP_Error ) {
				$results[] = array(
					'id'      => $id,
					'ok'      => false,
					'code'    => (string) $outcome->get_error_code(),
					'message' => $outcome->get_error_message(),
					'applied' => null,
				);
				continue;
			}
			$results[] = array(
				'id'      => $id,
				'ok'      => true,
				'code'    => null,
				'message' => null,
				'applied' => $outcome['applied'],
			);
		}

		$done = count( array_filter( $results, static fn ( array $result ): bool => $result['ok'] ) );
		return new WP_REST_Response(
			array(
				'action'  => $action,
				'done'    => $done,
				'failed'  => count( $results ) - $done,
				'results' => $results,
			),
			200
		);
	}

	/**
	 * Parameters of GET /decisions.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function get_collection_params() {
		$day = array(
			'type'              => 'string',
			'default'           => '',
			'validate_callback' => static fn ( mixed $value ): bool => self::is_day( $value ),
		);
		return array(
			'page'        => array(
				'description' => __( 'Page of the collection.', 'sortcapy' ),
				'type'        => 'integer',
				'default'     => 1,
				'minimum'     => 1,
			),
			'per_page'    => array(
				'description' => __( 'Maximum number of items per page.', 'sortcapy' ),
				'type'        => 'integer',
				'default'     => 20,
				'minimum'     => 1,
				'maximum'     => DecisionQuery::MAX_PER_PAGE,
			),
			'source'      => array(
				'description' => __( 'Only decisions of this source.', 'sortcapy' ),
				'type'        => 'string',
				'default'     => '',
				'pattern'     => '^[a-z0-9_]{0,32}$',
			),
			'status'      => array(
				'description' => __( 'Only decisions with this status.', 'sortcapy' ),
				'type'        => 'string',
				'default'     => '',
				'enum'        => array( '', Decision::AUTO, Decision::SUGGESTED, Decision::PENDING_REVIEW, Decision::ERROR ),
			),
			'label'       => array(
				'description' => __( 'Only decisions with this category.', 'sortcapy' ),
				'type'        => 'string',
				'default'     => '',
				'pattern'     => '^[a-z0-9_]{0,32}$',
			),
			'object_type' => array(
				'description' => __( 'Only decisions about this kind of object.', 'sortcapy' ),
				'type'        => 'string',
				'default'     => '',
				'pattern'     => '^[a-z0-9_]{0,20}$',
			),
			'object_id'   => array(
				'description' => __( 'Only decisions about this object.', 'sortcapy' ),
				'type'        => 'integer',
				'default'     => 0,
				'minimum'     => 0,
			),
			'latest'      => array(
				'description' => __( 'Only the latest decision of each object.', 'sortcapy' ),
				'type'        => 'boolean',
				'default'     => false,
			),
			'after'       => array( 'description' => __( 'Only decisions made from this day, YYYY-MM-DD in the time zone of the site.', 'sortcapy' ) ) + $day,
			'before'      => array( 'description' => __( 'Only decisions made until this day included, YYYY-MM-DD in the time zone of the site.', 'sortcapy' ) ) + $day,
		);
	}

	/**
	 * Parameters of GET /review.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function queue_params(): array {
		$params           = $this->get_collection_params();
		$params['status'] = array(
			'description' => __( 'Queue: pending_review (low confidence) or error (no answer), both by default; blocked lists the spam blocked with confidence instead. History: automatic, reviewed or queue (still waiting), all by default.', 'sortcapy' ),
			'type'        => 'string',
			'default'     => '',
			'enum'        => array( '', Decision::PENDING_REVIEW, Decision::ERROR, DecisionQuery::BLOCKED, DecisionQuery::AUTOMATIC, DecisionQuery::REVIEWED, DecisionQuery::QUEUE ),
		);
		$params['view']   = array(
			'description' => __( 'queue: what waits for a person. history: the latest decision about every item, newest first.', 'sortcapy' ),
			'type'        => 'string',
			'default'     => self::VIEW_QUEUE,
			'enum'        => array( self::VIEW_QUEUE, self::VIEW_HISTORY ),
		);
		$params['order']  = array(
			'description' => __( 'Order of the queue: asc (oldest first), desc (newest first) or least_sure.', 'sortcapy' ),
			'type'        => 'string',
			'default'     => DecisionQuery::OLDEST_FIRST,
			'enum'        => array( DecisionQuery::OLDEST_FIRST, DecisionQuery::NEWEST_FIRST, DecisionQuery::LEAST_SURE ),
		);
		unset( $params['object_type'], $params['object_id'], $params['latest'] );
		return $params;
	}

	/**
	 * Arguments of POST /review.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function review_args(): array {
		return array(
			'action' => array(
				'description' => __( 'confirm the label, correct it, or reclassify the item with the model.', 'sortcapy' ),
				'type'        => 'string',
				'required'    => true,
				'enum'        => Reviewer::actions(),
			),
			'ids'    => array(
				'description' => __( 'Decision identifiers.', 'sortcapy' ),
				'type'        => 'array',
				'required'    => true,
				'minItems'    => 1,
				'maxItems'    => self::MAX_IDS,
				'items'       => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			),
			'label'  => array(
				'description' => __( 'Category chosen by the reviewer (correct only).', 'sortcapy' ),
				'type'        => 'string',
				'pattern'     => '^[a-z0-9_]{1,32}$',
			),
		);
	}

	/**
	 * Schema of one decision.
	 *
	 * @return array<string, mixed>
	 */
	public function get_item_schema() {
		if ( $this->schema ) {
			return $this->add_additional_fields_schema( $this->schema );
		}

		$nullable_string = array(
			'type'     => array( 'string', 'null' ),
			'readonly' => true,
		);

		$this->schema = array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'sortcapy-decision',
			'type'       => 'object',
			'properties' => array(
				'id'             => array(
					'description' => __( 'Decision identifier.', 'sortcapy' ),
					'type'        => 'integer',
					'readonly'    => true,
				),
				'source'         => array(
					'type'     => 'string',
					'readonly' => true,
				),
				'source_label'   => array(
					'type'     => 'string',
					'readonly' => true,
				),
				'object_type'    => array(
					'type'     => 'string',
					'readonly' => true,
				),
				'object_id'      => array(
					'type'     => 'integer',
					'readonly' => true,
				),
				'context'        => array(
					'type'     => 'string',
					'enum'     => array( Decision::CONTEXT_REALTIME, Decision::CONTEXT_RECHECK, Decision::CONTEXT_BULK, Decision::CONTEXT_IMAGES ),
					'readonly' => true,
				),
				'label'          => array( 'description' => __( 'Category chosen by the model, null when the attempt failed.', 'sortcapy' ) ) + $nullable_string,
				'label_name'     => $nullable_string,
				'confidence'     => array(
					'type'     => array( 'number', 'null' ),
					'readonly' => true,
				),
				'status'         => array(
					'type'     => 'string',
					'enum'     => array( Decision::AUTO, Decision::SUGGESTED, Decision::PENDING_REVIEW, Decision::ERROR ),
					'readonly' => true,
				),
				'error_code'     => $nullable_string,
				'applied_action' => $nullable_string,
				'action_label'   => array( 'description' => __( 'Name of the applied action.', 'sortcapy' ) ) + $nullable_string,
				'reviewer'       => array(
					'description' => __( 'Who confirmed or corrected the decision.', 'sortcapy' ),
					'type'        => array( 'object', 'null' ),
					'readonly'    => true,
					'properties'  => array(
						'name' => array( 'type' => 'string' ),
						'you'  => array( 'type' => 'boolean' ),
					),
				),
				'answer'         => array( 'description' => __( 'Category a person chose last, null when nobody did.', 'sortcapy' ) ) + $nullable_string,
				'answer_name'    => $nullable_string,
				'provider'       => array(
					'type'     => 'string',
					'readonly' => true,
				),
				'model'          => array(
					'description' => __( 'Model version that answered.', 'sortcapy' ),
					'type'        => 'string',
					'readonly'    => true,
				),
				'prompt_version' => array(
					'description' => __( 'Hash of the questions sent.', 'sortcapy' ),
					'type'        => 'string',
					'readonly'    => true,
				),
				'latency_ms'     => array(
					'type'     => array( 'integer', 'null' ),
					'readonly' => true,
				),
				'cost_nanos'     => array(
					'description' => __( 'Cost of the call in billionths of a US dollar.', 'sortcapy' ),
					'type'        => 'integer',
					'readonly'    => true,
				),
				'created_at'     => array(
					'type'     => 'string',
					'format'   => 'date-time',
					'readonly' => true,
				),
				'reviewed_at'    => array(
					'type'     => array( 'string', 'null' ),
					'format'   => 'date-time',
					'readonly' => true,
				),
				'reviewed_by'    => array(
					'type'     => array( 'integer', 'null' ),
					'readonly' => true,
				),
				'can_review'     => array(
					'description' => __( 'Whether the current user may review this item.', 'sortcapy' ),
					'type'        => 'boolean',
					'readonly'    => true,
				),
				'object'         => array(
					'description' => __( 'What the item is, when the current user may review it; null otherwise or when it was deleted.', 'sortcapy' ),
					'type'        => array( 'object', 'null' ),
					'readonly'    => true,
					'properties'  => array(
						'title'   => array( 'type' => 'string' ),
						'excerpt' => array( 'type' => 'string' ),
						'author'  => array( 'type' => 'string' ),
						'url'     => array( 'type' => 'string' ),
						'state'   => array( 'type' => 'string' ),
					),
				),
				'feedback'       => array(
					'description' => __( 'Human signals about this decision (single decision only).', 'sortcapy' ),
					'type'        => 'array',
					'readonly'    => true,
					'items'       => array(
						'type'       => 'object',
						'properties' => array(
							'id'            => array( 'type' => 'integer' ),
							'predicted'     => array( 'type' => array( 'string', 'null' ) ),
							'label'         => array( 'type' => 'string' ),
							'is_correct'    => array( 'type' => 'boolean' ),
							'feedback_type' => array(
								'type' => 'string',
								'enum' => array( 'confirmed', 'corrected', 'implicit_status_change' ),
							),
							'user_id'       => array( 'type' => array( 'integer', 'null' ) ),
							'created_at'    => array(
								'type'   => 'string',
								'format' => 'date-time',
							),
						),
					),
				),
			),
		);

		return $this->add_additional_fields_schema( $this->schema );
	}

	/**
	 * Schema of GET and POST /review.
	 *
	 * @return array<string, mixed>
	 */
	public function get_queue_schema(): array {
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'sortcapy-review',
			'type'       => 'object',
			'properties' => array(
				'items'       => array(
					'description' => __( 'GET: decisions waiting for a human, oldest first.', 'sortcapy' ),
					'type'        => 'array',
					'items'       => $this->get_item_schema(),
				),
				'total'       => array( 'type' => 'integer' ),
				'total_pages' => array( 'type' => 'integer' ),
				'waiting'     => array(
					'description' => __( 'GET: number of items waiting for a person, whatever the filters.', 'sortcapy' ),
					'type'        => 'integer',
				),
				'sources'     => array(
					'description' => __( 'GET: every source and the categories a reviewer can choose.', 'sortcapy' ),
					'type'        => 'array',
					'items'       => array(
						'type'       => 'object',
						'properties' => array(
							'id'           => array( 'type' => 'string' ),
							'label'        => array( 'type' => 'string' ),
							'review_floor' => array( 'type' => 'number' ),
							'categories'   => array(
								'type'  => 'array',
								'items' => array(
									'type'       => 'object',
									'properties' => array(
										'id'             => array( 'type' => 'string' ),
										'label'          => array( 'type' => 'string' ),
										'description'    => array( 'type' => 'string' ),
										'action'         => array( 'type' => 'string' ),
										'action_label'   => array( 'type' => 'string' ),
										'auto_threshold' => array( 'type' => 'number' ),
									),
								),
							),
						),
					),
				),
				'action'      => array(
					'description' => __( 'POST: the action applied.', 'sortcapy' ),
					'type'        => 'string',
					'enum'        => Reviewer::actions(),
				),
				'done'        => array( 'type' => 'integer' ),
				'failed'      => array( 'type' => 'integer' ),
				'results'     => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'id'      => array( 'type' => 'integer' ),
							'ok'      => array( 'type' => 'boolean' ),
							'code'    => array( 'type' => array( 'string', 'null' ) ),
							'message' => array( 'type' => array( 'string', 'null' ) ),
							'applied' => array( 'type' => array( 'string', 'null' ) ),
						),
					),
				),
			),
		);
	}
}
