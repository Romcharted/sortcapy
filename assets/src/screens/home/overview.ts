/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { StatsReport } from '@/api/stats';

/** Categories counted as spam, as in src/Review/Stats.php. */
const SPAM_CATEGORIES = [ 'spam', 'bot' ];

/** What one integration sorted over the period. */
export interface IntegrationVolume {
	id: string;
	label: string;
	/** Items the model answered for: failed calls sort nothing. */
	sorted: number;
	/** Part of them in a spam category. */
	spam: number;
}

/**
 * What each integration sorted, the busiest first. An integration that
 * sorted nothing is left out.
 *
 * @param report Statistics.
 */
export function integrationVolumes( report: StatsReport ): IntegrationVolume[] {
	return report.sources
		.map( ( source ) => ( {
			id: source.id,
			label: source.label,
			sorted: source.decisions - source.errors,
			spam: ( report.by_category ?? [] )
				.filter(
					( row ) =>
						row.source === source.id &&
						SPAM_CATEGORIES.includes( row.category )
				)
				.reduce( ( sum, row ) => sum + row.decisions, 0 ),
		} ) )
		.filter( ( volume ) => volume.sorted > 0 )
		.sort( ( a, b ) => b.sorted - a.sorted );
}

/** One day of the chart. */
export interface DayVolume {
	date: string;
	sorted: number;
	/** Items per integration, in the order of the volumes given. */
	counts: number[];
}

/**
 * Items sorted each day, per integration.
 *
 * @param report  Statistics.
 * @param volumes Integrations to count, in order.
 */
export function dayVolumes(
	report: StatsReport,
	volumes: IntegrationVolume[]
): DayVolume[] {
	return report.by_day.map( ( day ) => {
		const counts = volumes.map(
			( { id } ) =>
				( day.sources[ id ] ?? 0 ) - ( day.failed?.[ id ] ?? 0 )
		);
		return {
			date: day.date,
			sorted: counts.reduce( ( sum, count ) => sum + count, 0 ),
			counts,
		};
	} );
}

/**
 * Names of the two parts of a bar: the busiest integration, then the rest.
 * A single integration needs no legend.
 *
 * @param volumes Integrations, the busiest first.
 */
export function chartSeries( volumes: IntegrationVolume[] ): string[] {
	const [ first, second ] = volumes;
	if ( ! first || ! second ) {
		return [];
	}
	return [
		first.label,
		volumes.length === 2 ? second.label : __( 'Others', 'sortcapy' ),
	];
}
