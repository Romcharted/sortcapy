<?php
/**
 * The active model and the shadow model, on the same items.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Stats;

use SortCapy\Db\ShadowRepository;
use SortCapy\Jev\ProviderId;
use SortCapy\Jev\ProviderProfiles;
use SortCapy\Pipeline\Decision;
use SortCapy\Pipeline\Shadow;
use SortCapy\Settings\Settings;

/**
 * Lot 20.2. Compares, for each shadow model that answered over a period,
 * what it said with what the active model said about the same items:
 *
 * - agreement: the share of items both put in the same category, and the
 *   most frequent disagreements;
 * - accuracy on the items a person checked (their latest word, as in the
 *   calibration): below MIN_CHECKED items, the figure is shown as a hint;
 * - calibration: per confidence band, how many checked answers were right;
 * - the share each would have acted on automatically with the thresholds
 *   of today (set for the active model);
 * - latency (p50, p95; the shadow model answers in the background, with a
 *   longer timeout) and cost per 1,000 items, with what switching would
 *   cost in 30 days;
 * - the items skipped, by reason, and the shadow model's errors.
 *
 * The rows are read page by page and folded as they come: memory stays flat
 * whatever the traffic.
 */
final class ShadowComparison {

	public const DEFAULT_DAYS = 30;

	public const MAX_DAYS = 365;

	/**
	 * Checked items below which accuracy is only a hint (as the calibration).
	 */
	public const MIN_CHECKED = 30;

	/**
	 * Rows read per query.
	 */
	private const PAGE = 2000;

	/**
	 * Lower bounds of the confidence bands; the first one starts at 0.
	 */
	public const BANDS = array( 0.0, 0.6, 0.7, 0.8, 0.9 );

	/**
	 * Most frequent disagreements returned.
	 */
	private const DISAGREEMENTS = 5;

	/**
	 * Builds the service.
	 *
	 * @param ShadowRepository $rows     Shadow table.
	 * @param Shadow           $shadow   The shadow model and its setting.
	 * @param Settings         $settings Settings.
	 * @param ProviderProfiles $profiles Providers and models.
	 */
	public function __construct(
		private ShadowRepository $rows,
		private Shadow $shadow,
		private Settings $settings,
		private ProviderProfiles $profiles,
	) {
	}

	/**
	 * The comparison over the last $days days, for one Source or all.
	 *
	 * @param string|null $source Source identifier, null for all.
	 * @param int         $days   Period.
	 * @param int         $now    Unix time.
	 * @return array<string, mixed>
	 */
	public function report( ?string $source, int $days, int $now ): array {
		$days  = max( 1, min( self::MAX_DAYS, $days ) );
		$since = gmdate( 'Y-m-d H:i:s', $now - $days * DAY_IN_SECONDS );

		$groups = array();
		$after  = 0;
		do {
			$page = $this->rows->pairs( $since, $source, $after, self::PAGE );
			foreach ( $page as $pair ) {
				$key            = $pair['provider'] . "\n" . $pair['requested_model'];
				$groups[ $key ] = self::fold( $groups[ $key ] ?? self::empty_group( $pair ), $pair );
				$after          = $pair['id'];
			}
			$full = count( $page ) === self::PAGE;
		} while ( $full );

		$traffic  = $this->rows->traffic( gmdate( 'Y-m-d H:i:s', $now - 30 * DAY_IN_SECONDS ) );
		$setting  = $this->settings->shadow();
		$current  = null === $setting->provider || null === $setting->model ? null : $setting->provider->value . "\n" . $setting->model;
		$compared = array();
		foreach ( $groups as $key => $group ) {
			$compared[] = $this->present( $group, $key === $current, $traffic['decisions'] );
		}
		usort(
			$compared,
			static fn ( array $a, array $b ): int => array( $b['current'], $b['last_seen'] ) <=> array( $a['current'], $a['last_seen'] )
		);

		return array(
			'source'          => $source,
			'days'            => $days,
			'since'           => gmdate( 'c', $now - $days * DAY_IN_SECONDS ),
			'month_decisions' => $traffic['decisions'],
			'min_checked'     => self::MIN_CHECKED,
			'shadow'          => $this->shadow->describe(),
			'active'          => array(
				'provider'       => $this->settings->provider()->value,
				'provider_label' => $this->settings->connection_profile()->label,
				'model'          => $this->settings->model( $this->settings->provider() ),
				'model_label'    => $this->settings->model_profile()->label,
				'price'          => $this->settings->price(),
			),
			'comparisons'     => $compared,
		);
	}

	/**
	 * Index of the confidence band of a value.
	 *
	 * @param float $confidence Confidence.
	 */
	public static function band( float $confidence ): int {
		$index = 0;
		foreach ( self::BANDS as $i => $lower ) {
			if ( $confidence >= $lower ) {
				$index = $i;
			}
		}
		return $index;
	}

