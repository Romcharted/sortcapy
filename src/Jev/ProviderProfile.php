<?php
/**
 * Provider profile.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jev;

use InvalidArgumentException;
use stdClass;

/**
 * What differs between providers: base URL, models, the wp-config.php
 * constant that holds the key, the account identifier some providers put in
 * the URL, and the privacy fields and headers added to each request.
 * Everything else (questions, answers, errors) is shared.
 */
final class ProviderProfile {

	/**
	 * Path of the System One endpoint, unless the provider or the model says
	 * otherwise.
	 */
	public const ENDPOINT_PATH = '/v1/systemone';

	/**
	 * Placeholder of the account identifier in a base URL.
	 */
	public const ACCOUNT_PLACEHOLDER = '{account_id}';

	/**
	 * Accepted account identifiers: Cloudflare account IDs are 32 lowercase
	 * hexadecimal characters. Nothing else can reach the URL.
	 */
	public const ACCOUNT_PATTERN = '/^[0-9a-f]{32}$/';

	/**
	 * Header that carries the key as a bearer token.
	 */
	public const BEARER = 'Authorization';

	/**
	 * Question keys Google's Decisions API accepts.
	 */
	public const GOOGLE_QUESTION_KEY = '/^[A-Za-z0-9_-]{1,64}$/';

	/**
	 * Builds a profile.
	 *
	 * @param ProviderId  $id               Identifier.
	 * @param string      $label            Display name (a brand, not translated).
	 * @param string      $base_url         HTTPS base URL, without trailing slash; may contain {account_id}.
	 * @param Model[]     $models           Pinned models, recommended first.
	 * @param string      $key_constant     wp-config.php constant that overrides the stored key.
	 * @param string      $key_url          Official page where the user creates a key.
	 * @param string      $privacy_url      Official privacy or data policy page.
	 * @param string      $path             Path appended to the base URL, unless a model has its own.
	 * @param string|null $account_constant wp-config.php constant of the account identifier, when the URL needs one.
	 * @param string      $key_header       Header that carries the key: Authorization (as a bearer token), or the provider's own header (Google: x-goog-api-key).
	 * @phpstan-param non-empty-list<Model> $models
	 */
	public function __construct(
		public readonly ProviderId $id,
		public readonly string $label,
		public readonly string $base_url,
		public readonly array $models,
		public readonly string $key_constant,
		public readonly string $key_url,
		public readonly string $privacy_url,
		public readonly string $path = self::ENDPOINT_PATH,
		public readonly ?string $account_constant = null,
		public readonly string $key_header = self::BEARER,
	) {
	}

	/**
	 * Whether the URL needs an account identifier.
	 */
	public function needs_account(): bool {
		return null !== $this->account_constant;
	}

	/**
	 * Whether a value can be this provider's account identifier.
	 *
	 * @param string $account_id Candidate.
	 */
	public static function is_account_id( string $account_id ): bool {
		return 1 === preg_match( self::ACCOUNT_PATTERN, $account_id );
	}

	/**
	 * Full URL of the endpoint for a model.
	 *
	 * @param Model  $model      Model.
	 * @param string $account_id Account identifier (providers that need one).
	 * @throws InvalidArgumentException When the provider needs an account identifier and this one is not valid.
	 */
	public function endpoint( Model $model, string $account_id = '' ): string {
		$base = $this->base_url;
		if ( $this->needs_account() ) {
			if ( ! self::is_account_id( $account_id ) ) {
				throw new InvalidArgumentException( 'The account ID must be 32 hexadecimal characters.' );
			}
			$base = str_replace( self::ACCOUNT_PLACEHOLDER, $account_id, $base );
		}
		return $base . ( $model->path ?? $this->path );
	}

	/**
	 * The recommended (pinned) model identifier.
	 */
	public function default_model(): string {
		return $this->models[0]->id;
	}

	/**
	 * Every model identifier, recommended first.
	 *
	 * @return list<string>
	 */
	public function model_ids(): array {
		return array_map( static fn ( Model $model ): string => $model->id, $this->models );
	}

	/**
	 * Whether a model identifier is one this provider documents.
	 *
	 * @param string $model Model identifier.
	 */
	public function supports_model( string $model ): bool {
		return in_array( $model, $this->model_ids(), true );
	}

	/**
	 * One model, or the recommended one when the identifier is unknown.
	 *
	 * @param string $id Model identifier.
	 */
	public function model( string $id ): Model {
		foreach ( $this->models as $model ) {
			if ( $model->id === $id ) {
				return $model;
			}
		}
		return $this->models[0];
	}

