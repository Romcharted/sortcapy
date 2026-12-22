<?php
/**
 * The provider catalogue.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jev;

/**
 * The supported providers and their models. Base URLs, model identifiers,
 * context windows and prices come from the providers' own documentation (see
 * docs/architecture.md) and are not filterable: a filter would let any code
 * redirect the API key elsewhere. Adding a provider or a model is one entry
 * here.
 *
 * Only pinned model identifiers are listed; aliases such as jev-latest or
 * typesafe/jev move between releases and would silently change calibrated
 * answers. Cloudflare publishes Clef without a version number: the model
 * that answered is recorded with every decision.
 */
final class ProviderProfiles {

	/**
	 * Jev's list price, USD per million input tokens (output is free), the
	 * same for every version. TypeSafe halves the price of Jev 1.16 until
	 * 2026-12-31 (https://docs.typesafe.ai/models): the standard price is kept
	 * here, so that estimates and caps stay right once the offer ends.
	 */
	public const JEV_PRICE = 0.042;

	/**
	 * Jev's context: 32k tokens per question (the state plus that question).
	 * OpenRouter's catalogue says 262,144: TypeSafe's long-context mode, opt-in
	 * through a header SortCapy does not send.
	 */
	public const JEV_CONTEXT = 32000;

	/**
	 * Characters of text Jev reads in every language (Chinese and Japanese:
	 * about one token per character), with room for the question.
	 */
	public const JEV_TEXT_LIMIT = 30000;

	/**
	 * Characters of text Clef and Clef Omni (64k tokens) read in every
	 * language, with room for the questions.
	 */
	public const CLEF_TEXT_LIMIT = 58000;

	/**
	 * Characters of text Clef Flash (24,576 tokens) reads in every language.
	 */
	public const CLEF_FLASH_TEXT_LIMIT = 22000;

	/**
	 * Most bytes of one image sent to Clef and Clef Omni: about 300 KB
	 * (https://openrouter.ai/docs/guides/community/multimodal-decisions#limits).
	 */
	public const CLEF_IMAGE_BYTES = 300 * 1024;

	/**
	 * Most bytes of one image sent to Clef Flash: its 24,576 tokens at about
	 * 4 base64 characters per token leave about 70 KB of image.
	 */
	public const CLEF_FLASH_IMAGE_BYTES = 70 * 1024;

	/**
	 * Gemini Decision's list price (1 and 2), USD per million input tokens, at Google
	 * (paid tier), OpenRouter and Vercel alike (output is free).
	 */
	public const GEMINI_DECISION_PRICE = 0.10;

	/**
	 * Gemini Decision's context (1 and 2): 262,144 tokens for the input and every
	 * question together.
	 */
	public const GEMINI_DECISION_CONTEXT = 262144;

	/**
	 * Characters of text Gemini Decision reads in every language (about one
	 * token per character in Chinese and Japanese), with room for the
	 * questions.
	 */
	public const GEMINI_DECISION_TEXT_LIMIT = 200000;

	/**
	 * The WordPress AI connector's only "model": whichever default text model
	 * the connector picks. SortCapy does not know its price.
	 */
	public const CONNECTOR_MODEL = 'connector-default';

	/**
	 * Characters of text sent to a connector: generative models are slower
	 * and billed per token, so less than Jev reads.
	 */
	public const CONNECTOR_TEXT_LIMIT = 8000;

	/**
	 * Base URL of Cloudflare's AI REST API.
	 */
	private const CLOUDFLARE_BASE = 'https://api.cloudflare.com/client/v4/accounts/' . ProviderProfile::ACCOUNT_PLACEHOLDER;

	/**
	 * Built profiles, keyed by identifier.
	 *
	 * @var array<string, ProviderProfile>|null
	 */
	private ?array $profiles = null;

	/**
	 * Every profile, keyed by identifier, in display order.
	 *
	 * @return array<string, ProviderProfile>
	 */
	public function all(): array {
		if ( null === $this->profiles ) {
			$this->profiles = array();
			foreach ( $this->build() as $profile ) {
				$this->profiles[ $profile->id->value ] = $profile;
			}
		}
		return $this->profiles;
	}

	/**
	 * One profile.
	 *
	 * @param ProviderId $id Identifier.
	 */
	public function get( ProviderId $id ): ProviderProfile {
		return $this->all()[ $id->value ];
	}

	/**
	 * Image types every model that gets images reads (Jev: PNG and JPEG only).
	 */
	private const IMAGE_TYPES = array( 'image/jpeg', 'image/png', 'image/webp' );

