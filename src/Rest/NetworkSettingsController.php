<?php
/**
 * REST routes of the network key.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Rest;

use SortCapy\Jev\ConnectionTester;
use SortCapy\Jev\JevException;
use SortCapy\Jev\ProviderId;
use SortCapy\Jev\ProviderProfile;
use SortCapy\Jev\ProviderProfiles;
use SortCapy\Settings\ApiKeyStore;
use SortCapy\Settings\InvalidKeyException;
use SortCapy\Settings\KeySource;
use SortCapy\Settings\NetworkKeyStore;
use SortCapy\Settings\NetworkSettings;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * GET|POST /sortcapy/v1/network/settings, DELETE /network/settings/key and
 * POST /network/settings/test-key: the key a super admin enters for every
 * site without a key of its own, with its provider and model.
 *
 * Registered on multisite only, for users who can manage the network
 * options. No response ever contains a key: only its source and fingerprint.
 */
final class NetworkSettingsController extends WP_REST_Controller {

	/**
	 * Builds the controller.
	 *
	 * @param NetworkSettings  $settings Provider and models of the network.
	 * @param NetworkKeyStore  $keys     Keys of the network.
	 * @param ProviderProfiles $profiles Providers.
	 * @param ConnectionTester $tester   Key test.
	 */
	public function __construct(
		private NetworkSettings $settings,
		private NetworkKeyStore $keys,
		private ProviderProfiles $profiles,
		private ConnectionTester $tester,
	) {
		$this->namespace = HealthController::REST_NAMESPACE;
		$this->rest_base = 'network/settings';
	}

