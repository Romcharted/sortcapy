<?php
/**
 * The shadow model: a second opinion, in the background, that decides nothing.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Pipeline;

use InvalidArgumentException;
use SortCapy\Db\DecisionRepository;
use SortCapy\Db\ShadowRepository;
use SortCapy\Jev\CircuitBreaker;
use SortCapy\Jev\Client;
use SortCapy\Jev\Clock;
use SortCapy\Jev\ErrorKind;
use SortCapy\Jev\JevException;
use SortCapy\Jev\ProviderProfiles;
use SortCapy\Jev\RequestOptions;
use SortCapy\Plugin;
use SortCapy\Settings\Settings;
use SortCapy\Sources\Images\SourceImages;
use SortCapy\Sources\Registry;
use SortCapy\Sources\SourceSettingsStore;

/**
 * Lot 20.2. Right after the active model's answer is stored, a sample of the
 * items (the real traffic: real time, recheck and custom Sources; never the
 * bulk jobs) is queued for the shadow model. In the background, the item is
 * read again from the site (`Source::load()`: no text ever waits in the
 * queue), asked the same questions, and the answer is stored in the shadow
 * table. Nothing is applied: no status, no review, no meta, no e-mail, no
 * webhook, no daily statistics.
 *
 * The shadow calls have their own circuit breaker (BREAKER_OPTION): a refused
 * shadow key never pauses the active model, and a successful shadow call
 * never closes the active model's breaker.
 */
final class Shadow {

	/**
	 * Action Scheduler hook; its only argument is the decision identifier.
	 */
	public const HOOK = 'sortcapy_shadow';

	/**
	 * Option of the shadow model's circuit breaker.
	 */
	public const BREAKER_OPTION = 'sortcapy_shadow_down_until';

	/**
	 * Below the active model's background work (Scheduler: 5).
	 */
	private const PRIORITY = 10;

	/**
	 * Why an item has no shadow answer (besides the provider's error codes).
	 */
	public const SKIP_CAP      = 'cap_reached';
	public const SKIP_GONE     = 'gone';
	public const SKIP_CHANGED  = 'changed';
	public const SKIP_PROMPT   = 'prompt_changed';
	public const SKIP_TOO_LONG = 'too_long';
	public const SKIP_PAUSED   = 'paused';
	public const SKIP_SAME     = 'same_model';
	public const SKIP_NO_KEY   = 'no_key';
	public const SKIP_INVALID  = 'invalid_request';

	/**
	 * State of the setting, as Settings and the Quality screen show it.
	 */
	public const STATE_OFF    = 'off';
	public const STATE_ACTIVE = 'active';

	/**
	 * The shadow model's breaker.
	 *
	 * @var CircuitBreaker
	 */
	private CircuitBreaker $breaker;

	/**
	 * Builds the service.
	 *
	 * @param Settings            $settings  Settings.
	 * @param ProviderProfiles    $profiles  Providers and models.
	 * @param Registry            $registry  Sources.
	 * @param SourceSettingsStore $sources   Source settings.
	 * @param DecisionRepository  $decisions Decisions table.
	 * @param ShadowRepository    $rows      Shadow table.
	 * @param Client              $client    Model client.
	 * @param DecisionPolicy      $policy    Category and confidence of an answer.
	 * @param ShadowBudget        $budget    Monthly spending.
	 * @param Clock               $clock     Time source.
	 * @param SourceImages        $images    Images of an item (lot 20.3).
	 */
	public function __construct(
		private Settings $settings,
		private ProviderProfiles $profiles,
		private Registry $registry,
		private SourceSettingsStore $sources,
		private DecisionRepository $decisions,
		private ShadowRepository $rows,
		private Client $client,
		private DecisionPolicy $policy,
		private ShadowBudget $budget,
		private Clock $clock,
		private SourceImages $images,
	) {
		$this->breaker = new CircuitBreaker( $clock, self::BREAKER_OPTION );
	}

	/**
	 * The shadow model's circuit breaker.
	 */
	public function breaker(): CircuitBreaker {
		return $this->breaker;
	}

	/**
	 * Queues a stored decision for the shadow model if it is in the sample.
	 * Only answered decisions about an object that can be read again: an
	 * error or declined content has no category to compare, and a row about
	 * object 0 (a form that keeps no entry, Source API 1.4) has nothing to
	 * read back.
	 *
	 * @param int      $decision_id Stored decision.
	 * @param Decision $decision    The active model's decision.
	 * @param int      $object_id   Object the decision is about.
	 */
	public function offer( int $decision_id, Decision $decision, int $object_id ): bool {
		$shadow = $this->settings->shadow();
		if ( ! $shadow->enabled || $decision_id <= 0 || $object_id <= 0 || null === $decision->label || $decision->is_deferred() || null !== $decision->error_code ) {
			return false;
		}
		if ( wp_rand( 1, 100 ) > $shadow->sample_rate ) {
			return false;
		}
		if ( $this->budget->reached( $shadow->cap_nanos() ) ) {
			// Nothing to queue until next month; the Quality screen says so.
			return false;
		}

		$args = array( $decision_id );
		if ( Scheduler::action_scheduler_ready() ) {
			return as_enqueue_async_action( self::HOOK, $args, Plugin::ACTION_GROUP, false, self::PRIORITY ) > 0;
		}
		return true === wp_schedule_single_event( time(), self::HOOK, $args );
	}