	/**
	 * Most images SortCapy sends in one request: Clef's limit, and the most a
	 * Source may be set to.
	 */
	public const MAX_IMAGES = 4;

	/**
	 * Jev's images (https://docs.typesafe.ai/images): PNG or JPEG, 280 to
	 * 1,568 pixels per side, in TypeSafe's `assets` shape. TypeSafe calls the
	 * feature "Dreamer-ready", not ready for production, and OpenRouter runs
	 * every Jev request with an image in TypeSafe's slower, less accurate
	 * long-context mode: declared here, never sent (owner decision of
	 * 2026-11-13).
	 */
	private static function jev_images(): ImageSupport {
		return new ImageSupport( ImageEncoding::TypeSafeAssets, false, ImageSupport::REASON_BETA, self::MAX_IMAGES, 280, 1568, 4 * 1048576, array( 'image/jpeg', 'image/png' ) );
	}

	/**
	 * Gemini Decision's images on OpenRouter (`image_url` parts in the
	 * state array) or at Google (`image` blocks), at Google's `low`
	 * resolution: about 280 tokens each.
	 *
	 * @param ImageEncoding $encoding Request shape.
	 */
	private static function gemini_images( ImageEncoding $encoding ): ImageSupport {
		return new ImageSupport( $encoding, true, null, self::MAX_IMAGES, 1, 1568, 4 * 1048576, self::IMAGE_TYPES, 280, 'low' );
	}

	/**
	 * Clef's images on Cloudflare: at most 4 (4 MiB each, 8 MiB together),
	 * scaled to at most about one megapixel and 1,024 tokens. Workers AI
	 * estimates a request's tokens from the base64 length (about 4
	 * characters per token) before reading it, so each image is kept small:
	 * about 300 KB for Clef and Clef Omni (OpenRouter's guidance), less for
	 * Clef Flash and its 24,576-token context.
	 *
	 * @param int $max_bytes Most bytes of one image.
	 */
	private static function clef_images( int $max_bytes ): ImageSupport {
		return new ImageSupport( ImageEncoding::CloudflareImages, true, null, self::MAX_IMAGES, 1, 1024, $max_bytes, self::IMAGE_TYPES, 1027 );
	}

	/**
	 * A Jev model as TypeSafe and OpenRouter serve it: text and images
	 * (TypeSafe's image guide, OpenRouter's catalogue), on every zero data
	 * retention list. Images are never sent (jev_images()).
	 *
	 * @param string $id    Identifier at this provider.
	 * @param string $label Display name.
	 */
	private static function jev( string $id, string $label ): Model {
		return new Model( $id, $label, ModelFamily::Jev, self::JEV_CONTEXT, self::JEV_PRICE, self::JEV_TEXT_LIMIT, inputs: array( InputType::Image ), zero_data_retention: true, images: self::jev_images() );
	}

	/**
	 * A Clef model on Cloudflare (native body, one path per model).
	 *
	 * @param string      $name           Short name (clef, clef-flash, clef-omni).
	 * @param string      $label          Display name.
	 * @param int         $context_tokens Context window.
	 * @param float       $price          USD per million input tokens.
	 * @param int         $text_limit     Characters of text.
	 * @param InputType[] $inputs         Kinds of input besides text.
	 * @param int         $image_bytes    Most bytes of one image sent.
	 * @phpstan-param positive-int $context_tokens
	 * @phpstan-param positive-int $text_limit
	 * @phpstan-param list<InputType> $inputs
	 */
	private static function clef( string $name, string $label, int $context_tokens, float $price, int $text_limit, array $inputs, int $image_bytes ): Model {
		return new Model( '@cf/cloudflare/' . $name, $label, ModelFamily::Clef, $context_tokens, $price, $text_limit, $name, '/ai/run/@cf/cloudflare/' . $name, inputs: $inputs, zero_data_retention: true, images: self::clef_images( $image_bytes ) );
	}

