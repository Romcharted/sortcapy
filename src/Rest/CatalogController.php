<?php
/**
 * REST route of SortCapy > Catalog.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Rest;

use SortCapy\Capabilities;
use SortCapy\Catalog\SourcePlugins;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * GET /sortcapy/v1/catalog: the curated Source plugins with their install
 * state, the installed plugins that add Sources, and what the current user
 * may do. Read-only: installing and activating go through core's own
 * /wp/v2/plugins routes, which check install_plugins and activate_plugins
 * themselves (map_meta_cap() refuses install_plugins with
 * DISALLOW_FILE_MODS, and to anyone but a super admin on a network).
 */
final class CatalogController extends WP_REST_Controller {

	/**
	 * Builds the controller.
	 *
	 * @param SourcePlugins $plugins Install state.
	 */
	public function __construct( private SourcePlugins $plugins ) {
		$this->namespace = HealthController::REST_NAMESPACE;
		$this->rest_base = 'catalog';
	}

	/**
	 * Registers the route.
	 */
	public function register_routes(): void {
		register_rest_route(
			HealthController::REST_NAMESPACE,
			'/catalog',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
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
	public function get_items_permissions_check( $request ) {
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
	 * GET /catalog.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_items( $request ) {
		return new WP_REST_Response(
			array(
				'entries'     => $this->plugins->entries(),
				'installed'   => $this->plugins->installed(),
				'built_in'    => $this->plugins->built_in(),
				'api_version' => SORTCAPY_API_VERSION,
				'permissions' => array(
					'can_install'       => current_user_can( 'install_plugins' ),
					'can_activate'      => current_user_can( 'activate_plugins' ),
					// The context core's map_meta_cap() asks for install_plugins.
					'file_mods_allowed' => wp_is_file_mod_allowed( 'capability_update_core' ),
					'multisite'         => is_multisite(),
				),
			),
			200
		);
	}

	/**
	 * Schema of the response.
	 *
	 * @return array<string, mixed>
	 */
	public function get_item_schema() {
		if ( is_array( $this->schema ) ) {
			return $this->add_additional_fields_schema( $this->schema );
		}

		$state = array(
			'type' => 'string',
			'enum' => array( SourcePlugins::NOT_INSTALLED, SourcePlugins::INACTIVE, SourcePlugins::ACTIVE ),
		);

		$this->schema = array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'sortcapy_catalog',
			'type'       => 'object',
			'properties' => array(
				'entries'     => array(
					'description' => __( 'Curated plugins that add sources, from WordPress.org.', 'sortcapy' ),
					'type'        => 'array',
					'readonly'    => true,
					'items'       => array(
						'type'       => 'object',
						'properties' => array(
							'slug'            => array( 'type' => 'string' ),
							'name'            => array( 'type' => 'string' ),
							'description'     => array( 'type' => 'string' ),
							'author'          => array( 'type' => 'string' ),
							'sources'         => array(
								'type'  => 'array',
								'items' => array( 'type' => 'string' ),
							),
							'integrates_with' => array(
								'type'  => 'array',
								'items' => array(
									'type'       => 'object',
									'properties' => array(
										'name'  => array( 'type' => 'string' ),
										'slug'  => array( 'type' => 'string' ),
										'state' => array( 'type' => 'string' ),
									),
								),
							),
							'min_api'         => array( 'type' => 'string' ),
							'tags'            => array(
								'type'  => 'array',
								'items' => array( 'type' => 'string' ),
							),
							'url'             => array(
								'type'   => 'string',
								'format' => 'uri',
							),
							'state'           => $state,
							'plugin'          => array(
								'description' => __( 'Plugin identifier of the /wp/v2/plugins routes, empty when not installed.', 'sortcapy' ),
								'type'        => 'string',
							),
							'api_ok'          => array( 'type' => 'boolean' ),
						),
					),
				),
				'installed'   => array(
					'description' => __( 'Installed plugins that add sources.', 'sortcapy' ),
					'type'        => 'array',
					'readonly'    => true,
					'items'       => array(
						'type'       => 'object',
						'properties' => array(
							'plugin'       => array( 'type' => 'string' ),
							'name'         => array( 'type' => 'string' ),
							'version'      => array( 'type' => 'string' ),
							'author'       => array( 'type' => 'string' ),
							'state'        => $state,
							'listed'       => array( 'type' => 'boolean' ),
							'sources'      => array(
								'type'  => 'array',
								'items' => array( 'type' => 'object' ),
							),
							'rejected'     => array(
								'type'  => 'array',
								'items' => array( 'type' => 'object' ),
							),
							'dependencies' => array(
								'type'  => 'array',
								'items' => array( 'type' => 'object' ),
							),
						),
					),
				),
				'built_in'    => array(
					'description' => __( 'Number of sources SortCapy comes with.', 'sortcapy' ),
					'type'        => 'integer',
					'readonly'    => true,
				),
				'api_version' => array(
					'description' => __( 'Source API version of this site.', 'sortcapy' ),
					'type'        => 'string',
					'readonly'    => true,
				),
				'permissions' => array(
					'description' => __( 'What the current user may do.', 'sortcapy' ),
					'type'        => 'object',
					'readonly'    => true,
					'properties'  => array(
						'can_install'       => array( 'type' => 'boolean' ),
						'can_activate'      => array( 'type' => 'boolean' ),
						'file_mods_allowed' => array( 'type' => 'boolean' ),
						'multisite'         => array( 'type' => 'boolean' ),
					),
				),
			),
		);

		return $this->add_additional_fields_schema( $this->schema );
	}
}
