/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import { withQuery } from './review';

export interface VersionAccuracy {
	model: string;
	prompt_version: string;
	current: boolean;
	feedback: number;
	correct: number;
	accuracy: number | null;
}

export interface SourceStats {
	id: string;
	label: string;
	registered: boolean;
	decisions: number;
	errors: number;
	cost_nanos: number;
	feedback: number;
	correct: number;
	accuracy: number | null;
	current_prompt_version: string | null;
	versions: VersionAccuracy[];
}

export interface CalibrationBand {
	from: number;
	to: number;
	feedback: number;
	correct: number;
	accuracy: number | null;
	mean_confidence: number | null;
}

/** Response of GET /sortcapy/v1/stats (see src/Review/Stats.php). */
export interface StatsReport {
	has_key: boolean;
	period: { days: number; since: string; until: string };
	totals: {
		decisions: number;
		errors: number;
		error_rate: number | null;
		cost_nanos: number;
		feedback: number;
		correct: number;
		accuracy: number | null;
	};
	by_status: Array< { status: string; count: number } >;
	by_day: Array< {
		date: string;
		total: number;
		sources: Record< string, number >;
	} >;
	sources: SourceStats[];
	calibration: CalibrationBand[];
	latency: {
		p50: number | null;
		p95: number | null;
		samples: number;
		/** Read from the daily statistics' histograms (lot 15). */
		approximate?: boolean;
	};
	errors: Array< { code: string; count: number } >;
	queue: { size: number; oldest: string | null };
}

export function fetchStats( days: number ): Promise< StatsReport > {
	return apiFetch< StatsReport >( {
		path: withQuery( '/sortcapy/v1/stats', { days } ),
	} );
}