	/**
	 * Asks the shadow model about one decision's item and stores its answer,
	 * or why there is none.
	 *
	 * @param mixed $decision_id Decision identifier (from the queue).
	 */
	public function run( mixed $decision_id ): void {
		$shadow = $this->settings->shadow();
		$row    = is_numeric( $decision_id ) ? $this->decisions->find( (int) $decision_id ) : null;
		if ( ! $shadow->enabled || null === $shadow->provider || null === $shadow->model || null === $row ) {
			// Turned off since, or the decision was purged or erased.
			return;
		}

		$base = array(
			'decision_id'     => (int) $row['id'],
			'source'          => (string) $row['source'],
			'object_type'     => (string) $row['object_type'],
			'object_id'       => (int) $row['object_id'],
			'provider'        => $shadow->provider->value,
			'requested_model' => $shadow->model,
			'model'           => $shadow->model,
			'prompt_version'  => (string) $row['prompt_version'],
			'label'           => null,
			'confidence'      => null,
			'would_status'    => null,
			'answers'         => null,
			'input_tokens'    => 0,
			'output_tokens'   => 0,
			'cost_nanos'      => 0,
			'latency_ms'      => null,
			'error_code'      => null,
			'images_sent'     => 0,
		);
		$skip = function ( string $code ) use ( $base ): void {
			$this->rows->insert( array( 'error_code' => $code ) + $base );
		};

		if ( $this->settings->is_active( $shadow->provider, $shadow->model ) ) {
			$skip( self::SKIP_SAME );
			return;
		}
		if ( $this->budget->reached( $shadow->cap_nanos() ) ) {
			$skip( self::SKIP_CAP );
			return;
		}
		if ( $this->breaker->is_open() ) {
			$skip( self::SKIP_PAUSED );
			return;
		}
		try {
			$connection = $this->settings->shadow_connection();
		} catch ( JevException $error ) {
			$skip( ErrorKind::NotConfigured === $error->kind ? self::SKIP_NO_KEY : $error->kind->value );
			return;
		}

		$source = $this->registry->get( (string) $row['source'] );
		$item   = null !== $source && $this->registry->is_available( $source ) ? $source->load( (int) $row['object_id'] ) : null;
		if ( null === $source || null === $item ) {
			$skip( self::SKIP_GONE );
			return;
		}
		if ( is_string( $row['object_hash'] ) && '' !== $row['object_hash'] && ! hash_equals( $row['object_hash'], $item->hash() ) ) {
			// Edited since: the two models would not read the same thing.
			$skip( self::SKIP_CHANGED );
			return;
		}
		$settings  = $this->sources->get( $source );
		$questions = $source->questions( $settings );
		$version   = RealtimeGate::prompt_version( $questions );
		if ( $version !== $row['prompt_version'] ) {
			$skip( self::SKIP_PROMPT );
			return;
		}
		$model = $connection->model_profile;
		if ( self::text_length( $item->state ) > $model->text_limit ) {
			$skip( self::SKIP_TOO_LONG );
			return;
		}

		// The same rule as the active model: images only to a model that reads
		// them, else the text alone (lot 20.3).
		$item    = $this->images->attach( $source, $item );
		$images  = $this->images->prepare( $source, $item, $model );
		$sent    = $images->count();
		$options = new RequestOptions( timeout: 10.0, budget: 30.0, max_retries: 2, breaker: $this->breaker );

		$start = $this->clock->now();
		try {
			list( $result, $kept ) = $this->client->system_one_with_images( $connection, $item->state, $questions, $options, $images->images );
			$sent                  = $kept ? $sent : 0;
		} catch ( JevException $error ) {
			$this->rows->insert(
				array(
					'error_code' => $error->kind->value,
					'latency_ms' => $this->elapsed( $start ),
				) + $base
			);
			return;
		} catch ( InvalidArgumentException ) {
			$skip( self::SKIP_INVALID );
			return;
		}//end try

		$latency  = $this->elapsed( $start );
		$decision = $this->policy->decide( $result, $settings, $version, $shadow->provider->value, $latency, Decision::CONTEXT_SHADOW, $source );
		$answers  = array();
		foreach ( $result->answers as $id => $answer ) {
			$answers[ $id ] = $answer->to_array();
		}
		$encoded = wp_json_encode( $answers, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$cost    = self::cost( $result->usage->cost, $result->usage->input_tokens, $result->usage->output_tokens, $this->settings->price( $shadow->provider, $shadow->model ), $model->output_price );

		$this->rows->insert(
			array(
				'model'         => $result->model,
				'label'         => $decision->label,
				'confidence'    => $decision->confidence,
				'would_status'  => null === $decision->label ? null : $decision->status,
				'answers'       => false === $encoded ? null : $encoded,
				'input_tokens'  => $result->usage->input_tokens,
				'output_tokens' => $result->usage->output_tokens,
				'cost_nanos'    => $cost,
				'latency_ms'    => $latency,
				'images_sent'   => $sent,
			) + $base
		);
		$this->budget->add( $cost );
	}

	/**
	 * State of the setting: off, same_model (the active model was changed to
	 * it), no_key, cap_reached, paused (its breaker is open) or active.
	 */
	public function state(): string {
		$shadow = $this->settings->shadow();
		if ( ! $shadow->enabled || null === $shadow->provider || null === $shadow->model ) {
			return self::STATE_OFF;
		}
		if ( $this->settings->is_active( $shadow->provider, $shadow->model ) ) {
			return self::SKIP_SAME;
		}
		if ( ! $this->settings->shadow_has_key() ) {
			return self::SKIP_NO_KEY;
		}
		if ( $this->budget->reached( $shadow->cap_nanos() ) ) {
			return self::SKIP_CAP;
		}
		return $this->breaker->is_open() ? self::SKIP_PAUSED : self::STATE_ACTIVE;
	}

	/**
	 * The setting with its state, spending, estimate and prices, for the
	 * REST API and WP-CLI.
	 *
	 * @return array<string, mixed>
	 */
	public function describe(): array {
		$shadow   = $this->settings->shadow();
		$provider = $shadow->provider;
		$profile  = null === $provider ? null : $this->profiles->get( $provider );
		$model    = null !== $profile && null !== $shadow->model && $profile->supports_model( $shadow->model ) ? $profile->model( $shadow->model ) : null;
		$price    = null === $provider || null === $model ? null : $this->settings->price( $provider, $model->id );

		return $shadow->to_array() + array(
			'provider_label' => $profile?->label,
			'model_label'    => $model?->label,
			'price'          => $price,
			'output_price'   => $model?->output_price,
			'text_limit'     => $model?->text_limit,
			'state'          => $this->state(),
			'has_key'        => $this->settings->shadow_has_key(),
			'month'          => $this->budget->month(),
			'spent_nanos'    => $this->budget->spent(),
			'cap_nanos'      => $shadow->cap_nanos(),
			'estimate_nanos' => null === $price ? null : $this->estimate( $shadow->sample_rate, $price ),
			'breaker'        => $this->breaker->describe(),
		);
	}

	/**
	 * What the shadow model would spend in 30 days at this share: the items
	 * it would have seen in the last 30 days, times their mean input tokens,
	 * times its price.
	 *
	 * @param int   $sample_rate Share of the traffic, in percent.
	 * @param float $price       USD per million input tokens.
	 */
	public function estimate( int $sample_rate, float $price ): int {
		$since   = gmdate( 'Y-m-d H:i:s', (int) $this->clock->now() - 30 * DAY_IN_SECONDS );
		$traffic = $this->rows->traffic( $since );
		return (int) round( $traffic['decisions'] * $sample_rate / 100 * $traffic['input_tokens'] * $price * 1000 );
	}

	/**
	 * Cost of a call in nanodollars: the provider's figure when it gives
	 * one, otherwise the tokens at the model's prices (USD per million).
	 *
	 * @param float|null $cost          Cost in USD, if known.
	 * @param int        $input_tokens  Input tokens.
	 * @param int        $output_tokens Output tokens.
	 * @param float      $input_price   Input price.
	 * @param float      $output_price  Output price.
	 */
	public static function cost( ?float $cost, int $input_tokens, int $output_tokens, float $input_price, float $output_price ): int {
		if ( null !== $cost && $cost >= 0 ) {
			return (int) round( $cost * 1e9 );
		}
		return (int) round( $input_tokens * $input_price * 1000 + $output_tokens * $output_price * 1000 );
	}

	/**
	 * Characters of text in a state (every string in it).
	 *
	 * @param array<mixed> $state State.
	 */
	public static function text_length( array $state ): int {
		$length = 0;
		array_walk_recursive(
			$state,
			static function ( $value ) use ( &$length ): void {
				if ( is_string( $value ) ) {
					$length += mb_strlen( $value );
				}
			}
		);
		return $length;
	}

	/**
	 * Milliseconds since a start.
	 *
	 * @param float $start Start time.
	 */
	private function elapsed( float $start ): int {
		return (int) round( max( 0.0, $this->clock->now() - $start ) * 1000 );
	}
}
