<?php
/**
 * The sortcapy/classify-text ability.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Abilities;

use InvalidArgumentException;
use SortCapy\Capabilities;
use SortCapy\Db\DecisionRepository;
use SortCapy\Jev\ChoiceAnswer;
use SortCapy\Jev\ChoiceQuestion;
use SortCapy\Jev\Client;
use SortCapy\Jev\Clock;
use SortCapy\Jev\ErrorKind;
use SortCapy\Jev\JevException;
use SortCapy\Jev\QuestionSet;
use SortCapy\Jev\RequestOptions;
use SortCapy\Pipeline\Decision;
use SortCapy\Pipeline\DecisionPolicy;
use SortCapy\Pipeline\RealtimeGate;
use SortCapy\Settings\Settings;
use SortCapy\Sources\Category;
use SortCapy\Sources\Registry;
use SortCapy\Sources\Source;
use SortCapy\Sources\SourceSettings;
use SortCapy\Sources\SourceSettingsStore;
use WP_Error;

// Exception messages are translated plain text, returned in a WP_Error.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Classifies a given text with the selected provider and model, through the
 * WordPress Abilities API (WordPress 6.9+): from PHP (`wp_get_ability()`),
 * the REST API (`/wp-abilities/v1`) and AI agents through the MCP Adapter.
 *
 * - It applies nothing and stores nothing: no decision row, no meta, no
 *   log. The text is sent to the provider and forgotten.
 * - Annotations: destructive false, idempotent true, but readonly false.
 *   WordPress makes a read-only ability answer GET only, with the input in
 *   the URL, where the text would end up in server logs; and each call
 *   spends the site's credit at the provider. So it is called with POST.
 * - Only users with `manage_sortcapy` (who could start a bulk job, which
 *   spends credit too).
 * - Either a Source (its categories, instructions, labels and thresholds:
 *   the answer says what the Source would do) or ad hoc categories, checked
 *   like a Source's (identifier, lengths, 2 to 20).
 * - In demo mode, or without a key, a clear error and no simulated answer.
 *
 * The state sent holds the text, the object type (with a Source) and the
 * site language only: real-time classification sees more fields, so its
 * answer can differ slightly.
 */
final class ClassifyText {

	public const NAME = 'sortcapy/classify-text';

	public const CATEGORY = 'sortcapy';

	/**
	 * Instructions of the ad hoc question when the caller gives none.
	 */
	public const DEFAULT_INSTRUCTIONS = 'Choose the category that best describes the text.';

	/**
	 * Longest instructions accepted with ad hoc categories.
	 */
	public const INSTRUCTIONS_MAX = 500;

	/**
	 * Builds the ability.
	 *
	 * @param Client              $client   Client.
	 * @param Settings            $settings Provider, model, key, demo mode.
	 * @param Registry            $registry Sources.
	 * @param SourceSettingsStore $sources  Source settings.
	 * @param Clock               $clock    Clock (latency).
	 */
	public function __construct(
		private Client $client,
		private Settings $settings,
		private Registry $registry,
		private SourceSettingsStore $sources,
		private Clock $clock,
	) {
	}

