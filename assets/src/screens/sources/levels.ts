/**
 * Internal dependencies
 */
import type { SourceValues } from '@/api/sources';

/** Two thresholds, in whole percent. */
export interface Thresholds {
	/** Below: a person decides. */
	floor: number;
	/** From here: SortCapy acts on its own. */
	auto: number;
}

export type Level = 'careful' | 'balanced' | 'autonomous';

export const LEVELS: readonly Level[] = [ 'careful', 'balanced', 'autonomous' ];

export function toPercent( value: number ): number {
	return Math.round( value * 100 );
}

/**
 * The thresholds of each level. Balanced is what the integration starts with.
 *
 * @param defaults Default settings of the integration.
 */
export function levelThresholds(
	defaults: Pick< SourceValues, 'auto_threshold' | 'review_floor' >
): Record< Level, Thresholds > {
	return {
		careful: { floor: 70, auto: 95 },
		balanced: {
			floor: toPercent( defaults.review_floor ),
			auto: toPercent( defaults.auto_threshold ),
		},
		autonomous: { floor: 50, auto: 75 },
	};
}

/**
 * The level two thresholds stand for; '' for values of the owner's own.
 *
 * @param thresholds Current thresholds.
 * @param levels     Thresholds of each level.
 */
export function levelOf(
	thresholds: Thresholds,
	levels: Record< Level, Thresholds >
): Level | '' {
	return (
		LEVELS.find(
			( level ) =>
				levels[ level ].floor === thresholds.floor &&
				levels[ level ].auto === thresholds.auto
		) ?? ''
	);
}
