<?php
/**
 * REST endpoints for the Sources.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Rest;

use SortCapy\Abilities\SubmitItem;
use SortCapy\Capabilities;
use SortCapy\Db\DecisionRepository;
use SortCapy\Jev\ProviderProfiles;
use SortCapy\Pipeline\RealtimeGate;
use SortCapy\Settings\Settings;
use SortCapy\Sources\Custom\CustomSource;
use SortCapy\Sources\Field;
use SortCapy\Sources\Images\SourceImages;
use SortCapy\Sources\Registry;
use SortCapy\Sources\Requirement;
use SortCapy\Sources\SettingsPresenter;
use SortCapy\Sources\SettingsSchema;
use SortCapy\Sources\SettingsUpdate;
use SortCapy\Sources\Source;
use SortCapy\Sources\SourceGroup;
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
	 * @param SettingsUpdate      $update   Partial updates.
	 * @param RealtimeGate        $gate     Whether a key is configured.
	 * @param Settings            $options   Provider and model.
	 * @param ProviderProfiles    $profiles  Providers and models.
	 * @param DecisionRepository  $decisions Decisions table (what an image costs, measured).
	 */
	public function __construct(
		private Registry $registry,
		private SourceSettingsStore $settings,
		private SettingsUpdate $update,
		private RealtimeGate $gate,
		private Settings $options,
		private ProviderProfiles $profiles,
		private DecisionRepository $decisions,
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
		foreach ( array_keys( SettingsSchema::update() ) as $name ) {
			if ( null !== $request->get_param( $name ) ) {
				$changes[ $name ] = $request->get_param( $name );
			}
		}

		$saved = $this->update->apply( $source, $changes );
		if ( $saved instanceof WP_Error ) {
			return $saved;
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
	public function describe( Source $source ): array {
		$outcomes = array();
		foreach ( $source->outcomes() as $id => $label ) {
			$outcomes[] = array(
				'id'    => $id,
				'label' => $label,
			);
		}

		$settings = $this->settings->get( $source );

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
			'group'               => SourceGroup::of( $source ),
			'available'           => $this->registry->is_available( $source ),
			'missing'             => array_map(
				static fn ( Requirement $requirement ): array => array(
					'plugin'  => $requirement->label,
					'message' => $requirement->message(),
				),
				$this->registry->missing( $source )
			),
			'enabled'             => $settings->enabled,
			'settings'            => SettingsPresenter::values( $settings ),
			'defaults'            => SettingsPresenter::values( $source->default_settings() ),
			'outcomes'            => $outcomes,
			'fields'              => $this->fields( $source, $settings ),
			'category_fields'     => array_map( static fn ( Field $field ): array => $field->to_array(), $source->category_fields() ),
			'categories_editable' => null === $source->derived_categories( $settings ),
			'flag_actions'        => $flag_actions,
			'flag_fields'         => array_map( static fn ( Field $field ): array => $field->to_array(), $source->flag_fields() ),
			'flag_examples'       => $source->flag_examples(),
			'max_flags'           => array() === $flag_actions ? 0 : SourceSettings::MAX_FLAGS,
			'custom'              => $source instanceof CustomSource ? array(
				'instructions' => $source->instructions(),
				'items_url'    => rest_url( HealthController::REST_NAMESPACE . '/sources/' . $source->id() . '/items' ),
				'ability'      => SubmitItem::NAME,
			) : null,
		);
	}

	/**
	 * The Source's fields; the "Send images" group says what an image costs
	 * with the selected model, or is greyed with the reason the model gets
	 * none (lot 20.3).
	 *
	 * @param Source         $source   Source.
	 * @param SourceSettings $settings Its settings.
	 * @return list<array<string, mixed>>
	 */
	private function fields( Source $source, SourceSettings $settings ): array {
		$fields = array_map( static fn ( Field $field ): array => $field->to_array(), $source->all_settings_fields() );
		if ( ! $source->supports_images() ) {
			return $fields;
		}

		$provider = $this->options->provider();
		$model    = $this->options->model_profile( $provider );
		$reason   = $model->images->sends() ? null : $model->images->reason_text( $model->label, $this->profiles->get( $provider )->label );
		$cost     = null === $reason ? SourceImages::cost_text( $model, $this->options->price( $provider ), SourceImages::side( $settings ), $this->decisions->image_tokens( $source->id(), $model->id ) ) : '';
		foreach ( $fields as $index => $field ) {
			if ( ! in_array( $field['id'], array( SourceImages::FIELD, SourceImages::FIELD_MAX, SourceImages::FIELD_SIDE ), true ) ) {
				continue;
			}
			$fields[ $index ]['disabled_reason'] = $reason;
			if ( SourceImages::FIELD === $field['id'] && '' !== $cost ) {
				$fields[ $index ]['description'] .= ' ' . $cost;
			}
		}
		return $fields;
	}

	/**
	 * 404 for an unknown Source.
	 */
	private function not_found(): WP_Error {
		return new WP_Error( 'sortcapy_source_not_found', __( 'This source does not exist.', 'sortcapy' ), array( 'status' => 404 ) );
	}

	/**
	 * Arguments of POST /sources/{id} (SettingsSchema::update()). Values are
	 * checked again, with the Source's own rules, by SourceSettings::from_array().
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function update_args(): array {
		return SettingsSchema::update();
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

		$values = SettingsSchema::values();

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
				'group'               => array(
					'description' => __( 'Group the source is listed under in SortCapy > Sources.', 'sortcapy' ),
					'type'        => 'string',
					'enum'        => array( SourceGroup::FORMS, SourceGroup::COMMENTS, SourceGroup::COMMUNITY, SourceGroup::MORE, SourceGroup::CUSTOM ),
					'readonly'    => true,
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
				'custom'              => array(
					'description' => __( 'For a custom source: its instructions, and the REST route and ability that send it items; null otherwise.', 'sortcapy' ),
					'type'        => array( 'object', 'null' ),
					'readonly'    => true,
					'properties'  => array(
						'instructions' => array( 'type' => 'string' ),
						'items_url'    => array( 'type' => 'string' ),
						'ability'      => array( 'type' => 'string' ),
					),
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
