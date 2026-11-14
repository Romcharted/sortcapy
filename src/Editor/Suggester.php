<?php
/**
 * Term suggestions for content being written in the block editor.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Editor;

use InvalidArgumentException;
use SortCapy\Db\DecisionRepository;
use SortCapy\Jev\ChoiceAnswer;
use SortCapy\Jev\CircuitBreaker;
use SortCapy\Jev\Client;
use SortCapy\Jev\Clock;
use SortCapy\Jev\ErrorKind;
use SortCapy\Jev\JevException;
use SortCapy\Jev\RequestOptions;
use SortCapy\Jev\Result;
use SortCapy\Pipeline\RealtimeGate;
use SortCapy\Settings\Settings;
use SortCapy\Sources\Images\ImageRef;
use SortCapy\Sources\Images\SourceImages;
use SortCapy\Sources\Item;
use SortCapy\Sources\Posts\PostsSource;
use SortCapy\Sources\Posts\TermsSource;
use SortCapy\Sources\Source;
use SortCapy\Sources\SourceSettings;
use SortCapy\Sources\SourceSettingsStore;
use WP_Error;
use WP_Post;
use WP_Taxonomy;
use WP_Term;

/**
 * Asks the selected model which terms fit the content on screen in the block
 * editor (lot 20.4), when the author clicks "Suggest terms".
 *
 * - The state is the one of the first publication (PostsSource), built from
 *   the title, excerpt and content on screen and the terms checked there,
 *   even before anything is saved; the same questions, so the same terms.
 * - Nothing is applied and nothing is stored: no decision row, no meta. The
 *   author adds a term in the editor, and nothing is saved until they save.
 *   Only the counter of the day is kept (SuggestLimits).
 * - Only the terms the author can assign, in taxonomies shown in the block
 *   editor (show_in_rest), are returned.
 * - The featured image goes with it under the rules of lot 20.3: the Source
 *   sends images and the active model reads them.
 * - No shadow call: it would double the cost of every click.
 */
final class Suggester {

	/**
	 * Most terms returned.
	 */
	public const MAX_SUGGESTIONS = 5;

	/**
	 * Terms below this probability are not shown.
	 */
	public const MIN_PROBABILITY = 0.05;

	/**
	 * Longest content accepted, in characters (it is cut to the Source's
	 * "Maximum text length" before it is sent).
	 */
	public const CONTENT_MAX = 200000;

	/**
	 * Characters per token of the estimate shown before a click: the usual
	 * rule for English text (no provider publishes a tokenizer for these
	 * models).
	 */
	public const CHARS_PER_TOKEN = 4;

	/**
	 * Tokens of the state's keys and context besides the text, for the
	 * estimate.
	 */
	public const STATE_TOKENS = 40;

	/**
	 * Reasons the panel cannot suggest.
	 */
	public const OFF         = 'off';
	public const DEMO        = 'demo';
	public const NO_KEY      = 'no_key';
	public const PAUSED      = 'paused';
	public const KEY_REFUSED = 'key_refused';

	/**
	 * Builds the service.
	 *
	 * @param PostsSource         $source   Posts Source.
	 * @param SourceSettingsStore $sources  Source settings.
	 * @param Settings            $settings Provider, model, key, demo mode.
	 * @param Client              $client   Client.
	 * @param CircuitBreaker      $breaker  Breaker of the active model.
	 * @param SourceImages        $images   Images of an item.
	 * @param SuggestLimits       $limits   Limits and cache.
	 * @param Clock               $clock    Clock (latency).
	 */
	public function __construct(
		private PostsSource $source,
		private SourceSettingsStore $sources,
		private Settings $settings,
		private Client $client,
		private CircuitBreaker $breaker,
		private SourceImages $images,
		private SuggestLimits $limits,
		private Clock $clock,
	) {
	}

	/**
	 * The Posts Source.
	 */
	public function source(): PostsSource {
		return $this->source;
	}

	/**
	 * Settings of the Posts Source.
	 */
	public function settings(): SourceSettings {
		return $this->sources->get( $this->source );
	}

	/**
	 * Whether the panel belongs in the editor of this post type: the Source
	 * is on, files this type, and its "Suggest in the editor" setting is on.
	 *
	 * @param string $post_type Post type.
	 */
	public function offered_for( string $post_type ): bool {
		$settings = $this->settings();
		return $this->source->suggests_in_editor( $settings ) && $this->source->post_type( $settings ) === $post_type;
	}

