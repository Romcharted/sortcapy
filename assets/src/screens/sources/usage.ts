/**
 * External dependencies
 */
import { useEffect, useState } from 'react';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { fetchStats, type StatsReport } from '@/api/stats';
import { formatNumber } from '@/lib/format';

/** Categories counted as spam (Stats::SPAM_CATEGORIES in PHP). */
const SPAM = [ 'spam', 'bot' ];

/** What one integration did over the last 30 days. */
export interface Usage {
	sorted: number;
	blocked: number;
}

export type UsageBySource = Record< string, Usage >;

export function usageFrom( stats: StatsReport ): UsageBySource {
	const usage: UsageBySource = {};
	for ( const source of stats.sources ) {
		usage[ source.id ] = { sorted: source.decisions, blocked: 0 };
	}
	for ( const volume of stats.by_category ?? [] ) {
		const entry = usage[ volume.source ];
		if ( entry && SPAM.includes( volume.category ) ) {
			entry.blocked += volume.auto;
		}
	}
	return usage;
}

/**
 * The numbers of the last 30 days, null until they are there. They are a
 * plus: when they cannot be loaded, the page says nothing about them.
 */
export function useUsage(): UsageBySource | null {
	const [ usage, setUsage ] = useState< UsageBySource | null >( null );
	useEffect( () => {
		let cancelled = false;
		fetchStats( 30 )
			.then( ( stats ) => {
				if ( ! cancelled ) {
					setUsage( usageFrom( stats ) );
				}
			} )
			.catch( () => undefined );
		return () => {
			cancelled = true;
		};
	}, [] );
	return usage;
}

export function usageText( usage: Usage | undefined ): string {
	if ( ! usage || usage.sorted === 0 ) {
		return __( 'Nothing sorted in 30 days', 'sortcapy' );
	}
	if ( usage.blocked === 0 ) {
		return sprintf(
			/* translators: %s: number of items. */
			__( '%s sorted in 30 days', 'sortcapy' ),
			formatNumber( usage.sorted )
		);
	}
	return sprintf(
		/* translators: 1: number of items sorted, 2: number of them blocked as spam. */
		__( '%1$s sorted, %2$s blocked in 30 days', 'sortcapy' ),
		formatNumber( usage.sorted ),
		formatNumber( usage.blocked )
	);
}
