<?php
/**
 * REST endpoints for the Sources.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Rest;

use InvalidArgumentException;
use SortCapy\Capabilities;
use SortCapy\Pipeline\RealtimeGate;
use SortCapy\Sources\Category;
use SortCapy\Sources\Field;
use SortCapy\Sources\Flag;
use SortCapy\Sources\Registry;
use SortCapy\Sources\Requirement;
use SortCapy\Sources\Source;
use SortCapy\Sources\SourceSettings;
use SortCapy\Sources\SourceSettingsStore;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * - GET  /sortcapy/v1/sources             every Source, available or not
 * - POST /sortcapy/v1/sources/{id}        partial update (enabled, thresholds, categories, options)
 * - POST /sortcapy/v1/sources/{id}/reset  restores the default thresholds and categories
 *
 * Every route requires manage_sortcapy.
 */
final class SourcesController extends WP_REST_Controller {

	/**
	 * Builds the controller.
	 *
	 * @param Registry            $registry Sources.
	 * @param SourceSettingsStore $settings Source settings.
	 * @param RealtimeGate        $gate     Whether a key is configured.
	 */
	public function __construct(
		private Registry $registry,
		private SourceSettingsStore $settings,
		private RealtimeGate $gate,
	) {
		$this->namespace = HealthController::REST_NAMESPACE;
		$this->rest_base = 'sources';
	}

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			HealthController::REST_NAMESPACE,
			'/sources',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(),
				),
				'schema' => array( $this, 'get_collection_schema' ),
			)
		);

		register_rest_route(
			HealthController::REST_NAMESPACE,
			'/sources/(?P<id>[a-z0-9_]{1,32})',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => $this->update_args(),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);

		register_rest_route(
			HealthController::REST_NAMESPACE,
			'/sources/(?P<id>[a-z0-9_]{1,32})/reset',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'reset_item' ),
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
	 * GET /sources.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_items( $request ) {
		$rejected = array();
		foreach ( $this->registry->rejected() as $id => $reason ) {
			$rejected[] = array(
				'id'     => (string) $id,
				'reason' => $reason,
			);
		}

		return new WP_REST_Response(
			array(
				'has_key'  => $this->gate->is_configured(),
				'sources'  => array_values( array_map( fn ( Source $source ): array => $this->describe( $source ), $this->registry->all() ) ),
				'rejected' => $rejected,
			),
			200
		);
	}

	/**
	 * POST /sources/{id}.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function update_item( $request ) {
		$source = $this->registry->get( (string) $request['id'] );
		if ( null === $source ) {
			return $this->not_found();
		}

		$changes = array();
		foreach ( array( 'enabled', 'auto_threshold', 'review_floor', 'categories', 'options', 'flags', 'category_thresholds' ) as $name ) {
			if ( null !== $request->get_param( $name ) ) {
				$changes[ $name ] = $request->get_param( $name );
			}
		}

		if ( true === ( $changes['enabled'] ?? null ) && ! $this->registry->is_available( $source ) ) {
			$missing = array_map( static fn ( Requirement $requirement ): string => $requirement->message(), $this->registry->missing( $source ) );
			return new WP_Error( 'sortcapy_source_unavailable', implode( ' ', $missing ), array( 'status' => 409 ) );
		}

		try {
			$this->settings->update( $source, $changes );
		} catch ( InvalidArgumentException $error ) {
			return new WP_Error( 'sortcapy_invalid_source_settings', $error->getMessage(), array( 'status' => 400 ) );
		}

		return new WP_REST_Response( $this->describe( $source ), 200 );
	}

	/**
	 * POST /sources/{id}/reset.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function reset_item( $request ) {
		$source = $this->registry->get( (string) $request['id'] );
		if ( null === $source ) {
			return $this->not_found();
		}
		$this->settings->reset( $source );
		return new WP_REST_Response( $this->describe( $source ), 200 );
	}

	/**
	 * One Source as returned by the API.
	 *
	 * @param Source $source Source.
	 * @return array<string, mixed>
	 */
	private function describe( Source $source ): array {
		$outcomes = array();
		foreach ( $source->outcomes() as $id => $label ) {
			$outcomes[] = array(
				'id'    => $id,
				'label' => $label,
			);
		}

		$settings = $this->settings->get( $source );
		$values   = static fn ( SourceSettings $s ): array => array(
			'auto_threshold'      => $s->auto_threshold,
			'review_floor'        => $s->review_floor,
			'categories'          => array_map(
				static fn ( Category $category ): array => array( 'options' => (object) $category->options ) + $category->to_array(),
				$s->categories
			),
			'options'             => (object) $s->options,
			'flags'               => array_map(
				static fn ( Flag $flag ): array => array( 'options' => (object) $flag->options ) + $flag->to_array(),
				$s->flags
			),
			'category_thresholds' => (object) $s->category_thresholds,
		);

		$flag_actions = array();
		foreach ( $source->flag_actions() as $id => $label ) {
			$flag_actions[] = array(
				'id'    => $id,
				'label' => $label,
			);
		}

		return array(
			'id'                  => $source->id(),
			'label'               => $source->label(),
			'description'         => $source->description(),
			'available'           => $this->registry->is_available( $source ),
			'missing'             => array_map(
				static fn ( Requirement $requirement ): array => array(
					'plugin'  => $requirement->label,
					'message' => $requirement->message(),
				),
				$this->registry->missing( $source )
			),
			'enabled'             => $settings->enabled,
			'settings'            => $values( $settings ),
			'defaults'            => $values( $source->default_settings() ),
			'outcomes'            => $outcomes,
			'fields'              => array_map( static fn ( Field $field ): array => $field->to_array(), $source->settings_fields() ),
			'category_fields'     => array_map( static fn ( Field $field ): array => $field->to_array(), $source->category_fields() ),
			'categories_editable' => null === $source->derived_categories( $settings ),
			'flag_actions'        => $flag_actions,
			'flag_fields'         => array_map( static fn ( Field $field ): array => $field->to_array(), $source->flag_fields() ),
			'flag_examples'       => $source->flag_examples(),
			'max_flags'           => array() === $flag_actions ? 0 : SourceSettings::MAX_FLAGS,
		);
	}

	/**
	 * 404 for an unknown Source.
	 */
	private function not_found(): WP_Error {
		return new WP_Error( 'sortcapy_source_not_found', __( 'This source does not exist.', 'sortcapy' ), array( 'status' => 404 ) );
	}

	/**
	 * Arguments of POST /sources/{id}. Values are checked again, with the
	 * Source's own rules, by SourceSettings::from_array().
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function update_args(): array {
		return array(
			'enabled'             => array(
				'description' => __( 'Whether the source classifies new items.', 'sortcapy' ),
				'type'        => 'boolean',
			),
			'auto_threshold'      => array(
				'description' => __( 'Confidence at or above which the category action is applied automatically.', 'sortcapy' ),
				'type'        => 'number',
				'minimum'     => 0,
				'maximum'     => 1,
			),
			'review_floor'        => array(
				'description' => __( 'Confidence below which items are held for review.', 'sortcapy' ),
				'type'        => 'number',
				'minimum'     => 0,
				'maximum'     => 1,
			),
			'category_thresholds' => array(
				'description'          => __( 'Automatic threshold of some categories (category identifier => threshold); the others use the automatic threshold. A null value removes one.', 'sortcapy' ),
				'type'                 => 'object',
				'additionalProperties' => array(
					'type'    => array( 'number', 'null' ),
					'minimum' => 0,
					'maximum' => 1,
				),
			),
			'categories'          => array(
				'description' => __( 'Categories, in display order.', 'sortcapy' ),
				'type'        => 'array',
				'minItems'    => SourceSettings::MIN_CATEGORIES,
				'maxItems'    => SourceSettings::MAX_CATEGORIES,
				'items'       => self::category_schema(),
			),
			'options'             => array(
				'description'          => __( 'Values of the source\'s own settings, checked against its fields.', 'sortcapy' ),
				'type'                 => 'object',
				'additionalProperties' => array( 'type' => array( 'boolean', 'integer', 'string', 'array' ) ),
			),
			'flags'               => array(
				'description' => __( 'Labels the owner defined (Source API 1.8), in display order.', 'sortcapy' ),
				'type'        => 'array',
				'maxItems'    => SourceSettings::MAX_FLAGS,
				'items'       => self::flag_schema(),
			),
		);
	}

	/**
	 * Schema of a category.
	 *
	 * @return array<string, mixed>
	 */
	private static function category_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'id', 'label', 'description', 'action' ),
			'properties'           => array(
				'id'          => array(
					'type'    => 'string',
					'pattern' => '^[a-z0-9_]{1,32}$',
				),
				'label'       => array(
					'type'      => 'string',
					'minLength' => 1,
					'maxLength' => Category::LABEL_MAX,
				),
				'description' => array(
					'type'      => 'string',
					'minLength' => 1,
					'maxLength' => Category::DESCRIPTION_MAX,
				),
				'action'      => array( 'type' => 'string' ),
				'options'     => array(
					'description'          => __( 'Values of the source\'s category fields (Source API 1.4), checked against them.', 'sortcapy' ),
					'type'                 => 'object',
					'additionalProperties' => array( 'type' => 'string' ),
				),
			),
		);
	}

	/**
	 * Schema of a label (Source API 1.8).
	 *
	 * @return array<string, mixed>
	 */
	private static function flag_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'id', 'label', 'description' ),
			'properties'           => array(
				'id'          => array(
					'type'    => 'string',
					'pattern' => '^[a-z0-9_]{1,32}$',
				),
				'label'       => array(
					'type'      => 'string',
					'minLength' => 1,
					'maxLength' => Flag::LABEL_MAX,
				),
				'description' => array(
					'description' => __( 'The yes/no statement the model reads, in English.', 'sortcapy' ),
					'type'        => 'string',
					'minLength'   => 1,
					'maxLength'   => Flag::DESCRIPTION_MAX,
				),
				'threshold'   => array(
					'description' => __( 'Probability of "yes" from which the label is set.', 'sortcapy' ),
					'type'        => 'number',
					'minimum'     => Flag::MIN_THRESHOLD,
					'maximum'     => Flag::MAX_THRESHOLD,
				),
				'actions'     => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
				'options'     => array(
					'description'          => __( 'Values of the source\'s label fields, checked against them.', 'sortcapy' ),
					'type'                 => 'object',
					'additionalProperties' => array( 'type' => 'string' ),
				),
			),
		);
	}

	/**
	 * Schema of one Source.
	 *
	 * @return array<string, mixed>
	 */
	public function get_item_schema() {
		if ( $this->schema ) {
			return $this->add_additional_fields_schema( $this->schema );
		}

		$values = array(
			'type'       => 'object',
			'properties' => array(
				'auto_threshold'      => array( 'type' => 'number' ),
				'review_floor'        => array( 'type' => 'number' ),
				'category_thresholds' => array(
					'type'                 => 'object',
					'additionalProperties' => array( 'type' => 'number' ),
				),
				'categories'          => array(
					'type'  => 'array',
					'items' => self::category_schema(),
				),
				'options'             => array( 'type' => 'object' ),
				'flags'               => array(
					'type'  => 'array',
					'items' => self::flag_schema(),
				),
			),
		);

		$this->schema = array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'sortcapy-source',
			'type'       => 'object',
			'properties' => array(
				'id'                  => array(
					'description' => __( 'Source identifier.', 'sortcapy' ),
					'type'        => 'string',
					'readonly'    => true,
				),
				'label'               => array(
					'type'     => 'string',
					'readonly' => true,
				),
				'description'         => array(
					'type'     => 'string',
					'readonly' => true,
				),
				'available'           => array(
					'description' => __( 'Whether every plugin the source needs is active.', 'sortcapy' ),
					'type'        => 'boolean',
					'readonly'    => true,
				),
				'missing'             => array(
					'type'     => 'array',
					'readonly' => true,
					'items'    => array(
						'type'       => 'object',
						'properties' => array(
							'plugin'  => array( 'type' => 'string' ),
							'message' => array( 'type' => 'string' ),
						),
					),
				),
				'enabled'             => array( 'type' => 'boolean' ),
				'fields'              => array(
					'description' => __( 'Settings of the source besides its thresholds and categories.', 'sortcapy' ),
					'type'        => 'array',
					'readonly'    => true,
					'items'       => array(
						'type'       => 'object',
						'properties' => array(
							'id'          => array( 'type' => 'string' ),
							'type'        => array(
								'type' => 'string',
								'enum' => array( Field::SELECT, Field::MULTISELECT, Field::TOGGLE, Field::NUMBER ),
							),
							'label'       => array( 'type' => 'string' ),
							'description' => array( 'type' => 'string' ),
							'default'     => array( 'type' => array( 'boolean', 'integer', 'string', 'array' ) ),
							'choices'     => array( 'type' => 'array' ),
							'depends_on'  => array( 'type' => array( 'string', 'null' ) ),
						),
					),
				),
				'category_fields'     => array(
					'description' => __( 'Fields every category carries (Source API 1.4): an e-mail address or a URL, optional.', 'sortcapy' ),
					'type'        => 'array',
					'readonly'    => true,
					'items'       => array(
						'type'       => 'object',
						'properties' => array(
							'id'          => array( 'type' => 'string' ),
							'type'        => array(
								'type' => 'string',
								'enum' => array( Field::EMAIL, Field::URL ),
							),
							'label'       => array( 'type' => 'string' ),
							'description' => array( 'type' => 'string' ),
						),
					),
				),
				'categories_editable' => array(
					'description' => __( 'False when the categories are computed from the settings (the terms of a taxonomy).', 'sortcapy' ),
					'type'        => 'boolean',
					'readonly'    => true,
				),
				'flag_actions'        => array(
					'description' => __( 'Actions a label can take (Source API 1.8); empty when the source takes no labels.', 'sortcapy' ),
					'type'        => 'array',
					'readonly'    => true,
					'items'       => array(
						'type'       => 'object',
						'properties' => array(
							'id'    => array( 'type' => 'string' ),
							'label' => array( 'type' => 'string' ),
						),
					),
				),
				'flag_fields'         => array(
					'description' => __( 'Fields every label carries: an e-mail address or a URL, optional.', 'sortcapy' ),
					'type'        => 'array',
					'readonly'    => true,
					'items'       => array( 'type' => 'object' ),
				),
				'flag_examples'       => array(
					'description' => __( 'Labels the screen offers to add in one click.', 'sortcapy' ),
					'type'        => 'array',
					'readonly'    => true,
					'items'       => array(
						'type'       => 'object',
						'properties' => array(
							'label'       => array( 'type' => 'string' ),
							'description' => array( 'type' => 'string' ),
						),
					),
				),
				'max_flags'           => array(
					'description' => __( 'Most labels of the source (0: no labels).', 'sortcapy' ),
					'type'        => 'integer',
					'readonly'    => true,
				),
				'settings'            => $values,
				'defaults'            => $values + array( 'readonly' => true ),
				'outcomes'            => array(
					'type'     => 'array',
					'readonly' => true,
					'items'    => array(
						'type'       => 'object',
						'properties' => array(
							'id'    => array( 'type' => 'string' ),
							'label' => array( 'type' => 'string' ),
						),
					),
				),
			),
		);

		return $this->add_additional_fields_schema( $this->schema );
	}

	/**
	 * Schema of GET /sources.
	 *
	 * @return array<string, mixed>
	 */
	public function get_collection_schema(): array {
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'sortcapy-sources',
			'type'       => 'object',
			'properties' => array(
				'has_key'  => array(
					'description' => __( 'Whether an API key is configured for the selected provider.', 'sortcapy' ),
					'type'        => 'boolean',
				),
				'sources'  => array(
					'type'  => 'array',
					'items' => $this->get_item_schema(),
				),
				'rejected' => array(
					'description' => __( 'Sources that could not be registered, and why.', 'sortcapy' ),
					'type'        => 'array',
					'items'       => array(
						'type'       => 'object',
						'properties' => array(
							'id'     => array( 'type' => 'string' ),
							'reason' => array( 'type' => 'string' ),
						),
					),
				),
			),
		);
	}
}