	/**
	 * The request body, before JSON encoding.
	 *
	 * @param Model                           $model     Model.
	 * @param string|array<int|string, mixed> $state     State.
	 * @param stdClass                        $questions Questions, as sent on the wire (QuestionSet::to_wire()).
	 * @param Privacy                         $privacy   Privacy options.
	 * @return array<string, mixed>
	 * @throws InvalidArgumentException When Google's Decisions API cannot take a question key or the state.
	 */
	public function payload( Model $model, string|array $state, stdClass $questions, Privacy $privacy ): array {
		if ( RequestShape::GoogleDecisions === $model->shape ) {
			return array(
				'model'     => $model->wire(),
				'input'     => self::google_input( $state ),
				'questions' => self::google_questions( $questions ),
			) + $this->privacy_fields( $privacy );
		}

		$request = array(
			'state'     => $state,
			'questions' => $questions,
		);

		$body = RequestShape::Wrapped === $model->shape
			? array(
				'model' => $model->wire(),
				'input' => $request,
			)
			: array( 'model' => $model->wire() ) + $request;

		return $body + $this->privacy_fields( $privacy );
	}

	/**
	 * Google's `input`: the text as is, a JSON state serialised to text, as
	 * the Decisions API asks for structured data (keys stay plain data).
	 *
	 * @param string|array<int|string, mixed> $state State.
	 * @throws InvalidArgumentException When the state cannot be encoded.
	 */
	private static function google_input( string|array $state ): string {
		if ( is_string( $state ) ) {
			return $state;
		}
		$text = wp_json_encode( $state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION );
		if ( false === $text ) {
			throw new InvalidArgumentException( 'The state could not be encoded as JSON (invalid UTF-8 or non-finite number).' );
		}
		return $text;
	}

	/**
	 * The questions in Google's spelling: a yes/no question's criteria are
	 * `true_description` and `false_description` instead of `true` and
	 * `false`; everything else is the System One shape.
	 *
	 * @param stdClass $questions Questions, as sent on the wire (QuestionSet::to_wire()).
	 * @throws InvalidArgumentException When a question key is not one Google accepts.
	 */
	private static function google_questions( stdClass $questions ): stdClass {
		$google = new stdClass();
		foreach ( get_object_vars( $questions ) as $id => $question ) {
			$id = (string) $id;
			if ( 1 !== preg_match( self::GOOGLE_QUESTION_KEY, $id ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text for logs, never rendered as HTML.
				throw new InvalidArgumentException( sprintf( 'Google\'s Decisions API does not accept the question key "%s".', $id ) );
			}
			if ( is_array( $question ) && 'noul' === ( $question['type'] ?? null ) && isset( $question['criteria'] ) ) {
				$criteria     = (array) $question['criteria'];
				$descriptions = array();
				if ( isset( $criteria['true'] ) ) {
					$descriptions['true_description'] = $criteria['true'];
				}
				if ( isset( $criteria['false'] ) ) {
					$descriptions['false_description'] = $criteria['false'];
				}
				$question['criteria'] = (object) $descriptions;
			}
			$google->{$id} = $question;
		}
		return $google;
	}

	/**
	 * Privacy fields to merge into the request body, as documented by each
	 * provider. TypeSafe has no per-request flag (its DPA applies).
	 * - OpenRouter: provider.zdr and provider.data_collection
	 *   (https://openrouter.ai/docs/guides/features/zdr).
	 * - Vercel AI Gateway: providerOptions.gateway.disallowPromptTraining and
	 *   zeroDataRetention (https://vercel.com/docs/ai-gateway/security-and-compliance/zdr).
	 *
	 * @param Privacy $privacy Privacy settings.
	 * @return array<string, mixed>
	 */
	public function privacy_fields( Privacy $privacy ): array {
		if ( ProviderId::OpenRouter === $this->id ) {
			$provider = array();
			if ( $privacy->openrouter_zdr ) {
				$provider['zdr'] = true;
			}
			if ( $privacy->openrouter_deny_data_collection ) {
				$provider['data_collection'] = 'deny';
			}
			return array() === $provider ? array() : array( 'provider' => $provider );
		}

		if ( ProviderId::Vercel === $this->id ) {
			$gateway = array();
			if ( $privacy->vercel_disallow_prompt_training ) {
				$gateway['disallowPromptTraining'] = true;
			}
			if ( $privacy->vercel_zero_data_retention ) {
				$gateway['zeroDataRetention'] = true;
			}
			return array() === $gateway ? array() : array( 'providerOptions' => array( 'gateway' => $gateway ) );
		}

		return array();
	}

	/**
	 * Privacy headers added to the request.
	 * - Cloudflare: cf-aig-collect-log-payload: false keeps the state and the
	 *   answers out of the AI Gateway logs; only metadata (model, tokens,
	 *   status, duration) is logged
	 *   (https://developers.cloudflare.com/ai-gateway/observability/logging/).
	 *   cf-aig-collect-log is not used: it inverts the gateway's default
	 *   instead of setting it, so it would turn logging on where it is off.
	 *
	 * @param Privacy $privacy Privacy settings.
	 * @return array<string, string>
	 */
	public function privacy_headers( Privacy $privacy ): array {
		if ( ProviderId::Cloudflare === $this->id && $privacy->cloudflare_skip_payload_logs ) {
			return array( 'cf-aig-collect-log-payload' => 'false' );
		}
		return array();
	}
}