	/**
	 * Why no suggestion can be asked now, null when it can: the Source or its
	 * setting is off, demo mode, no key, calls paused by the breaker (a
	 * refused key, or a failing provider).
	 */
	public function unavailable(): ?string {
		if ( ! $this->source->suggests_in_editor( $this->settings() ) ) {
			return self::OFF;
		}
		if ( $this->settings->demo() ) {
			return self::DEMO;
		}
		try {
			$this->settings->connection();
		} catch ( JevException ) {
			return self::NO_KEY;
		}
		if ( $this->breaker->is_key_refused() ) {
			return self::KEY_REFUSED;
		}
		return $this->breaker->is_open() ? self::PAUSED : null;
	}

	/**
	 * When the breaker lets calls through again (Unix time), null when closed.
	 */
	public function paused_until(): ?int {
		return $this->breaker->until();
	}

	/**
	 * The taxonomies whose terms this person may be offered: chosen in the
	 * Source, attached to the post type, shown in the block editor, and whose
	 * terms they can assign.
	 *
	 * @param SourceSettings|null $settings Settings (read when null).
	 * @return list<WP_Taxonomy>
	 */
	public function taxonomies( ?SourceSettings $settings = null ): array {
		$settings = $settings ?? $this->settings();
		$type     = $this->source->post_type( $settings );
		$kept     = array();
		foreach ( $settings->option_list( 'taxonomies' ) as $name ) {
			$taxonomy = get_taxonomy( $name );
			if ( $taxonomy instanceof WP_Taxonomy && $taxonomy->show_in_rest && is_object_in_taxonomy( $type, $name ) && current_user_can( $taxonomy->cap->assign_terms ) ) {
				$kept[] = $taxonomy;
			}
		}
		return $kept;
	}

	/**
	 * What a suggestion costs, for the estimate shown before a click: the
	 * panel adds the tokens of the text on screen (cut to the Source's text
	 * length) to `base_tokens`, and `image_tokens` when the featured image
	 * would go with it.
	 *
	 * @return array{base_tokens: int, chars_per_token: int, text_limit: int, nanos_per_token: float, image_tokens: int|null}
	 */
	public function estimate(): array {
		$settings  = $this->settings();
		$questions = $this->source->questions( $settings );
		$wire      = (string) wp_json_encode( $questions->to_wire() );
		$model     = $this->settings->model_profile();
		$images    = $this->sends_images( $settings );
		return array(
			'base_tokens'     => (int) ceil( strlen( $wire ) / self::CHARS_PER_TOKEN ) + self::STATE_TOKENS,
			'chars_per_token' => self::CHARS_PER_TOKEN,
			'text_limit'      => $settings->text_length( TermsSource::TEXT_MAX ),
			'nanos_per_token' => Settings::nanos_per_token(),
			'image_tokens'    => $images ? $model->images->tokens_for( SourceImages::side( $settings ) ) : null,
		);
	}

	/**
	 * Whether the featured image goes with a suggestion: the Source sends
	 * images and the active model reads them (lot 20.3).
	 *
	 * @param SourceSettings|null $settings Settings (read when null).
	 */
	public function sends_images( ?SourceSettings $settings = null ): bool {
		return SourceImages::enabled( $this->source, $settings ?? $this->settings() ) && $this->settings->model_profile()->images->sends();
	}

