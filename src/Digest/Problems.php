<?php
/**
 * What needs the owner's attention, for the weekly summary.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Digest;

use SortCapy\Admin\SiteHealth;
use SortCapy\Pipeline\Shadow;

/**
 * The problems the summary lists: the Site Health tests of SortCapy that
 * are not "good" (key, provider, background queue), a high error rate over
 * the week and a shadow model stopped by its cap. Same wording as Site
 * Health, so the owner reads one diagnosis everywhere.
 *
 * @phpstan-import-type Figures from WeeklyFigures
 */
final class Problems {

	/**
	 * Share of failed decisions from which the week is flagged.
	 */
	public const ERROR_RATE = 0.05;

	/**
	 * Fewest decisions for the error rate to mean something.
	 */
	public const MIN_DECISIONS = 20;

	/**
	 * Builds the service.
	 *
	 * @param SiteHealth $health Site Health tests.
	 * @param Shadow     $shadow Shadow model.
	 */
	public function __construct( private SiteHealth $health, private Shadow $shadow ) {
	}

	/**
	 * The problems, most serious first, as plain translated text.
	 *
	 * @param array<string, mixed> $figures Figures of the week.
	 * @phpstan-param Figures $figures
	 * @return list<array{severity: 'critical'|'recommended', text: string}>
	 */
	public function detect( array $figures ): array {
		$found = array();
		foreach ( array( $this->health->key_test(), $this->health->provider_test(), $this->health->queue_test() ) as $test ) {
			$status = (string) ( $test['status'] ?? 'good' );
			if ( 'good' !== $status ) {
				$found[] = array(
					'severity' => 'critical' === $status ? 'critical' : 'recommended',
					'text'     => (string) ( $test['label'] ?? '' ),
				);
			}
		}

		$decisions = $figures['decisions'];
		$errors    = $figures['errors'];
		if ( $decisions >= self::MIN_DECISIONS && $errors / $decisions >= self::ERROR_RATE ) {
			$found[] = array(
				'severity' => 'recommended',
				'text'     => sprintf(
					/* translators: 1: number of failed decisions, 2: number of decisions, 3: percentage. */
					_n( '%1$s of the %2$s decisions of the week failed (%3$s): the items were kept for a person or tried again.', '%1$s of the %2$s decisions of the week failed (%3$s): the items were kept for a person or tried again.', $errors, 'sortcapy' ),
					number_format_i18n( $errors ),
					number_format_i18n( $decisions ),
					number_format_i18n( 100 * $errors / $decisions ) . '%'
				),
			);
		}

		if ( Shadow::SKIP_CAP === $this->shadow->state() ) {
			$found[] = array(
				'severity' => 'recommended',
				'text'     => __( 'The shadow model reached its monthly cap: it stops comparing until next month.', 'sortcapy' ),
			);
		}

		usort( $found, static fn ( array $a, array $b ): int => ( 'critical' === $b['severity'] ) <=> ( 'critical' === $a['severity'] ) );
		return $found;
	}
}