	/**
	 * A Gemini Decision model on a TypeSafe-compatible gateway (OpenRouter,
	 * Vercel): same body as Jev. Both gateways serve Gemini Decision 1 from
	 * Google AI Studio only, outside their zero data retention routing, and
	 * Gemini Decision 2 from Vertex AI too, inside it.
	 *
	 * @param string       $id                  Identifier at this provider.
	 * @param string       $label               Display name.
	 * @param InputType[]  $inputs              Kinds of input the gateway forwards besides text.
	 * @param ImageSupport $images              What SortCapy sends in images.
	 * @param bool         $zero_data_retention Whether the gateway serves it under zero data retention.
	 * @phpstan-param list<InputType> $inputs
	 */
	private static function gemini_decision( string $id, string $label, array $inputs, ImageSupport $images, bool $zero_data_retention ): Model {
		return new Model( $id, $label, ModelFamily::GeminiDecision, self::GEMINI_DECISION_CONTEXT, self::GEMINI_DECISION_PRICE, self::GEMINI_DECISION_TEXT_LIMIT, inputs: $inputs, zero_data_retention: $zero_data_retention, images: $images );
	}

	/**
	 * A Gemini Decision model at Google (Decisions API).
	 *
	 * @param string $id    Identifier.
	 * @param string $label Display name.
	 */
	private static function google_gemini_decision( string $id, string $label ): Model {
		return new Model( $id, $label, ModelFamily::GeminiDecision, self::GEMINI_DECISION_CONTEXT, self::GEMINI_DECISION_PRICE, self::GEMINI_DECISION_TEXT_LIMIT, null, null, RequestShape::GoogleDecisions, array( InputType::Image, InputType::Audio, InputType::Video, InputType::Pdf ), images: self::gemini_images( ImageEncoding::GoogleBlocks ) );
	}

	/**
	 * A Jev model on Vercel AI Gateway. Vercel's Decision guide: "Models that
	 * only accept text, such as typesafe-ai/jev, return a 400 error for
	 * requests with images", although its catalogue lists images for the
	 * pinned versions. Text only.
	 *
	 * @param string $id    Identifier.
	 * @param string $label Display name.
	 */
	private static function vercel_jev( string $id, string $label ): Model {
		return new Model( $id, $label, ModelFamily::Jev, self::JEV_CONTEXT, self::JEV_PRICE, self::JEV_TEXT_LIMIT, zero_data_retention: true, images: ImageSupport::none( ImageSupport::REASON_UNDOCUMENTED ) );
	}

