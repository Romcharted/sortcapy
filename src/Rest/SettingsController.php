<?php
/**
 * REST endpoints for the settings and the key test.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Rest;

use SortCapy\Capabilities;
use SortCapy\Jev\CircuitBreaker;
use SortCapy\Jev\ConnectionTester;
use SortCapy\Jev\InputType;
use SortCapy\Jev\JevException;
use SortCapy\Jev\Privacy;
use SortCapy\Jev\ProviderId;
use SortCapy\Jev\ProviderProfiles;
use SortCapy\Pipeline\Shadow;
use SortCapy\Privacy\Retention;
use SortCapy\Providers\WpAiClientProvider;
use SortCapy\Settings\ApiKeyStore;
use SortCapy\Settings\DemoRefusedException;
use SortCapy\Settings\InvalidKeyException;
use SortCapy\Settings\Settings;
use SortCapy\Settings\ShadowSettings;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * - GET    /sortcapy/v1/settings           settings, key description, providers
 * - POST   /sortcapy/v1/settings           partial update; api_key is write-only
 * - DELETE /sortcapy/v1/settings/key       removes a stored key
 * - POST   /sortcapy/v1/settings/test-key  minimal real request
 * - POST   /sortcapy/v1/settings/switch-model  the shadow model becomes the active one
 *
 * Every route requires manage_sortcapy. No response ever contains a key:
 * only has_key, its source and a fingerprint.
 */
final class SettingsController extends WP_REST_Controller {

