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
	 * Jev's list price, USD per million input tokens (output is free).
	 */
	public const JEV_PRICE = 0.042;

	/**
	 * Jev's context: 32k tokens per question (the state plus that question).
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
	 * Gemini Decision 1's list price, USD per million input tokens, at Google
	 * (paid tier), OpenRouter and Vercel alike (output is free).
	 */
	public const GEMINI_DECISION_PRICE = 0.10;

	/**
	 * Gemini Decision 1's context: 262,144 tokens for the input and every
	 * question together.
	 */
	public const GEMINI_DECISION_CONTEXT = 262144;

	/**
	 * Characters of text Gemini Decision 1 reads in every language (about one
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
	 * A Jev model as every provider but Cloudflare serves it: text and images
	 * (OpenRouter and Vercel catalogues, TypeSafe's image guide), on every
	 * zero data retention list.
	 *
	 * @param string $id    Identifier at this provider.
	 * @param string $label Display name.
	 */
	private static function jev( string $id, string $label ): Model {
		return new Model( $id, $label, ModelFamily::Jev, self::JEV_CONTEXT, self::JEV_PRICE, self::JEV_TEXT_LIMIT, inputs: array( InputType::Image ), zero_data_retention: true );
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
	 * @phpstan-param positive-int $context_tokens
	 * @phpstan-param positive-int $text_limit
	 * @phpstan-param list<InputType> $inputs
	 */
	private static function clef( string $name, string $label, int $context_tokens, float $price, int $text_limit, array $inputs ): Model {
		return new Model( '@cf/cloudflare/' . $name, $label, ModelFamily::Clef, $context_tokens, $price, $text_limit, $name, '/ai/run/@cf/cloudflare/' . $name, inputs: $inputs, zero_data_retention: true );
	}

	/**
	 * Gemini Decision 1 on a TypeSafe-compatible gateway (OpenRouter,
	 * Vercel): same body as Jev, served by Google AI Studio, so outside the
	 * gateways' zero data retention routing.
	 *
	 * @param string      $id     Identifier at this provider.
	 * @param InputType[] $inputs Kinds of input the gateway forwards besides text.
	 * @phpstan-param list<InputType> $inputs
	 */
	private static function gemini_decision( string $id, array $inputs ): Model {
		return new Model( $id, 'Gemini Decision 1', ModelFamily::GeminiDecision, self::GEMINI_DECISION_CONTEXT, self::GEMINI_DECISION_PRICE, self::GEMINI_DECISION_TEXT_LIMIT, inputs: $inputs );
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
					self::jev( 'typesafe/jev-1.14', 'Jev 1.14' ),
					self::jev( 'typesafe/jev-1.13', 'Jev 1.13' ),
					// https://openrouter.ai/google/gemini-decision-1: text, images, audio, video, files.
					self::gemini_decision( 'google/gemini-decision-1', array( InputType::Image, InputType::Audio, InputType::Video, InputType::Pdf ) ),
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
				array( self::jev( 'jev-1.14.0', 'Jev 1.14' ), self::jev( 'jev-1.13.0', 'Jev 1.13' ) ),
				'SORTCAPY_TYPESAFE_API_KEY',
				'https://console.typesafe.ai/keys',
				'https://typesafe.ai/legal/privacy-policy'
			),
			new ProviderProfile(
				ProviderId::Vercel,
				'Vercel AI Gateway',
				'https://ai-gateway.vercel.sh/typesafe',
				array(
					self::jev( 'typesafe-ai/jev-1.14.0', 'Jev 1.14' ),
					// The TypeSafe-compatible API forwards text and images only
					// (https://vercel.com/changelog/gemini-decision-1-now-available-on-ai-gateway).
					self::gemini_decision( 'google/gemini-decision-1', array( InputType::Image ) ),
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
					// Third-party model on the universal endpoint: body wrapped in
					// `input`. Cloudflare documents text only for it.
					new Model( 'typesafe/jev-1.14.0', 'Jev 1.14', ModelFamily::Jev, self::JEV_CONTEXT, self::JEV_PRICE, self::JEV_TEXT_LIMIT, null, null, RequestShape::Wrapped, zero_data_retention: true ),
					self::clef( 'clef-flash', 'Clef Flash', 24576, 0.038, self::CLEF_FLASH_TEXT_LIMIT, array( InputType::Image ) ),
					self::clef( 'clef', 'Clef', 65536, 0.24, self::CLEF_TEXT_LIMIT, array( InputType::Image ) ),
					self::clef( 'clef-omni', 'Clef Omni', 64000, 0.15, self::CLEF_TEXT_LIMIT, array( InputType::Image, InputType::Audio, InputType::Video ) ),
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
					new Model( 'gemini-decision-1', 'Gemini Decision 1', ModelFamily::GeminiDecision, self::GEMINI_DECISION_CONTEXT, self::GEMINI_DECISION_PRICE, self::GEMINI_DECISION_TEXT_LIMIT, null, null, RequestShape::GoogleDecisions, array( InputType::Image, InputType::Audio, InputType::Video, InputType::Pdf ) ),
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