	/**
	 * The profile list.
	 *
	 * @return list<ProviderProfile>
	 */
	private function build(): array {
		return array(
			// phpcs:disable PluginCheck.CodeAnalysis.AIProvider.DirectIntegration -- Jev's /v1/systemone returns calibrated probabilities per question, which the WordPress AI Client cannot ask for; the AI Client is offered too (the last profile).
			new ProviderProfile(
				ProviderId::OpenRouter,
				'OpenRouter',
				'https://openrouter.ai/api',
				array(
					self::jev( 'typesafe/jev-1.16', 'Jev 1.16' ),
					self::jev( 'typesafe/jev-1.14', 'Jev 1.14' ),
					self::jev( 'typesafe/jev-1.13', 'Jev 1.13' ),
					// https://openrouter.ai/google/gemini-decision-2 and -1: text, images, audio, video, files.
					self::gemini_decision( 'google/gemini-decision-2', 'Gemini Decision 2', array( InputType::Image, InputType::Audio, InputType::Video, InputType::Pdf ), self::gemini_images( ImageEncoding::StateParts ), true ),
					self::gemini_decision( 'google/gemini-decision-1', 'Gemini Decision 1', array( InputType::Image, InputType::Audio, InputType::Video, InputType::Pdf ), self::gemini_images( ImageEncoding::StateParts ), false ),
				),
				'SORTCAPY_OPENROUTER_API_KEY',
				'https://openrouter.ai/settings/keys',
				'https://openrouter.ai/docs/guides/privacy/data-collection'
			),
			// phpcs:enable PluginCheck.CodeAnalysis.AIProvider.DirectIntegration
			new ProviderProfile(
				ProviderId::TypeSafe,
				'TypeSafe',
				'https://api.typesafe.ai',
				array( self::jev( 'jev-1.16.0', 'Jev 1.16' ), self::jev( 'jev-1.14.0', 'Jev 1.14' ), self::jev( 'jev-1.13.0', 'Jev 1.13' ) ),
				'SORTCAPY_TYPESAFE_API_KEY',
				'https://console.typesafe.ai/keys',
				'https://typesafe.ai/legal/privacy-policy'
			),
			new ProviderProfile(
				ProviderId::Vercel,
				'Vercel AI Gateway',
				'https://ai-gateway.vercel.sh/typesafe',
				array(
					self::vercel_jev( 'typesafe-ai/jev-1.16.0', 'Jev 1.16' ),
					self::vercel_jev( 'typesafe-ai/jev-1.14.0', 'Jev 1.14' ),
					// The TypeSafe-compatible API forwards text and images
					// (https://vercel.com/changelog/gemini-decision-1-now-available-on-ai-gateway),
					// but no page shows how an image is written there: text only.
					self::gemini_decision( 'google/gemini-decision-2', 'Gemini Decision 2', array( InputType::Image ), ImageSupport::none( ImageSupport::REASON_UNDOCUMENTED ), true ),
					self::gemini_decision( 'google/gemini-decision-1', 'Gemini Decision 1', array( InputType::Image ), ImageSupport::none( ImageSupport::REASON_UNDOCUMENTED ), false ),
				),
				'SORTCAPY_VERCEL_API_KEY',
				'https://vercel.com/docs/ai-gateway/authentication-and-byok',
				'https://vercel.com/docs/ai-gateway/security-and-compliance/zdr'
			),
			new ProviderProfile(
				ProviderId::Cloudflare,
				'Cloudflare',
				self::CLOUDFLARE_BASE,
				array(
					// Cloudflare does not serve Jev 1.16 (checked on 2026-12-22).
					// Third-party model on the universal endpoint: body wrapped in
					// `input`. Cloudflare documents images in `input.assets` as a
					// beta "not recommended for production"
					// (https://developers.cloudflare.com/ai/models/typesafe/jev-1.14.0/).
					new Model( 'typesafe/jev-1.14.0', 'Jev 1.14', ModelFamily::Jev, self::JEV_CONTEXT, self::JEV_PRICE, self::JEV_TEXT_LIMIT, null, null, RequestShape::Wrapped, array( InputType::Image ), zero_data_retention: true, images: self::jev_images() ),
					self::clef( 'clef-flash', 'Clef Flash', 24576, 0.038, self::CLEF_FLASH_TEXT_LIMIT, array( InputType::Image ), self::CLEF_FLASH_IMAGE_BYTES ),
					self::clef( 'clef', 'Clef', 65536, 0.24, self::CLEF_TEXT_LIMIT, array( InputType::Image ), self::CLEF_IMAGE_BYTES ),
					self::clef( 'clef-omni', 'Clef Omni', 64000, 0.15, self::CLEF_TEXT_LIMIT, array( InputType::Image, InputType::Audio, InputType::Video ), self::CLEF_IMAGE_BYTES ),
				),
				'SORTCAPY_CLOUDFLARE_API_TOKEN',
				// phpcs:disable PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- Links shown in Settings (where to create a token, privacy policy), never loaded: the sniff matches any cloudflare.com URL but api.cloudflare.com.
				'https://dash.cloudflare.com/profile/api-tokens',
				'https://www.cloudflare.com/privacypolicy/',
				// phpcs:enable PluginCheck.CodeAnalysis.Offloading.OffloadedContent
				'/ai/run',
				'SORTCAPY_CLOUDFLARE_ACCOUNT_ID'
			),
			// phpcs:disable PluginCheck.CodeAnalysis.AIProvider.DirectIntegration -- Google's Decisions API returns calibrated probabilities per question, which the WordPress AI Client cannot ask for.
			new ProviderProfile(
				ProviderId::Google,
				'Google AI Studio',
				'https://generativelanguage.googleapis.com/v1beta',
				array(
					// https://aistudio.google.com/docs/models/gemini-decision-1:
					// Google publishes no dated version; the model that answered
					// is recorded with every decision, as for Clef.
					self::google_gemini_decision( 'gemini-decision-1', 'Gemini Decision 1' ),
					self::google_gemini_decision( 'gemini-decision-2', 'Gemini Decision 2' ),
				),
				'SORTCAPY_GOOGLE_API_KEY',
				'https://aistudio.google.com/apikey',
				'https://aistudio.google.com/docs/terms',
				'/decisions',
				null,
				'x-goog-api-key'
			),
			// phpcs:enable PluginCheck.CodeAnalysis.AIProvider.DirectIntegration
			// No endpoint, no key: Providers\WpAiClientProvider goes through
			// wp_ai_client_prompt() and the key of Settings > Connectors.
			new ProviderProfile(
				ProviderId::WpAiClient,
				'WordPress AI connector',
				'',
				array( new Model( self::CONNECTOR_MODEL, 'Connector default model', ModelFamily::Connector, 2 * self::CONNECTOR_TEXT_LIMIT, 0.0, self::CONNECTOR_TEXT_LIMIT ) ),
				'',
				'options-connectors.php',
				''
			),
		);
	}
}