	/**
	 * Registers the routes, on multisite only.
	 */
	public function register_routes(): void {
		if ( ! is_multisite() ) {
			return;
		}
		register_rest_route(
			HealthController::REST_NAMESPACE,
			'/network/settings',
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
					'args'                => array(
						'provider'   => $this->provider_arg( false ),
						'model'      => self::string_arg( __( 'Model of that provider.', 'sortcapy' ), 100 ),
						'api_key'    => self::string_arg( __( 'API key, write-only: it is never returned.', 'sortcapy' ), 512 ),
						'account_id' => self::string_arg( __( 'Account identifier of a provider that needs one; empty removes it.', 'sortcapy' ), 64 ),
					),
				),
			)
		);
		register_rest_route(
			HealthController::REST_NAMESPACE,
			'/network/settings/key',
			array(
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_key' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(
						'provider' => $this->provider_arg( true ),
					),
				),
			)
		);
		register_rest_route(
			HealthController::REST_NAMESPACE,
			'/network/settings/test-key',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'test_key' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(
						'provider'   => $this->provider_arg( false ),
						'model'      => self::string_arg( __( 'Model to test.', 'sortcapy' ), 100 ),
						'api_key'    => self::string_arg( __( 'Key to test instead of the stored one; not saved.', 'sortcapy' ), 512 ),
						'account_id' => self::string_arg( __( 'Account identifier to test instead of the stored one.', 'sortcapy' ), 64 ),
					),
				),
			)
		);
	}

	/**
	 * Super admins only.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function permissions_check( $request ) {
		if ( current_user_can( 'manage_network_options' ) ) {
			return true;
		}
		return new WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to manage the SortCapy network key.', 'sortcapy' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * GET /network/settings.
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
	 * POST /network/settings: saves the provider, its model and account
	 * identifier, and the key when one is sent.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function update_item( $request ) {
		$provider = $this->request_provider( $request ) ?? $this->settings->selected();
		$model    = $request->get_param( 'model' );
		$api_key  = $request->get_param( 'api_key' );
		$account  = $request->get_param( 'account_id' );

		try {
			if ( is_string( $api_key ) && '' !== $api_key ) {
				$this->keys->save( $provider, $api_key );
			}
			$this->settings->update( $provider, is_string( $model ) && '' !== $model ? $model : null, is_string( $account ) ? $account : null );
		} catch ( InvalidKeyException $error ) {
			$status = 'sortcapy_key_defined_in_config' === $error->error_code ? 409 : 400;
			return new WP_Error( $error->error_code, $error->getMessage(), array( 'status' => $status ) );
		} catch ( \InvalidArgumentException $error ) {
			return new WP_Error( 'sortcapy_invalid_settings', $error->getMessage(), array( 'status' => 400 ) );
		}
		return new WP_REST_Response( $this->payload(), 200 );
	}

	/**
	 * DELETE /network/settings/key.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function delete_key( $request ) {
		$this->keys->delete( $this->request_provider( $request ) ?? $this->settings->selected() );
		return new WP_REST_Response( $this->payload(), 200 );
	}

	/**
	 * POST /network/settings/test-key: the same minimal request as a site's
	 * key test, with no content of any site. A failure at the provider is a
	 * result, not a REST error.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function test_key( $request ) {
		$provider = $this->request_provider( $request ) ?? $this->settings->selected();
		$model    = $request->get_param( 'model' );
		$model    = is_string( $model ) && '' !== $model ? $model : null;
		$api_key  = $request->get_param( 'api_key' );
		$account  = $request->get_param( 'account_id' );

		try {
			$key        = is_string( $api_key ) && '' !== $api_key ? ApiKeyStore::validate( $api_key ) : null;
			$connection = $this->settings->connection( $provider, $model, $key, is_string( $account ) && '' !== $account ? $account : null );
		} catch ( InvalidKeyException $error ) {
			return new WP_Error( $error->error_code, $error->getMessage(), array( 'status' => 400 ) );
		} catch ( JevException $error ) {
			return new WP_REST_Response(
				array(
					'ok'              => false,
					'provider'        => $provider->value,
					'model_requested' => $model ?? $this->settings->model( $provider ),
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
			return new WP_Error( 'sortcapy_invalid_settings', $error->getMessage(), array( 'status' => 400 ) );
		}//end try

		return new WP_REST_Response( $this->tester->test( $connection ), 200 );
	}

	/**
	 * The network settings response.
	 *
	 * @return array<string, mixed>
	 */
	private function payload(): array {
		$providers = array();
		foreach ( $this->profiles->all() as $profile ) {
			if ( ProviderId::WpAiClient === $profile->id ) {
				continue;
			}
			$models = array();
			foreach ( $profile->models as $model ) {
				$models[] = $model->to_array() + array( 'price' => $model->price );
			}
			$providers[] = array(
				'id'            => $profile->id->value,
				'label'         => $profile->label,
				'models'        => $models,
				'default_model' => $profile->default_model(),
				'model'         => $this->settings->model( $profile->id ),
				'key_url'       => $profile->key_url,
				'privacy_url'   => $profile->privacy_url,
				'key'           => $this->describe_key( $profile ),
				'account'       => $this->describe_account( $profile ),
			);
		}

		$active = $this->settings->provider();
		return array(
			'provider'  => $this->settings->selected()->value,
			'active'    => null !== $active,
			'providers' => $providers,
		);
	}

	/**
	 * Public description of the network's key of a provider.
	 *
	 * @param ProviderProfile $profile Provider.
	 * @return array{has_key: bool, source: string, constant_name: string, constant_defined: bool, fingerprint: string|null, status: string, updated_at: int|null}
	 */
	private function describe_key( ProviderProfile $profile ): array {
		$constant    = ApiKeyStore::constant_value( $profile );
		$description = array(
			'has_key'          => false,
			'source'           => KeySource::None->value,
			'constant_name'    => $profile->key_constant,
			'constant_defined' => null !== $constant,
			'fingerprint'      => null,
			'status'           => 'missing',
			'updated_at'       => null,
		);
		if ( null !== $constant ) {
			return array(
				'has_key'     => true,
				'source'      => KeySource::Constant->value,
				'fingerprint' => ApiKeyStore::fingerprint( $constant ),
				'status'      => 'ok',
			) + $description;
		}
		$stored = $this->keys->describe( $profile->id );
		if ( null === $stored ) {
			return $description;
		}
		return array(
			'has_key'     => 'ok' === $stored['status'],
			'source'      => KeySource::Database->value,
			'fingerprint' => $stored['fingerprint'],
			'status'      => $stored['status'],
			'updated_at'  => $stored['updated_at'],
		) + $description;
	}

	/**
	 * Public description of the network's account identifier of a provider.
	 *
	 * @param ProviderProfile $profile Provider.
	 * @return array{required: bool, account_id: string|null, source: string, constant_name: string|null, constant_defined: bool}
	 */
	private function describe_account( ProviderProfile $profile ): array {
		$constant = NetworkSettings::constant_account( $profile );
		$account  = $constant ?? $this->settings->account_id( $profile->id );
		return array(
			'required'         => $profile->needs_account(),
			'account_id'       => $account,
			'source'           => null !== $constant ? KeySource::Constant->value : ( null === $account ? KeySource::None->value : KeySource::Database->value ),
			'constant_name'    => $profile->account_constant,
			'constant_defined' => null !== $constant,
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
		$provider = $request->get_param( 'provider' );
		return is_string( $provider ) ? ProviderId::tryFrom( $provider ) : null;
	}

	/**
	 * Argument of a provider that takes a key.
	 *
	 * @param bool $required Whether it is required.
	 * @return array<string, mixed>
	 */
	private function provider_arg( bool $required ): array {
		$ids = array();
		foreach ( ProviderId::cases() as $id ) {
			if ( ProviderId::WpAiClient !== $id ) {
				$ids[] = $id->value;
			}
		}
		return array(
			'description' => __( 'Provider.', 'sortcapy' ),
			'type'        => 'string',
			'enum'        => $ids,
			'required'    => $required,
		);
	}

	/**
	 * A string argument.
	 *
	 * @param string $description Description.
	 * @param int    $max_length  Longest value.
	 * @return array<string, mixed>
	 */
	private static function string_arg( string $description, int $max_length ): array {
		return array(
			'description' => $description,
			'type'        => 'string',
			'maxLength'   => $max_length,
		);
	}
}