	/**
	 * Index of the latency bucket of a value (LatencyHistogram).
	 *
	 * @param int $latency_ms Latency.
	 */
	public static function bucket( int $latency_ms ): int {
		foreach ( LatencyHistogram::BOUNDS as $i => $upper ) {
			if ( $latency_ms < $upper ) {
				return $i;
			}
		}
		return count( LatencyHistogram::BOUNDS );
	}

	/**
	 * A group with nothing counted yet.
	 *
	 * @param array<string, mixed> $pair First row of the group.
	 * @return array<string, mixed>
	 */
	private static function empty_group( array $pair ): array {
		$zeros = array_fill( 0, LatencyHistogram::size(), 0 );
		$bands = array();
		foreach ( array_keys( self::BANDS ) as $i ) {
			$bands[ $i ] = array(
				'active' => array(
					'answers' => 0,
					'correct' => 0,
				),
				'shadow' => array(
					'answers' => 0,
					'correct' => 0,
				),
			);
		}
		return array(
			'provider'        => $pair['provider'],
			'requested_model' => $pair['requested_model'],
			'first_seen'      => $pair['created_at'],
			'last_seen'       => $pair['created_at'],
			'models'          => array(),
			'active_models'   => array(),
			'rows'            => 0,
			'answered'        => 0,
			'pairs'           => 0,
			'agree'           => 0,
			'mixed_inputs'    => 0,
			'same_inputs'     => 0,
			'agree_same'      => 0,
			'disagreements'   => array(),
			'checked'         => 0,
			'correct'         => array(
				'active' => 0,
				'shadow' => 0,
			),
			'bands'           => $bands,
			'auto'            => array(
				'active' => 0,
				'shadow' => 0,
			),
			'confidence'      => array(
				'active' => 0.0,
				'shadow' => 0.0,
			),
			'latency'         => array(
				'active' => $zeros,
				'shadow' => $zeros,
			),
			'cost'            => array(
				'active' => 0,
				'shadow' => 0,
			),
			'skipped'         => array(),
		);
	}

	/**
	 * Adds one row to a group.
	 *
	 * @param array<string, mixed> $group Group.
	 * @param array<string, mixed> $pair  Row (ShadowRepository::pairs()).
	 * @return array<string, mixed>
	 */
	public static function fold( array $group, array $pair ): array {
		++$group['rows'];
		$group['last_seen']       = max( $group['last_seen'], $pair['created_at'] );
		$group['first_seen']      = min( $group['first_seen'], $pair['created_at'] );
		$group['cost']['shadow'] += $pair['cost_nanos'];

		if ( null !== $pair['error_code'] || null === $pair['label'] ) {
			$code                      = $pair['error_code'] ?? 'no_category';
			$group['skipped'][ $code ] = ( $group['skipped'][ $code ] ?? 0 ) + 1;
			return $group;
		}

		++$group['answered'];
		$group['models'][ $pair['model'] ]               = true;
		$group['active_models'][ $pair['active_model'] ] = true;
		if ( null !== $pair['latency_ms'] ) {
			++$group['latency']['shadow'][ self::bucket( $pair['latency_ms'] ) ];
		}
		if ( null === $pair['active_label'] ) {
			return $group;
		}

		++$group['pairs'];
		$group['cost']['active'] += $pair['active_cost_nanos'];
		if ( null !== $pair['active_latency_ms'] ) {
			++$group['latency']['active'][ self::bucket( $pair['active_latency_ms'] ) ];
		}
		$group['confidence']['active'] += (float) $pair['active_confidence'];
		$group['confidence']['shadow'] += (float) $pair['confidence'];
		if ( Decision::AUTO === $pair['active_status'] ) {
			++$group['auto']['active'];
		}
		if ( Decision::AUTO === $pair['would_status'] ) {
			++$group['auto']['shadow'];
		}
		// One model read the images and the other did not (lot 20.3): their
		// agreement is also given on the pairs that read the same thing.
		$same = ( $pair['images_sent'] ?? 0 ) === ( $pair['active_images_sent'] ?? 0 );
		if ( $same ) {
			++$group['same_inputs'];
		} else {
			++$group['mixed_inputs'];
		}
		if ( $pair['active_label'] === $pair['label'] ) {
			++$group['agree'];
			if ( $same ) {
				++$group['agree_same'];
			}
		} else {
			$key                            = $pair['active_label'] . "\n" . $pair['label'];
			$group['disagreements'][ $key ] = ( $group['disagreements'][ $key ] ?? 0 ) + 1;
		}

		if ( null !== $pair['human'] ) {
			++$group['checked'];
			foreach ( array(
				'active' => array( $pair['active_label'], $pair['active_confidence'] ),
				'shadow' => array( $pair['label'], $pair['confidence'] ),
			) as $side => list( $label, $confidence ) ) {
				$right = $label === $pair['human'];
				if ( $right ) {
					++$group['correct'][ $side ];
				}
				$band = self::band( (float) $confidence );
				++$group['bands'][ $band ][ $side ]['answers'];
				if ( $right ) {
					++$group['bands'][ $band ][ $side ]['correct'];
				}
			}
		}
		return $group;
	}