	/**
	 * Registers the category (wp_abilities_api_categories_init).
	 */
	public function register_category(): void {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'SortCapy', 'sortcapy' ),
				'description' => __( 'Classify text with the decision model SortCapy uses.', 'sortcapy' ),
			)
		);
	}

	/**
	 * Registers the ability (wp_abilities_api_init).
	 */
	public function register(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		wp_register_ability(
			self::NAME,
			array(
				'label'               => __( 'Classify a text', 'sortcapy' ),
				'description'         => __( 'Classifies a text with the decision model selected in SortCapy, into the categories of a SortCapy source (for example "comments": legitimate, spam, aggressive) or into categories you give. Returns the category, the confidence and, with a source, what the source would do. Nothing is applied to the site and nothing is stored; each call is billed by the AI provider.', 'sortcapy' ),
				'category'            => self::CATEGORY,
				'input_schema'        => self::input_schema(),
				'output_schema'       => self::output_schema(),
				'execute_callback'    => array( $this, 'execute' ),
				'permission_callback' => array( $this, 'can_execute' ),
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => true,
					),
					// WordPress 7.1 reads `public`; 6.9 and 7.0 need the
					// per-channel flags (REST API, MCP Adapter).
					'public'       => true,
					'show_in_rest' => true,
					'mcp'          => array(
						'public' => true,
						'type'   => 'tool',
					),
				),
			)
		);
	}

	/**
	 * Permission: users who manage SortCapy (each call spends credit).
	 *
	 * @param mixed $input Input (unused).
	 */
	public function can_execute( mixed $input = null ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Abilities API signature.
		return current_user_can( Capabilities::MANAGE );
	}

	/**
	 * Classifies the text.
	 *
	 * @param mixed $input Input matching input_schema().
	 * @return array<string, mixed>|WP_Error
	 */
	public function execute( mixed $input = null ) {
		if ( $this->settings->demo() ) {
			return new WP_Error( 'sortcapy_demo_mode', __( 'SortCapy is in demo mode: add an API key in SortCapy > Settings to classify real text.', 'sortcapy' ), array( 'status' => 409 ) );
		}

		$input = is_array( $input ) ? $input : array();
		$text  = is_string( $input['text'] ?? null ) ? trim( $input['text'] ) : '';
		if ( '' === $text ) {
			return new WP_Error( 'sortcapy_empty_text', __( 'Give a text to classify.', 'sortcapy' ), array( 'status' => 400 ) );
		}
		$limit = Settings::text_limit();
		if ( mb_strlen( $text ) > $limit ) {
			/* translators: %d: maximum number of characters. */
			return new WP_Error( 'sortcapy_text_too_long', sprintf( __( 'The text is longer than the %d characters the selected model reads.', 'sortcapy' ), $limit ), array( 'status' => 400 ) );
		}

		$has_source     = is_string( $input['source'] ?? null ) && '' !== $input['source'];
		$has_categories = isset( $input['categories'] );
		if ( $has_source === $has_categories ) {
			return new WP_Error( 'sortcapy_source_or_categories', __( 'Give either a source or categories, not both.', 'sortcapy' ), array( 'status' => 400 ) );
		}

		$source   = null;
		$settings = null;
		$language = (string) get_bloginfo( 'language' );
		if ( $has_source ) {
			$source = $this->registry->get( (string) $input['source'] );
			if ( null === $source ) {
				return new WP_Error( 'sortcapy_source_not_found', __( 'This source does not exist.', 'sortcapy' ), array( 'status' => 404 ) );
			}
			$settings  = $this->sources->get( $source );
			$questions = $source->questions( $settings );
			$state     = array(
				'type'          => $source->object_type(),
				'text'          => $text,
				'site_language' => $language,
			);
		} else {
			try {
				$questions = self::ad_hoc_questions( $input['categories'], $input['instructions'] ?? null );
			} catch ( InvalidArgumentException $error ) {
				return new WP_Error( 'sortcapy_invalid_categories', $error->getMessage(), array( 'status' => 400 ) );
			}
			$state = array(
				'text'          => $text,
				'site_language' => $language,
			);
		}//end if

		$start = $this->clock->now();
		try {
			$connection = $this->settings->connection();
			$result     = $this->client->system_one( $connection, $state, $questions, new RequestOptions( timeout: 10.0, budget: 20.0, max_retries: 1 ) );
		} catch ( JevException $error ) {
			$status = ErrorKind::NotConfigured === $error->kind ? 409 : 502;
			return new WP_Error( 'sortcapy_' . $error->kind->value, $error->user_message(), array( 'status' => $status ) );
		}
		$latency = (int) round( max( 0.0, $this->clock->now() - $start ) * 1000 );

		$answer = null !== $source && null !== $settings ? $source->choice( $result, $settings ) : $result->answer( Source::QUESTION );
		$label  = $answer instanceof ChoiceAnswer ? $answer->choice : null;
		$conf   = $answer instanceof ChoiceAnswer ? round( max( 0.0, min( 1.0, $answer->confidence() ) ), 4 ) : null;

		$status = null;
		$action = null;
		$flags  = array();
		if ( null !== $source && null !== $settings ) {
			$category = null === $label ? null : $settings->category( $label );
			$status   = null === $category || null === $conf ? Decision::PENDING_REVIEW : DecisionPolicy::status( $conf, $settings, $category->id );
			$action   = $category?->action;
			$flags    = $source->flags( $result, $settings );
		}

		return array(
			'label'          => $label,
			'confidence'     => $conf,
			'probabilities'  => (object) ( $answer instanceof ChoiceAnswer ? $answer->probabilities : array() ),
			'source'         => $source?->id(),
			'status'         => $status,
			'action'         => $action,
			'flags'          => (object) $flags,
			'provider'       => $this->settings->provider()->value,
			'model'          => $result->model,
			'prompt_version' => RealtimeGate::prompt_version( $questions ),
			'input_tokens'   => $result->usage->input_tokens,
			'cost_nanos'     => DecisionRepository::nanos( $result->usage->cost, $result->usage->input_tokens, Settings::nanos_per_token() ),
			'latency_ms'     => $latency,
		);
	}

	/**
	 * The question built from ad hoc categories, checked like a Source's.
	 *
	 * @param mixed $categories   List of {id, description}.
	 * @param mixed $instructions Optional instructions.
	 * @throws InvalidArgumentException With a translated message when invalid.
	 */
	public static function ad_hoc_questions( mixed $categories, mixed $instructions ): QuestionSet {
		if ( ! is_array( $categories ) || count( $categories ) < SourceSettings::MIN_CATEGORIES || count( $categories ) > SourceSettings::MAX_CATEGORIES ) {
			throw new InvalidArgumentException(
				sprintf(
					/* translators: 1: minimum number of categories, 2: maximum number. */
					__( 'Give between %1$d and %2$d categories.', 'sortcapy' ),
					(int) SourceSettings::MIN_CATEGORIES,
					(int) SourceSettings::MAX_CATEGORIES
				)
			);
		}

		$criteria = array();
		foreach ( $categories as $item ) {
			$id          = is_array( $item ) && is_string( $item['id'] ?? null ) ? trim( $item['id'] ) : '';
			$description = is_array( $item ) && is_string( $item['description'] ?? null ) ? trim( sanitize_textarea_field( $item['description'] ) ) : '';
			if ( 1 !== preg_match( Category::ID_PATTERN, $id ) ) {
				throw new InvalidArgumentException( __( 'Category identifiers use 1 to 32 lowercase letters, digits or underscores.', 'sortcapy' ) );
			}
			if ( isset( $criteria[ $id ] ) ) {
				/* translators: %s: category identifier. */
				throw new InvalidArgumentException( sprintf( __( 'The category identifier "%s" is used twice.', 'sortcapy' ), $id ) );
			}
			if ( '' === $description || mb_strlen( $description ) > Category::DESCRIPTION_MAX ) {
				/* translators: %d: maximum length. */
				throw new InvalidArgumentException( sprintf( __( 'Category descriptions have 1 to %d characters.', 'sortcapy' ), Category::DESCRIPTION_MAX ) );
			}
			$criteria[ $id ] = $description;
		}

		$text = is_string( $instructions ) ? trim( sanitize_textarea_field( $instructions ) ) : '';
		if ( mb_strlen( $text ) > self::INSTRUCTIONS_MAX ) {
			/* translators: %d: maximum length. */
			throw new InvalidArgumentException( sprintf( __( 'Instructions have at most %d characters.', 'sortcapy' ), self::INSTRUCTIONS_MAX ) );
		}

		return new QuestionSet( array( Source::QUESTION => new ChoiceQuestion( '' === $text ? self::DEFAULT_INSTRUCTIONS : $text, $criteria ) ) );
	}

	/**
	 * JSON Schema of the input (draft 4 subset understood by WordPress).
	 *
	 * @return array<string, mixed>
	 */
	public static function input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'text'         => array(
					'type'        => 'string',
					'description' => __( 'The text to classify. It is sent to the AI provider selected in SortCapy and not stored.', 'sortcapy' ),
					'minLength'   => 1,
				),
				'source'       => array(
					'type'        => 'string',
					'description' => __( 'Identifier of a SortCapy source whose categories, instructions and thresholds are used, for example "comments", "posts" or "registrations". Leave out to give categories.', 'sortcapy' ),
					'pattern'     => '^[a-z0-9_]{1,32}$',
				),
				'categories'   => array(
					'type'        => 'array',
					'description' => __( 'Categories to choose from when no source is given: 2 to 20, each with an identifier and a description.', 'sortcapy' ),
					'minItems'    => SourceSettings::MIN_CATEGORIES,
					'maxItems'    => SourceSettings::MAX_CATEGORIES,
					'items'       => array(
						'type'                 => 'object',
						'properties'           => array(
							'id'          => array(
								'type'    => 'string',
								'pattern' => '^[a-z0-9_]{1,32}$',
							),
							'description' => array(
								'type'      => 'string',
								'minLength' => 1,
								'maxLength' => Category::DESCRIPTION_MAX,
							),
						),
						'required'             => array( 'id', 'description' ),
						'additionalProperties' => false,
					),
				),
				'instructions' => array(
					'type'        => 'string',
					'description' => __( 'What to decide, with categories you give (optional).', 'sortcapy' ),
					'maxLength'   => self::INSTRUCTIONS_MAX,
				),
			),
			'required'             => array( 'text' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * JSON Schema of the output.
	 *
	 * @return array<string, mixed>
	 */
	public static function output_schema(): array {
		$nullable_string = array( 'type' => array( 'string', 'null' ) );
		return array(
			'type'       => 'object',
			'properties' => array(
				'label'          => array_merge( $nullable_string, array( 'description' => __( 'Category chosen by the model.', 'sortcapy' ) ) ),
				'confidence'     => array(
					'type'        => array( 'number', 'null' ),
					'description' => __( 'Confidence between 0 and 1.', 'sortcapy' ),
				),
				'probabilities'  => array(
					'type'        => 'object',
					'description' => __( 'Probability of each category.', 'sortcapy' ),
				),
				'source'         => $nullable_string,
				'status'         => array_merge( $nullable_string, array( 'description' => __( 'With a source: auto (its action would be applied), suggested (a cautious version of it) or pending_review (held for a human).', 'sortcapy' ) ) ),
				'action'         => array_merge( $nullable_string, array( 'description' => __( 'With a source: the action of the chosen category (never applied by this ability).', 'sortcapy' ) ) ),
				'flags'          => array(
					'type'        => 'object',
					'description' => __( 'With a source: the labels the model set, with their probability.', 'sortcapy' ),
				),
				'provider'       => array( 'type' => 'string' ),
				'model'          => array(
					'type'        => 'string',
					'description' => __( 'Model version that answered.', 'sortcapy' ),
				),
				'prompt_version' => array( 'type' => 'string' ),
				'input_tokens'   => array( 'type' => 'integer' ),
				'cost_nanos'     => array(
					'type'        => 'integer',
					'description' => __( 'Cost of the call in billionths of a US dollar.', 'sortcapy' ),
				),
				'latency_ms'     => array( 'type' => 'integer' ),
			),
		);
	}
}