	/**
	 * Builds the controller.
	 *
	 * @param Settings           $settings Settings.
	 * @param ApiKeyStore        $keys     Keys.
	 * @param ProviderProfiles   $profiles Providers.
	 * @param ConnectionTester   $tester   Key test.
	 * @param WpAiClientProvider $connector The WordPress AI connector.
	 * @param CircuitBreaker     $breaker   Provider circuit breaker.
	 * @param Shadow             $shadow    Shadow model.
	 */
	public function __construct(
		private Settings $settings,
		private ApiKeyStore $keys,
		private ProviderProfiles $profiles,
		private ConnectionTester $tester,
		private WpAiClientProvider $connector,
		private CircuitBreaker $breaker,
		private Shadow $shadow,
	) {
		$this->namespace = HealthController::REST_NAMESPACE;
		$this->rest_base = 'settings';
	}

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			HealthController::REST_NAMESPACE,
			'/settings',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(),
				),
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
			'/settings/key',
			array(
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_key' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(
						'provider' => $this->provider_arg( true ),
					),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);

		register_rest_route(
			HealthController::REST_NAMESPACE,
			'/settings/test-key',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'test_key' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(
						'provider'   => $this->provider_arg( false ),
						'model'      => $this->model_arg(),
						'api_key'    => $this->api_key_arg(),
						'account_id' => $this->account_arg(),
					),
				),
				'schema' => array( $this, 'get_test_schema' ),
			)
		);

		register_rest_route(
			HealthController::REST_NAMESPACE,
			'/settings/switch-model',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'switch_model' ),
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
	 * GET /settings.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_item( $request ) {
		return new WP_REST_Response( $this->payload(), 200 );
	}

	/**
	 * POST /settings.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function update_item( $request ) {
		$provider = $this->request_provider( $request );
		$model    = $request->get_param( 'model' );
		$privacy  = $request->get_param( 'privacy' );
		$price    = $request->get_param( 'price' );
		$api_key  = $request->get_param( 'api_key' );
		$account  = $request->get_param( 'account_id' );
		$shadow   = $request->get_param( 'shadow' );

		// The key may belong to another provider than the active one (the
		// shadow model's) without selecting that provider.
		$key_for = $request->get_param( 'key_provider' );
		$target  = ( is_string( $key_for ) ? ProviderId::tryFrom( $key_for ) : null ) ?? $provider ?? $this->settings->provider();

		if ( ProviderId::WpAiClient === $provider && ! $this->connector->available( true ) ) {
			return new WP_Error( 'sortcapy_no_connector', __( 'No WordPress AI connector can generate text on this site. Set one up in Settings > Connectors first.', 'sortcapy' ), array( 'status' => 409 ) );
		}
		if ( ProviderId::WpAiClient === $target && is_string( $api_key ) && '' !== $api_key ) {
			return new WP_Error( 'sortcapy_key_not_used', __( 'The WordPress AI connector uses the key saved in Settings > Connectors: SortCapy does not store one.', 'sortcapy' ), array( 'status' => 400 ) );
		}

		// Validate the key before writing anything.
		if ( is_string( $api_key ) && '' !== $api_key ) {
			try {
				$this->keys->assert_writable( $target );
				ApiKeyStore::validate( $api_key );
			} catch ( InvalidKeyException $error ) {
				return $this->key_error( $error );
			}
		}

		$acts_alone = $request->get_param( 'connector_acts_alone' );
		if ( is_bool( $acts_alone ) ) {
			$this->settings->update_connector( $acts_alone );
		}

		$retention = $request->get_param( 'retention' );
		$demo      = $request->get_param( 'demo' );
		$erase     = $request->get_param( 'erase_on_uninstall' );
		$has_key   = is_string( $api_key ) && '' !== $api_key;

		// The demo mode never coexists with a key, existing or sent now.
		if ( true === $demo && ( $has_key || $this->keys->any() ) ) {
			return new WP_Error( 'sortcapy_demo_refused', __( 'The demo mode is only available while no API key is set. Delete the key first, or keep using SortCapy with real results.', 'sortcapy' ), array( 'status' => 409 ) );
		}

		try {
			$this->settings->update(
				$provider,
				is_string( $model ) ? $model : null,
				is_array( $privacy ) ? array_map( 'boolval', $privacy ) : null,
				is_numeric( $price ) ? (float) $price : null,
				is_string( $account ) ? $account : null
			);
			$this->settings->update_data(
				is_array( $retention ) ? $retention : null,
				is_bool( $demo ) ? $demo : null,
				is_bool( $erase ) ? $erase : null
			);
			if ( is_array( $shadow ) ) {
				$this->settings->update_shadow( $shadow );
			}
		} catch ( DemoRefusedException $error ) {
			return new WP_Error( 'sortcapy_demo_refused', $error->getMessage(), array( 'status' => 409 ) );
		} catch ( \InvalidArgumentException $error ) {
			$code = is_string( $model ) && ! $this->settings->connection_profile( $provider ?? $this->settings->provider() )->supports_model( $model ) ? 'sortcapy_invalid_model' : 'sortcapy_invalid_settings';
			return new WP_Error( $code, $error->getMessage(), array( 'status' => 400 ) );
		}//end try

		if ( $has_key ) {
			try {
				$this->keys->save( $target, $api_key );
			} catch ( InvalidKeyException $error ) {
				return $this->key_error( $error );
			}
			$this->settings->leave_demo();
		}

		return new WP_REST_Response( $this->payload(), 200 );
	}

	/**
	 * POST /settings/switch-model: "Switch to this model" on the Quality
	 * screen. The shadow model becomes the active one and the active one
	 * the shadow model, with the same share and cap.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function switch_model( $request ) {
		try {
			$this->settings->switch_to_shadow();
		} catch ( \InvalidArgumentException $error ) {
			return new WP_Error( 'sortcapy_invalid_settings', $error->getMessage(), array( 'status' => 400 ) );
		}
		$this->shadow->breaker()->reset();
		return new WP_REST_Response( $this->payload(), 200 );
	}

	/**
	 * DELETE /settings/key.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function delete_key( $request ) {
		$provider = $this->request_provider( $request ) ?? $this->settings->provider();
		$this->keys->delete( $provider );
		return new WP_REST_Response( $this->payload(), 200 );
	}

	/**
	 * POST /settings/test-key. A failure at the provider is a result, not a
	 * REST error: a 401 from OpenRouter must not look like a WordPress
	 * authentication failure.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function test_key( $request ) {
		$provider = $this->request_provider( $request ) ?? $this->settings->provider();
		$model    = $request->get_param( 'model' );
		$api_key  = $request->get_param( 'api_key' );
		$account  = $request->get_param( 'account_id' );

		try {
			$key        = is_string( $api_key ) && '' !== $api_key ? ApiKeyStore::validate( $api_key ) : null;
			$connection = $this->settings->connection( $provider, is_string( $model ) ? $model : null, $key, is_string( $account ) && '' !== $account ? $account : null );
		} catch ( InvalidKeyException $error ) {
			return $this->key_error( $error );
		} catch ( JevException $error ) {
			return new WP_REST_Response(
				array(
					'ok'              => false,
					'provider'        => $provider->value,
					'model_requested' => is_string( $model ) ? $model : $this->settings->model( $provider ),
					'model_served'    => null,
					'latency_ms'      => 0,
					'usage'           => null,
					'error'           => array(
						'code'            => $error->kind->value,
						'message'         => $error->user_message(),
						'upstream_status' => 0,
					),
				),
				200
			);
		} catch ( \InvalidArgumentException $error ) {
			$code = is_string( $account ) && '' !== $account ? 'sortcapy_invalid_settings' : 'sortcapy_invalid_model';
			return new WP_Error( $code, $error->getMessage(), array( 'status' => 400 ) );
		}//end try

		return new WP_REST_Response( $this->tester->test( $connection ), 200 );
	}

	/**
	 * The settings response.
	 *
	 * @return array<string, mixed>
	 */
	private function payload(): array {
		$provider  = $this->settings->provider();
		$providers = array();
		foreach ( $this->profiles->all() as $profile ) {
			if ( ProviderId::WpAiClient === $profile->id ) {
				// Not a provider with a key: see 'connector' below.
				continue;
			}
			$models = array();
			foreach ( $profile->models as $model ) {
				$models[] = $model->to_array() + array( 'price' => $this->settings->price( $profile->id, $model->id ) );
			}
			$providers[] = array(
				'id'            => $profile->id->value,
				'label'         => $profile->label,
				'models'        => $models,
				'default_model' => $profile->default_model(),
				'model'         => $this->settings->model( $profile->id ),
				'key_url'       => $profile->key_url,
				'privacy_url'   => $profile->privacy_url,
				'key'           => $this->keys->describe( $profile->id ),
				'account'       => $this->settings->describe_account( $profile->id ),
			);
		}//end foreach

		return array(
			'provider'           => $provider->value,
			'model'              => $this->settings->model( $provider ),
			'privacy'            => $this->settings->privacy()->to_array(),
			'price'              => $this->settings->price(),
			'text_limit'         => $this->settings->model_profile()->text_limit,
			'key'                => $this->keys->describe( $provider ),
			'providers'          => $providers,
			'retention'          => $this->settings->retention()->to_array(),
			'demo'               => $this->settings->demo(),
			'demo_available'     => ! $this->keys->any(),
			'follows_network'    => $this->settings->follows_network(),
			'erase_on_uninstall' => $this->settings->erase_on_uninstall(),
			'breaker'            => $this->breaker->describe(),
			'shadow'             => $this->shadow->describe(),
			'connector'          => array(
				'supported'    => WpAiClientProvider::exists(),
				'available'    => $this->connector->available( true ),
				'in_use'       => ProviderId::WpAiClient === $provider,
				'providers'    => $this->connector->providers(),
				'acts_alone'   => Settings::connector_acts_alone(),
				'settings_url' => admin_url( 'options-connectors.php' ),
			),
		);
	}

	/**
	 * Provider from the request, if any.
	 *
	 * @param WP_REST_Request $request Request.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private function request_provider( WP_REST_Request $request ): ?ProviderId {
		$value = $request->get_param( 'provider' );
		return is_string( $value ) ? ProviderId::tryFrom( $value ) : null;
	}

	/**
	 * REST error for a rejected key.
	 *
	 * @param InvalidKeyException $error Error.
	 */
	private function key_error( InvalidKeyException $error ): WP_Error {
		$status = 'sortcapy_key_defined_in_config' === $error->error_code ? 409 : 400;
		return new WP_Error( $error->error_code, $error->getMessage(), array( 'status' => $status ) );
	}

	/**
	 * Arguments of POST /settings.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function update_args(): array {
		$privacy = array();
		foreach ( array_keys( ( new Privacy() )->to_array() ) as $name ) {
			$privacy[ $name ] = array( 'type' => 'boolean' );
		}

		return array(
			'provider'             => $this->provider_arg( false ),
			'model'                => $this->model_arg(),
			'privacy'              => array(
				'description'          => __( 'Privacy options sent with each request.', 'sortcapy' ),
				'type'                 => 'object',
				'properties'           => $privacy,
				'additionalProperties' => false,
			),
			'price'                => array(
				'description' => __( 'Unit price of the provider\'s model, used for estimates and when the provider returns no cost, in USD per million input tokens.', 'sortcapy' ),
				'type'        => 'number',
				'minimum'     => 0,
				'maximum'     => Settings::MAX_PRICE,
			),
			'api_key'              => $this->api_key_arg(),
			'key_provider'         => array(
				'description' => __( 'Provider the api_key belongs to, when it is not the active one (the shadow model\'s).', 'sortcapy' ),
				'type'        => 'string',
				'enum'        => ProviderId::values(),
			),
			'account_id'           => $this->account_arg(),
			'shadow'               => array(
				'description'          => __( 'The shadow model: a second model that classifies a sample of the traffic again, in the background, without deciding anything.', 'sortcapy' ),
				'type'                 => 'object',
				'properties'           => self::shadow_properties(),
				'additionalProperties' => false,
			),
			'retention'            => array(
				'description'          => __( 'Retention periods in days. feedback_days 0 keeps the feedback without limit.', 'sortcapy' ),
				'type'                 => 'object',
				'properties'           => self::retention_properties(),
				'additionalProperties' => false,
			),
			'demo'                 => array(
				'description' => __( 'Show sample data and simulated results. Refused while an API key exists.', 'sortcapy' ),
				'type'        => 'boolean',
			),
			'connector_acts_alone' => array(
				'description' => __( 'Let the WordPress AI connector act on its own instead of only suggesting.', 'sortcapy' ),
				'type'        => 'boolean',
			),
			'erase_on_uninstall'   => array(
				'description' => __( 'Erase everything SortCapy stored when the plugin is deleted.', 'sortcapy' ),
				'type'        => 'boolean',
			),
		);
	}

	/**
	 * Account identifier argument ('' removes it on update). Validated by
	 * Settings, which accepts only 32 hexadecimal characters.
	 *
	 * @return array<string, mixed>
	 */
	private function account_arg(): array {
		return array(
			'description' => __( 'Account ID, for providers that need one (Cloudflare).', 'sortcapy' ),
			'type'        => 'string',
			'maxLength'   => 64,
		);
	}

	/**
	 * Properties of the retention object.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function retention_properties(): array {
		return array(
			'raw_days'      => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => Retention::MAX_DAYS,
			),
			'decision_days' => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => Retention::MAX_DAYS,
			),
			'feedback_days' => array(
				'type'    => 'integer',
				'minimum' => 0,
				'maximum' => Retention::MAX_DAYS,
			),
		);
	}

	/**
	 * Writable properties of the shadow model setting.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function shadow_properties(): array {
		return array(
			'enabled'     => array( 'type' => 'boolean' ),
			'provider'    => array(
				'type' => 'string',
				'enum' => ProviderId::values(),
			),
			'model'       => array(
				'type'      => 'string',
				'maxLength' => 100,
			),
			'sample_rate' => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 100,
			),
			'monthly_cap' => array(
				'type'    => 'number',
				'minimum' => ShadowSettings::MIN_MONTHLY_CAP,
				'maximum' => ShadowSettings::MAX_MONTHLY_CAP,
			),
		);
	}

	/**
	 * Provider argument.
	 *
	 * @param bool $required Whether it is required.
	 * @return array<string, mixed>
	 */
	private function provider_arg( bool $required ): array {
		return array(
			'description' => __( 'Provider identifier.', 'sortcapy' ),
			'type'        => 'string',
			'enum'        => ProviderId::values(),
			'required'    => $required,
		);
	}

	/**
	 * Model argument.
	 *
	 * @return array<string, mixed>
	 */
	private function model_arg(): array {
		return array(
			'description' => __( 'Pinned model identifier offered by the provider.', 'sortcapy' ),
			'type'        => 'string',
			'maxLength'   => 100,
		);
	}

	/**
	 * Write-only key argument. Not sanitised with sanitize_text_field(),
	 * which could alter a key: ApiKeyStore::validate() checks it instead.
	 *
	 * @return array<string, mixed>
	 */
	private function api_key_arg(): array {
		return array(
			'description' => __( 'API key (write-only, never returned).', 'sortcapy' ),
			'type'        => 'string',
			'maxLength'   => 512,
		);
	}

	/**
	 * Schema of the settings response.
	 *
	 * @return array<string, mixed>
	 */
	public function get_item_schema() {
		if ( $this->schema ) {
			return $this->add_additional_fields_schema( $this->schema );
		}

		$privacy = array();
		foreach ( array_keys( ( new Privacy() )->to_array() ) as $name ) {
			$privacy[ $name ] = array( 'type' => 'boolean' );
		}

		$this->schema = array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'sortcapy-settings',
			'type'       => 'object',
			'properties' => array(
				'provider'           => array(
					'description' => __( 'Selected provider.', 'sortcapy' ),
					'type'        => 'string',
					'enum'        => ProviderId::values(),
					'context'     => array( 'view', 'edit' ),
				),
				'model'              => array(
					'description' => __( 'Model of the selected provider.', 'sortcapy' ),
					'type'        => 'string',
					'context'     => array( 'view', 'edit' ),
				),
				'privacy'            => array(
					'description' => __( 'Privacy options sent with each request.', 'sortcapy' ),
					'type'        => 'object',
					'properties'  => $privacy,
					'context'     => array( 'view', 'edit' ),
				),
				'price'              => array(
					'description' => __( 'Unit price of the selected model, used for estimates and when the provider returns no cost, in USD per million input tokens.', 'sortcapy' ),
					'type'        => 'number',
					'context'     => array( 'view', 'edit' ),
				),
				'text_limit'         => array(
					'description' => __( 'Most characters of text the selected model reads in every language.', 'sortcapy' ),
					'type'        => 'integer',
					'readonly'    => true,
					'context'     => array( 'view', 'edit' ),
				),
				'key'                => self::key_schema(),
				'providers'          => array(
					'description' => __( 'Supported providers.', 'sortcapy' ),
					'type'        => 'array',
					'readonly'    => true,
					'context'     => array( 'view', 'edit' ),
					'items'       => array(
						'type'       => 'object',
						'properties' => array(
							'id'            => array( 'type' => 'string' ),
							'label'         => array( 'type' => 'string' ),
							'models'        => array(
								'type'  => 'array',
								'items' => array(
									'type'       => 'object',
									'properties' => array(
										'id'             => array( 'type' => 'string' ),
										'label'          => array( 'type' => 'string' ),
										'family'         => array( 'type' => 'string' ),
										'context_tokens' => array( 'type' => 'integer' ),
										'list_price'     => array(
											'description' => __( 'List price, USD per million input tokens.', 'sortcapy' ),
											'type'        => 'number',
										),
										'output_price'   => array(
											'description' => __( 'List price, USD per million output tokens (decision models answer without output tokens).', 'sortcapy' ),
											'type'        => 'number',
										),
										'price'          => array( 'type' => 'number' ),
										'text_limit'     => array( 'type' => 'integer' ),
										'inputs'         => array(
											'description' => __( 'Kinds of input the model reads at this provider.', 'sortcapy' ),
											'type'        => 'array',
											'items'       => array(
												'type' => 'string',
												'enum' => array_map( static fn ( InputType $type ): string => $type->value, InputType::cases() ),
											),
										),
										'zero_data_retention' => array(
											'description' => __( 'Whether the gateway serves the model under its zero data retention routing.', 'sortcapy' ),
											'type'        => 'boolean',
										),
									),
								),
							),
							'account'       => array(
								'type'       => 'object',
								'properties' => array(
									'required'         => array( 'type' => 'boolean' ),
									'account_id'       => array( 'type' => array( 'string', 'null' ) ),
									'source'           => array(
										'type' => 'string',
										'enum' => array( 'constant', 'database', 'network', 'none' ),
									),
									'constant_name'    => array( 'type' => array( 'string', 'null' ) ),
									'constant_defined' => array( 'type' => 'boolean' ),
								),
							),
							'default_model' => array( 'type' => 'string' ),
							'model'         => array( 'type' => 'string' ),
							'key_url'       => array(
								'type'   => 'string',
								'format' => 'uri',
							),
							'privacy_url'   => array(
								'type'   => 'string',
								'format' => 'uri',
							),
							'key'           => self::key_schema(),
						),
					),
				),
				'retention'          => array(
					'description' => __( 'Retention periods in days. feedback_days 0 keeps the feedback without limit.', 'sortcapy' ),
					'type'        => 'object',
					'properties'  => self::retention_properties(),
					'context'     => array( 'view', 'edit' ),
				),
				'demo'               => array(
					'description' => __( 'Whether the admin shows sample data and simulated results.', 'sortcapy' ),
					'type'        => 'boolean',
					'context'     => array( 'view', 'edit' ),
				),
				'demo_available'     => array(
					'description' => __( 'Whether the demo mode can be turned on (no API key exists).', 'sortcapy' ),
					'type'        => 'boolean',
					'readonly'    => true,
					'context'     => array( 'view', 'edit' ),
				),
				'follows_network'    => array(
					'description' => __( 'Whether the site uses the network key, with the provider and model a network administrator chose, because it stores no key of its own.', 'sortcapy' ),
					'type'        => 'boolean',
					'readonly'    => true,
					'context'     => array( 'view', 'edit' ),
				),
				'erase_on_uninstall' => array(
					'description' => __( 'Erase everything SortCapy stored when the plugin is deleted.', 'sortcapy' ),
					'type'        => 'boolean',
					'context'     => array( 'view', 'edit' ),
				),
				'breaker'            => HealthController::breaker_schema(),
				'shadow'             => array(
					'description' => __( 'The shadow model, its state, what it spent this month and what it would spend in 30 days (nanodollars).', 'sortcapy' ),
					'type'        => 'object',
					'context'     => array( 'view', 'edit' ),
					'properties'  => array_merge(
						self::shadow_properties(),
						array(
							'provider'       => array( 'type' => array( 'string', 'null' ) ),
							'model'          => array( 'type' => array( 'string', 'null' ) ),
							'provider_label' => array( 'type' => array( 'string', 'null' ) ),
							'model_label'    => array( 'type' => array( 'string', 'null' ) ),
							'price'          => array( 'type' => array( 'number', 'null' ) ),
							'output_price'   => array( 'type' => array( 'number', 'null' ) ),
							'text_limit'     => array( 'type' => array( 'integer', 'null' ) ),
							'state'          => array(
								'type' => 'string',
								'enum' => array( Shadow::STATE_OFF, Shadow::STATE_ACTIVE, Shadow::SKIP_SAME, Shadow::SKIP_NO_KEY, Shadow::SKIP_CAP, Shadow::SKIP_PAUSED ),
							),
							'has_key'        => array( 'type' => 'boolean' ),
							'month'          => array( 'type' => 'string' ),
							'spent_nanos'    => array( 'type' => 'integer' ),
							'cap_nanos'      => array( 'type' => 'integer' ),
							'estimate_nanos' => array( 'type' => array( 'integer', 'null' ) ),
							'breaker'        => HealthController::breaker_schema(),
						)
					),
				),
				'connector'          => array(
					'description' => __( 'The WordPress AI connector (WordPress 7.0+), used instead of a SortCapy key once turned on.', 'sortcapy' ),
					'type'        => 'object',
					'readonly'    => true,
					'context'     => array( 'view', 'edit' ),
					'properties'  => array(
						'supported'    => array( 'type' => 'boolean' ),
						'available'    => array( 'type' => 'boolean' ),
						'in_use'       => array( 'type' => 'boolean' ),
						'providers'    => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
						'acts_alone'   => array( 'type' => 'boolean' ),
						'settings_url' => array( 'type' => 'string' ),
					),
				),
			),
		);

		return $this->add_additional_fields_schema( $this->schema );
	}

	/**
	 * Schema of the key test response.
	 *
	 * @return array<string, mixed>
	 */
	public function get_test_schema(): array {
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'sortcapy-key-test',
			'type'       => 'object',
			'properties' => array(
				'ok'              => array( 'type' => 'boolean' ),
				'provider'        => array( 'type' => 'string' ),
				'model_requested' => array( 'type' => 'string' ),
				'model_served'    => array( 'type' => array( 'string', 'null' ) ),
				'latency_ms'      => array( 'type' => 'integer' ),
				'usage'           => array(
					'type'       => array( 'object', 'null' ),
					'properties' => array(
						'input_tokens'  => array( 'type' => 'integer' ),
						'output_tokens' => array( 'type' => 'integer' ),
						'cost'          => array( 'type' => array( 'number', 'null' ) ),
					),
				),
				'error'           => array(
					'type'       => array( 'object', 'null' ),
					'properties' => array(
						'code'            => array( 'type' => 'string' ),
						'message'         => array( 'type' => 'string' ),
						'upstream_status' => array( 'type' => 'integer' ),
					),
				),
			),
		);
	}

	/**
	 * Schema of a key description.
	 *
	 * @return array<string, mixed>
	 */
	private static function key_schema(): array {
		return array(
			'description' => __( 'API key description. The key itself is never returned.', 'sortcapy' ),
			'type'        => 'object',
			'readonly'    => true,
			'context'     => array( 'view', 'edit' ),
			'properties'  => array(
				'has_key'          => array( 'type' => 'boolean' ),
				'source'           => array(
					'type' => 'string',
					'enum' => array( 'constant', 'database', 'network', 'none' ),
				),
				'constant_name'    => array( 'type' => 'string' ),
				'constant_defined' => array( 'type' => 'boolean' ),
				'fingerprint'      => array( 'type' => array( 'string', 'null' ) ),
				'status'           => array(
					'type' => 'string',
					'enum' => array( 'ok', 'undecryptable', 'missing' ),
				),
				'updated_at'       => array( 'type' => array( 'integer', 'null' ) ),
			),
		);
	}
}
