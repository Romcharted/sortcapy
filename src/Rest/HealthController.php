<?php
/**
 * REST endpoint GET /sortcapy/v1/health.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Rest;

use SortCapy\Capabilities;
use SortCapy\Jev\CircuitBreaker;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Reports the plugin, WordPress, PHP and Action Scheduler status.
 */
final class HealthController extends WP_REST_Controller {

	public const REST_NAMESPACE = 'sortcapy/v1';

	public const MIN_WORDPRESS = '6.9';

	public const MIN_PHP = '8.1';

	/**
	 * Sets the route namespace and base.
	 *
	 * @param CircuitBreaker $breaker Provider circuit breaker.
	 */
	public function __construct( private CircuitBreaker $breaker ) {
		$this->namespace = self::REST_NAMESPACE;
		$this->rest_base = 'health';
	}

	/**
	 * Registers the route.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			'/health',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
					'args'                => array(),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);
	}

	/**
	 * Only users who manage SortCapy can read its health.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_item_permissions_check( $request ) {
		if ( current_user_can( Capabilities::MANAGE ) ) {
			return true;
		}
		return new WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to view the SortCapy status.', 'sortcapy' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * Returns the health report.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_item( $request ) {
		$data = array(
			'plugin_version'    => SORTCAPY_VERSION,
			'api_version'       => SORTCAPY_API_VERSION,
			'wordpress_version' => (string) get_bloginfo( 'version' ),
			'php_version'       => PHP_VERSION,
			'requirements'      => array(
				'wordpress' => self::MIN_WORDPRESS,
				'php'       => self::MIN_PHP,
			),
			'action_scheduler'  => $this->action_scheduler_status(),
			'breaker'           => $this->breaker->describe(),
		);

		return new WP_REST_Response( $data, 200 );
	}

	/**
	 * Action Scheduler state: initialised or not, the version that won the
	 * version negotiation, the plugin folder that provided it and how many
	 * copies were registered (WooCommerce bundles its own).
	 *
	 * @return array{ready: bool, version: string|null, source: string|null, copies: int}
	 */
	private function action_scheduler_status(): array {
		$ready   = did_action( 'action_scheduler_init' ) > 0 && class_exists( 'ActionScheduler', false );
		$version = null;
		$source  = null;
		$copies  = 0;

		if ( class_exists( 'ActionScheduler_Versions', false ) ) {
			$latest  = \ActionScheduler_Versions::instance()->latest_version();
			$version = is_string( $latest ) ? $latest : null;
		}

		if ( $ready && class_exists( 'ActionScheduler_SystemInformation' ) ) {
			$path    = wp_normalize_path( \ActionScheduler_SystemInformation::active_source_path() );
			$plugins = trailingslashit( wp_normalize_path( WP_PLUGIN_DIR ) );
			if ( str_starts_with( $path, $plugins ) ) {
				$folder = strtok( substr( $path, strlen( $plugins ) ), '/' );
				$source = false === $folder ? null : $folder;
			}
			$copies = count( \ActionScheduler_SystemInformation::get_sources() );
		}

		return array(
			'ready'   => $ready,
			'version' => $version,
			'source'  => $source,
			'copies'  => $copies,
		);
	}

	/**
	 * JSON schema of the response.
	 *
	 * @return array<string, mixed>
	 */
	public function get_item_schema() {
		if ( $this->schema ) {
			return $this->add_additional_fields_schema( $this->schema );
		}

		$this->schema = array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'sortcapy-health',
			'type'       => 'object',
			'properties' => array(
				'plugin_version'    => array(
					'description' => __( 'SortCapy version.', 'sortcapy' ),
					'type'        => 'string',
					'context'     => array( 'view' ),
					'readonly'    => true,
				),
				'api_version'       => array(
					'description' => __( 'Version of the Source contract exposed to add-ons.', 'sortcapy' ),
					'type'        => 'string',
					'context'     => array( 'view' ),
					'readonly'    => true,
				),
				'wordpress_version' => array(
					'description' => __( 'WordPress version.', 'sortcapy' ),
					'type'        => 'string',
					'context'     => array( 'view' ),
					'readonly'    => true,
				),
				'php_version'       => array(
					'description' => __( 'PHP version.', 'sortcapy' ),
					'type'        => 'string',
					'context'     => array( 'view' ),
					'readonly'    => true,
				),
				'requirements'      => array(
					'description' => __( 'Minimum versions required by SortCapy.', 'sortcapy' ),
					'type'        => 'object',
					'context'     => array( 'view' ),
					'readonly'    => true,
					'properties'  => array(
						'wordpress' => array( 'type' => 'string' ),
						'php'       => array( 'type' => 'string' ),
					),
				),
				'action_scheduler'  => array(
					'description' => __( 'Action Scheduler status.', 'sortcapy' ),
					'type'        => 'object',
					'context'     => array( 'view' ),
					'readonly'    => true,
					'properties'  => array(
						'ready'   => array( 'type' => 'boolean' ),
						'version' => array( 'type' => array( 'string', 'null' ) ),
						'source'  => array(
							'description' => __( 'Plugin folder that provided the active copy.', 'sortcapy' ),
							'type'        => array( 'string', 'null' ),
						),
						'copies'  => array( 'type' => 'integer' ),
					),
				),
				'breaker'           => self::breaker_schema(),
			),
		);

		return $this->add_additional_fields_schema( $this->schema );
	}

	/**
	 * Schema of the circuit breaker state (also in /settings).
	 *
	 * @return array<string, mixed>
	 */
	public static function breaker_schema(): array {
		return array(
			'description' => __( 'Calls to the provider paused after failures or a refused key.', 'sortcapy' ),
			'type'        => 'object',
			'context'     => array( 'view', 'edit' ),
			'readonly'    => true,
			'properties'  => array(
				'open'        => array( 'type' => 'boolean' ),
				'until'       => array(
					'description' => __( 'Unix time at which calls resume.', 'sortcapy' ),
					'type'        => array( 'integer', 'null' ),
				),
				'until_label' => array(
					'description' => __( 'Time at which calls resume, in the site\'s time zone and time format.', 'sortcapy' ),
					'type'        => array( 'string', 'null' ),
				),
				'reason'      => array( 'type' => array( 'string', 'null' ) ),
				'provider'    => array( 'type' => array( 'string', 'null' ) ),
				'key_refused' => array( 'type' => 'boolean' ),
			),
		);
	}
}