	/**
	 * The figures of a group, as the Quality screen shows them.
	 *
	 * @param array<string, mixed> $group           Group.
	 * @param bool                 $current         Whether it is the shadow model set now.
	 * @param int                  $month_decisions Items a shadow model would see in 30 days at 100 %.
	 * @return array<string, mixed>
	 */
	private function present( array $group, bool $current, int $month_decisions ): array {
		$provider = ProviderId::tryFrom( (string) $group['provider'] );
		$profile  = null === $provider ? null : $this->profiles->get( $provider );
		$model    = null !== $profile && $profile->supports_model( (string) $group['requested_model'] ) ? $profile->model( (string) $group['requested_model'] ) : null;
		$pairs    = (int) $group['pairs'];
		$checked  = (int) $group['checked'];
		$answered = (int) $group['answered'];

		arsort( $group['disagreements'] );
		$disagreements = array();
		foreach ( array_slice( $group['disagreements'], 0, self::DISAGREEMENTS, true ) as $key => $count ) {
			list( $active, $shadow ) = explode( "\n", (string) $key, 2 );
			$disagreements[]         = array(
				'active' => $active,
				'shadow' => $shadow,
				'count'  => $count,
			);
		}

		$calibration = array();
		foreach ( self::BANDS as $i => $lower ) {
			$calibration[] = array(
				'from'   => $lower,
				'to'     => self::BANDS[ $i + 1 ] ?? 1.0,
				'active' => $group['bands'][ $i ]['active'],
				'shadow' => $group['bands'][ $i ]['shadow'],
			);
		}

		$share       = static fn ( int $part, int $total ): ?float => $total > 0 ? round( $part / $total, 4 ) : null;
		$per_1000    = static fn ( int $nanos, int $count ): ?int => $count > 0 ? (int) round( $nanos / $count * 1000 ) : null;
		$shadow_unit = $answered > 0 ? $group['cost']['shadow'] / $answered : null;

		return array(
			'provider'        => $group['provider'],
			'provider_label'  => null === $profile ? $group['provider'] : $profile->label,
			'model'           => $group['requested_model'],
			'model_label'     => null === $model ? $group['requested_model'] : $model->label,
			'price'           => null === $provider || null === $model ? null : $this->settings->price( $provider, $model->id ),
			'models'          => array_keys( $group['models'] ),
			'active_models'   => array_keys( $group['active_models'] ),
			'current'         => $current,
			'first_seen'      => $group['first_seen'],
			'last_seen'       => $group['last_seen'],
			'rows'            => $group['rows'],
			'answered'        => $answered,
			'pairs'           => $pairs,
			'agreement'       => $share( (int) $group['agree'], $pairs ),
			'mixed_inputs'    => (int) $group['mixed_inputs'],
			'agreement_same'  => $share( (int) $group['agree_same'], (int) $group['same_inputs'] ),
			'disagreements'   => $disagreements,
			'checked'         => $checked,
			'enough_checked'  => $checked >= self::MIN_CHECKED,
			'accuracy'        => array(
				'active' => $share( (int) $group['correct']['active'], $checked ),
				'shadow' => $share( (int) $group['correct']['shadow'], $checked ),
			),
			'calibration'     => $calibration,
			'auto_share'      => array(
				'active' => $share( (int) $group['auto']['active'], $pairs ),
				'shadow' => $share( (int) $group['auto']['shadow'], $pairs ),
			),
			'mean_confidence' => array(
				'active' => $pairs > 0 ? round( $group['confidence']['active'] / $pairs, 4 ) : null,
				'shadow' => $pairs > 0 ? round( $group['confidence']['shadow'] / $pairs, 4 ) : null,
			),
			'latency'         => array(
				'active' => array(
					'p50' => LatencyHistogram::percentile( $group['latency']['active'], 0.5 ),
					'p95' => LatencyHistogram::percentile( $group['latency']['active'], 0.95 ),
				),
				'shadow' => array(
					'p50' => LatencyHistogram::percentile( $group['latency']['shadow'], 0.5 ),
					'p95' => LatencyHistogram::percentile( $group['latency']['shadow'], 0.95 ),
				),
			),
			'cost'            => array(
				'active_nanos'    => $group['cost']['active'],
				'shadow_nanos'    => $group['cost']['shadow'],
				'active_per_1000' => $per_1000( (int) $group['cost']['active'], $pairs ),
				'shadow_per_1000' => $per_1000( (int) $group['cost']['shadow'], $answered ),
				'switch_month'    => null === $shadow_unit ? null : (int) round( $shadow_unit * $month_decisions ),
			),
			'skipped'         => $group['skipped'],
		);
	}
}
