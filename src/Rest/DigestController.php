<?php
/**
 * REST endpoints of the weekly summary.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Rest;

use SortCapy\Capabilities;
use SortCapy\Digest\DigestSettings;
use SortCapy\Digest\DigestStore;
use SortCapy\Digest\WeeklySummary;
use SortCapy\Jev\Clock;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_User;

/**
 * The weekly summary card of SortCapy > Settings (lot 20.5), for
 * `manage_sortcapy`:
 *
 * - GET  /sortcapy/v1/digest          the setting, who may receive it, next and last send
 * - POST /sortcapy/v1/digest          changes the setting (enabled, day, recipients)
 * - GET  /sortcapy/v1/digest/preview  the e-mail of last week for the current user (HTML and text)
 * - POST /sortcapy/v1/digest/test     sends it to the current user only, 5 times an hour at most
 *
 * No route returns an e-mail address, except the current user's own after a
 * test send.
 */
final class DigestController extends WP_REST_Controller {

	/**
	 * Test sends per person and per hour.
	 */
	public const TESTS_PER_HOUR = 5;

	/**
	 * Transient prefix of the test counter.
	 */
	public const TESTS_TRANSIENT = 'sortcapy_digest_tests_';

	/**
	 * Builds the controller.
	 *
	 * @param DigestStore   $store   Setting.
	 * @param WeeklySummary $summary The e-mail.
	 * @param DemoGuard     $demo    Demo mode.
	 * @param Clock         $clock   Clock.
	 */
	public function __construct(
		private DigestStore $store,
		private WeeklySummary $summary,
		private DemoGuard $demo,
		private Clock $clock,
	) {
		$this->namespace = HealthController::REST_NAMESPACE;
		$this->rest_base = 'digest';
	}

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			HealthController::REST_NAMESPACE,
			'/digest',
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
						'enabled'    => array(
							'type'        => 'boolean',
							'description' => __( 'Whether the weekly summary is sent.', 'sortcapy' ),
						),
						'day'        => array(
							'type'        => 'integer',
							'description' => __( 'Day of the week, from 1 (Monday) to 7 (Sunday).', 'sortcapy' ),
							'minimum'     => 1,
							'maximum'     => 7,
						),
						'recipients' => array(
							'type'        => 'array',
							'description' => __( 'User IDs of the recipients.', 'sortcapy' ),
							'items'       => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
							'maxItems'    => DigestSettings::MAX_RECIPIENTS,
						),
					),
				),
			)
		);
		register_rest_route(
			HealthController::REST_NAMESPACE,
			'/digest/preview',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'preview' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(),
				),
			)
		);
		register_rest_route(
			HealthController::REST_NAMESPACE,
			'/digest/test',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'test' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(),
				),
			)
		);
	}

	/**
	 * Only people who manage SortCapy.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function permissions_check( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- REST signature.
		if ( current_user_can( Capabilities::MANAGE ) ) {
			return true;
		}
		return new WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to manage SortCapy.', 'sortcapy' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * The setting.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_item( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- REST signature.
		return new WP_REST_Response( $this->describe() );
	}

	/**
	 * Changes the setting.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function update_item( $request ) {
		$input = array();
		foreach ( array( 'enabled', 'day', 'recipients' ) as $field ) {
			if ( null !== $request->get_param( $field ) ) {
				$input[ $field ] = $request->get_param( $field );
			}
		}
		try {
			$this->store->save( $input );
		} catch ( \InvalidArgumentException $error ) {
			return new WP_Error( 'sortcapy_invalid_digest', $error->getMessage(), array( 'status' => 400 ) );
		}
		return new WP_REST_Response( $this->describe() );
	}

	/**
	 * The e-mail of last week, as the current user would get it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function preview( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- REST signature.
		$mail = $this->summary->compose( wp_get_current_user(), false, false );
		return new WP_REST_Response(
			array(
				'subject'   => $mail['subject'],
				'preheader' => $mail['preheader'],
				'html'      => $mail['html'],
				'text'      => $mail['text'],
				'sample'    => (bool) ( $mail['figures']['sample'] ?? false ),
			)
		);
	}

	/**
	 * Sends a test to the current user.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function test( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- REST signature.
		$refusal = $this->demo->refusal();
		if ( null !== $refusal ) {
			return $refusal;
		}
		$user = wp_get_current_user();
		if ( ! $user instanceof WP_User || '' === $user->user_email ) {
			return new WP_Error( 'sortcapy_no_address', __( 'Your account has no e-mail address.', 'sortcapy' ), array( 'status' => 409 ) );
		}

		$now     = (int) $this->clock->now();
		$key     = self::TESTS_TRANSIENT . $user->ID;
		$counter = get_transient( $key );
		$counter = is_array( $counter ) && (int) ( $counter['until'] ?? 0 ) > $now
			? array(
				'count' => (int) ( $counter['count'] ?? 0 ),
				'until' => (int) $counter['until'],
			)
			: array(
				'count' => 0,
				'until' => $now + HOUR_IN_SECONDS,
			);
		if ( $counter['count'] >= self::TESTS_PER_HOUR ) {
			$wait = max( 1, $counter['until'] - $now );
			return new WP_Error(
				'sortcapy_digest_test_limit',
				sprintf(
					/* translators: %d: test e-mails per hour. */
					__( 'You can send %d test e-mails an hour. Try again later.', 'sortcapy' ),
					self::TESTS_PER_HOUR
				),
				array(
					'status'      => 429,
					'retry_after' => $wait,
				)
			);
		}
		++$counter['count'];
		set_transient( $key, $counter, max( 1, $counter['until'] - $now ) );

		if ( ! $this->summary->send_to( $user, true ) ) {
			return new WP_Error( 'sortcapy_mail_failed', __( 'WordPress could not send the e-mail. Check that the site can send e-mails (an SMTP plugin, for example).', 'sortcapy' ), array( 'status' => 502 ) );
		}
		return new WP_REST_Response(
			array(
				'sent' => true,
				'to'   => $user->user_email,
			)
		);
	}

	/**
	 * The setting, the people who may receive it and the dates.
	 *
	 * @return array<string, mixed>
	 */
	private function describe(): array {
		$settings = $this->store->get();
		$me       = get_current_user_id();
		return array(
			'enabled'    => $settings->enabled,
			'day'        => $settings->day,
			'hour'       => DigestSettings::HOUR,
			'recipients' => $settings->recipients,
			'candidates' => array_map(
				static fn ( array $user ): array => $user + array( 'current' => $user['id'] === $me ),
				$this->store->candidates()
			),
			'max'        => DigestSettings::MAX_RECIPIENTS,
			'demo'       => null !== $this->demo->refusal(),
		) + $this->summary->status();
	}
}