	/**
	 * Suggests terms for the content on screen.
	 *
	 * @param WP_Post                                                                                       $post  Post being edited (an auto-draft at first).
	 * @param array{title: string, excerpt: string, content: string, terms: list<int>, featured_media: int} $draft What the editor shows.
	 * @param int                                                                                           $user_id Person asking.
	 * @return array<string, mixed>|WP_Error
	 */
	public function suggest( WP_Post $post, array $draft, int $user_id ) {
		$reason = $this->unavailable();
		if ( null !== $reason ) {
			return $this->refusal( $reason );
		}

		$settings   = $this->settings();
		$taxonomies = $this->taxonomies( $settings );
		if ( array() === $taxonomies ) {
			return new WP_Error( 'sortcapy_no_taxonomy', __( 'You cannot assign the terms SortCapy chooses from.', 'sortcapy' ), array( 'status' => 403 ) );
		}
		if ( count( $settings->categories ) < 2 ) {
			return new WP_Error( 'sortcapy_no_terms', __( 'There is no term to choose from yet: add some in the taxonomies of the posts source.', 'sortcapy' ), array( 'status' => 409 ) );
		}

		$state = $this->source->editor_state( (int) $post->ID, $draft['title'], $draft['excerpt'], $draft['content'], $draft['terms'] );
		if ( '' === (string) ( $state['title'] ?? '' ) && '' === (string) ( $state['text'] ?? '' ) ) {
			return new WP_Error( 'sortcapy_empty_text', __( 'Write a title or a few sentences first.', 'sortcapy' ), array( 'status' => 400 ) );
		}

		$questions = $this->source->questions( $settings );
		$version   = RealtimeGate::prompt_version( $questions );
		$provider  = $this->settings->provider();
		$model     = $this->settings->model_profile();
		$item      = new Item( $state, 'editor:' . $post->ID, (int) $post->ID );
		$image     = $this->sends_images( $settings ) ? $this->featured( $draft['featured_media'] ) : null;
		if ( null !== $image ) {
			$item = $item->with_images( array( $image ) );
		}

		$key    = SuggestLimits::key( $user_id, array( $state, $version, $provider->value, $model->id, null === $image ? 0 : $image->attachment_id ) );
		$cached = $this->limits->cached( $key );
		if ( null !== $cached ) {
			return array_merge(
				$cached,
				array(
					'cached'     => true,
					'cost_nanos' => 0,
					'latency_ms' => 0,
				)
			);
		}

		$wait = $this->limits->wait( $user_id );
		if ( $wait > 0 ) {
			return new WP_Error(
				'sortcapy_rate_limited',
				sprintf(
					/* translators: %s: time to wait, such as "4 minutes". */
					__( 'You asked for many suggestions in a short time. Try again in %s.', 'sortcapy' ),
					human_time_diff( 0, $wait )
				),
				array(
					'status'      => 429,
					'retry_after' => $wait,
				)
			);
		}

		$prepared = null === $image ? array() : $this->images->prepare( $this->source, $item, $model )->images;
		$options  = array() === $prepared ? new RequestOptions( timeout: 10.0, budget: 20.0, max_retries: 1 ) : new RequestOptions( timeout: 15.0, budget: 30.0, max_retries: 1 );
		$start    = $this->clock->now();
		try {
			[ $result, $with_images ] = $this->client->system_one_with_images( $this->settings->connection(), $state, $questions, $options, $prepared );
		} catch ( JevException $error ) {
			return $this->failure( $error );
		} catch ( InvalidArgumentException ) {
			return new WP_Error( 'sortcapy_invalid_request', __( 'SortCapy could not build the request for this content.', 'sortcapy' ), array( 'status' => 400 ) );
		}
		$latency = (int) round( max( 0.0, $this->clock->now() - $start ) * 1000 );
		$cost    = DecisionRepository::nanos( $result->usage->cost, $result->usage->input_tokens, Settings::nanos_per_token() );
		$this->limits->record( $user_id, $cost );

		$answer = $this->answer( $result, $settings );
		$this->limits->remember( $key, $answer + array( 'images_sent' => $with_images ? count( $prepared ) : 0 ) );

		return array_merge(
			$answer,
			array(
				'images_sent'  => $with_images ? count( $prepared ) : 0,
				'cached'       => false,
				'input_tokens' => $result->usage->input_tokens,
				'cost_nanos'   => $cost,
				'latency_ms'   => $latency,
			)
		);
	}

	/**
	 * The terms of a result, most probable first, among those this person
	 * can assign.
	 *
	 * @param Result         $result   Model result.
	 * @param SourceSettings $settings Settings.
	 * @return array{suggestions: list<array<string, mixed>>, none: bool, provider: string, model: string}
	 */
	private function answer( Result $result, SourceSettings $settings ): array {
		$choice  = $this->source->choice( $result, $settings );
		$best    = $choice?->choice;
		$allowed = array();
		foreach ( $this->taxonomies( $settings ) as $taxonomy ) {
			$allowed[ $taxonomy->name ] = $taxonomy;
		}

		$answers = array();
		foreach ( array( Source::QUESTION, TermsSource::SUBQUESTION ) as $id ) {
			$answer = $result->answer( $id );
			if ( $answer instanceof ChoiceAnswer ) {
				$answers[] = $answer;
			}
		}

		$suggestions = array();
		foreach ( self::rank( $answers ) as $category => $probability ) {
			$term = null === $settings->category( (string) $category ) ? null : $this->source->term_of( (string) $category );
			if ( ! $term instanceof WP_Term || ! isset( $allowed[ $term->taxonomy ] ) ) {
				continue;
			}
			$taxonomy      = $allowed[ $term->taxonomy ];
			$suggestions[] = array(
				'term_id'        => $term->term_id,
				'taxonomy'       => $term->taxonomy,
				'taxonomy_label' => (string) $taxonomy->labels->singular_name,
				'rest_base'      => is_string( $taxonomy->rest_base ) && '' !== $taxonomy->rest_base ? $taxonomy->rest_base : $taxonomy->name,
				'name'           => $term->name,
				'path'           => $this->source->path_label( $term ),
				'probability'    => round( $probability, 4 ),
				'best'           => $category === $best,
			);
			if ( count( $suggestions ) >= self::MAX_SUGGESTIONS ) {
				break;
			}
		}

		return array(
			'suggestions' => $suggestions,
			'none'        => TermsSource::NONE === $best,
			'provider'    => $this->settings->provider()->value,
			'model'       => $result->model,
		);
	}

	/**
	 * Probabilities of every offered term, from every term question (one
	 * list, or parent then child), the most probable first: "none" and terms
	 * under MIN_PROBABILITY are left out. A term asked twice keeps its higher
	 * probability. An answer without probabilities (the WordPress AI
	 * connector) gives its choice with its confidence.
	 *
	 * @param ChoiceAnswer[] $answers Answers.
	 * @return array<string, float> Category => probability.
	 */
	public static function rank( array $answers ): array {
		$ranked = array();
		foreach ( $answers as $answer ) {
			$probabilities = array() === $answer->probabilities ? array( $answer->choice => $answer->confidence() ) : $answer->probabilities;
			foreach ( $probabilities as $category => $probability ) {
				$category = (string) $category;
				if ( TermsSource::NONE === $category || ! is_numeric( $probability ) ) {
					continue;
				}
				$probability = max( 0.0, min( 1.0, (float) $probability ) );
				if ( $probability >= self::MIN_PROBABILITY ) {
					$ranked[ $category ] = max( $ranked[ $category ] ?? 0.0, $probability );
				}
			}
		}
		arsort( $ranked );
		return $ranked;
	}

	/**
	 * The featured image chosen in the editor, if it is an image of the
	 * Media Library this person can see.
	 *
	 * @param int $attachment_id Attachment identifier (0 when none).
	 */
	private function featured( int $attachment_id ): ?ImageRef {
		if ( $attachment_id <= 0 || ! current_user_can( 'read_post', $attachment_id ) ) {
			return null;
		}
		return ImageRef::from_attachment( $attachment_id );
	}

	/**
	 * The error of a reason from unavailable().
	 *
	 * @param string $reason Reason.
	 */
	private function refusal( string $reason ): WP_Error {
		return match ( $reason ) {
			self::DEMO        => new WP_Error( 'sortcapy_demo_mode', __( 'SortCapy is in demo mode: add an API key in SortCapy > Settings to get suggestions.', 'sortcapy' ), array( 'status' => 409 ) ),
			self::NO_KEY      => new WP_Error( 'sortcapy_not_configured', __( 'No API key is set: add one in SortCapy > Settings to get suggestions.', 'sortcapy' ), array( 'status' => 409 ) ),
			self::KEY_REFUSED => new WP_Error(
				'sortcapy_key_refused',
				__( 'The provider refused the API key: SortCapy paused its requests. Check the key in SortCapy > Settings.', 'sortcapy' ),
				array(
					'status' => 503,
					'until'  => $this->breaker->until(),
				)
			),
			self::PAUSED      => new WP_Error(
				'sortcapy_circuit_open',
				__( 'SortCapy paused its requests for a few minutes because the provider was failing.', 'sortcapy' ),
				array(
					'status' => 503,
					'until'  => $this->breaker->until(),
				)
			),
			default           => new WP_Error( 'sortcapy_editor_off', __( 'Suggestions in the editor are turned off in SortCapy > Sources.', 'sortcapy' ), array( 'status' => 409 ) ),
		};//end match
	}

	/**
	 * The error of a failed call.
	 *
	 * @param JevException $error Error.
	 */
	private function failure( JevException $error ): WP_Error {
		$status = match ( true ) {
			ErrorKind::NotConfigured === $error->kind => 409,
			ErrorKind::CircuitOpen === $error->kind => 503,
			ErrorKind::RateLimited === $error->kind => 429,
			default => 502,
		};
		return new WP_Error(
			'sortcapy_' . $error->kind->value,
			$error->user_message(),
			array(
				'status' => $status,
				'until'  => $this->breaker->until(),
			)
		);
	}
}
