/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import { withQuery } from './review';
import type { ShadowInfo } from './settings';

/** Thresholds of a Source (see src/Stats/Calibration.php). */
export interface Thresholds {
	auto_threshold: number;
	review_floor: number;
	/** Category identifier => its own automatic threshold. */
	category_thresholds: Record< string, number >;
}

/** A suggested threshold (see src/Stats/ThresholdAdvisor.php). */
export interface Suggestion {
	threshold: number | null;
	/** Checked answers the suggestion rests on. */
	basis: number;
	correct: number;
	precision: number | null;
	reason: 'not_enough' | 'not_precise' | null;
	/** Checked answers still needed when there are not enough. */
	missing: number;
}

export interface Band {
	from: number;
	to: number;
	feedback: number;
	correct: number;
	accuracy: number | null;
	mean_confidence: number | null;
}

export interface CategoryCalibration {
	id: string;
	label: string;
	feedback: number;
	correct: number;
	accuracy: number | null;
	/** Automatic threshold that applies to the category today. */
	threshold: number;
	/** Whether the category has a threshold of its own. */
	own: boolean;
	bands: Band[];
	suggestion: Suggestion;
}

export interface CalibrationReport {
	source: string;
	label: string;
	days: number;
	since: string;
	rules: {
		target_auto: number;
		target_review: number;
		min_feedback: number;
		step: number;
		big_drop: number;
	};
	feedback: number;
	correct: number;
	accuracy: number | null;
	bands: Band[];
	current: Thresholds;
	suggestion: { auto_threshold: Suggestion; review_floor: Suggestion };
	categories: CategoryCalibration[];
	proposed: Thresholds;
	changed: boolean;
}

export interface CalibrationResponse {
	sources: Array< { id: string; label: string; enabled: boolean } >;
	calibration: CalibrationReport | null;
}

export interface Outcome {
	auto: number;
	suggested: number;
	pending_review: number;
	checked_auto: number;
	wrong_auto: number;
	checked_suggested: number;
	wrong_suggested: number;
	thresholds: Thresholds;
}

export interface ThresholdChange {
	setting: 'auto_threshold' | 'review_floor' | 'category_threshold';
	category: string | null;
	label: string;
	current: number;
	proposed: number;
	/** The automatic threshold goes down by more than rules.big_drop. */
	big_drop: boolean;
}

export interface Preview {
	source: string;
	days: number;
	current: Outcome;
	proposed: Outcome;
	changes: ThresholdChange[];
}

export interface Metrics {
	decisions: number;
	errors: number;
	error_rate: number | null;
	feedback: number;
	correct: number;
	accuracy: number | null;
	mean_confidence: number | null;
	auto_share: number | null;
	cost_nanos: number;
	cost_per_1000_nanos: number | null;
	/** Approximate: read from the latency histograms. */
	latency_p50: number | null;
	latency_p95: number | null;
}

export interface ModelRow extends Metrics {
	provider: string;
	model: string;
	first_seen: string;
	last_seen: string;
}

export interface ModelWindow extends Metrics {
	from: string;
	to: string;
	models: string[];
}

export interface ModelChange {
	at: string;
	provider: string;
	model: string;
	previous_provider: string;
	previous_model: string;
	before: ModelWindow;
	after: ModelWindow;
}

export interface ModelVersionsReport {
	source: string | null;
	days: number;
	since: string;
	selected: { provider: string; model: string };
	models: ModelRow[];
	changes: ModelChange[];
	drift: {
		detected: boolean;
		since: string | null;
		versions: Array< {
			model: string;
			first_seen: string;
			last_seen: string;
			decisions: number;
		} >;
	};
}

/** Counts of one confidence band, for one model. */
export interface ShadowBandSide {
	answers: number;
	correct: number;
}

/** Both models side by side. */
export interface PairOf< T > {
	active: T;
	shadow: T;
}

/** One shadow model compared with the active model (src/Stats/ShadowComparison.php). */
export interface ShadowComparisonRow {
	provider: string;
	provider_label: string;
	model: string;
	model_label: string;
	/** USD per million input tokens. */
	price: number | null;
	/** Versions of the shadow model that answered. */
	models: string[];
	/** Versions of the active model on the same items. */
	active_models: string[];
	/** Whether it is the shadow model set now. */
	current: boolean;
	first_seen: string;
	last_seen: string;
	rows: number;
	answered: number;
	/** Items both models answered. */
	pairs: number;
	agreement: number | null;
	/** Pairs where only one model read the item's images (lot 20.3). */
	mixed_inputs?: number;
	/** Agreement on the pairs where both read the same input. */
	agreement_same?: number | null;
	disagreements: Array< { active: string; shadow: string; count: number } >;
	/** Items a person checked. */
	checked: number;
	enough_checked: boolean;
	accuracy: PairOf< number | null >;
	calibration: Array< {
		from: number;
		to: number;
		active: ShadowBandSide;
		shadow: ShadowBandSide;
	} >;
	auto_share: PairOf< number | null >;
	mean_confidence: PairOf< number | null >;
	latency: PairOf< { p50: number | null; p95: number | null } >;
	cost: {
		active_nanos: number;
		shadow_nanos: number;
		active_per_1000: number | null;
		shadow_per_1000: number | null;
		/** What the shadow model would cost in 30 days for the whole traffic. */
		switch_month: number | null;
	};
	/** Items without a shadow answer, by reason or error code. */
	skipped: Record< string, number >;
}

/** Response of GET /sortcapy/v1/shadow-comparison. */
export interface ShadowComparisonReport {
	source: string | null;
	days: number;
	since: string;
	/** Items a shadow model would see in 30 days at 100 %. */
	month_decisions: number;
	min_checked: number;
	shadow: ShadowInfo;
	active: {
		provider: string;
		provider_label: string;
		model: string;
		model_label: string;
		price: number;
	};
	comparisons: ShadowComparisonRow[];
}

export function fetchShadowComparison(
	source: string,
	days: number
): Promise< ShadowComparisonReport > {
	return apiFetch< ShadowComparisonReport >( {
		path: withQuery( '/sortcapy/v1/shadow-comparison', {
			days,
			...( source ? { source } : {} ),
		} ),
	} );
}

export function fetchCalibration(
	source: string,
	days: number
): Promise< CalibrationResponse > {
	return apiFetch< CalibrationResponse >( {
		path: withQuery( '/sortcapy/v1/calibration', {
			days,
			...( source ? { source } : {} ),
		} ),
	} );
}

export function previewThresholds(
	source: string,
	thresholds: Thresholds,
	days: number
): Promise< Preview > {
	return apiFetch< Preview >( {
		path: `/sortcapy/v1/calibration/${ encodeURIComponent(
			source
		) }/preview`,
		method: 'POST',
		data: { ...thresholds, days },
	} );
}

export function fetchModelVersions(
	source: string,
	days: number
): Promise< ModelVersionsReport > {
	return apiFetch< ModelVersionsReport >( {
		path: withQuery( '/sortcapy/v1/model-versions', {
			days,
			...( source ? { source } : {} ),
		} ),
	} );
}

/**
 * The thresholds as POST /sources/{id} takes them: every category of the
 * proposal, and null for those that go back to the Source's threshold.
 *
 * @param proposed   Thresholds to apply.
 * @param categories Identifiers of the Source's categories.
 */
export function thresholdUpdate(
	proposed: Thresholds,
	categories: string[]
): {
	auto_threshold: number;
	review_floor: number;
	category_thresholds: Record< string, number | null >;
} {
	const own: Record< string, number | null > = {};
	for ( const id of categories ) {
		own[ id ] = proposed.category_thresholds[ id ] ?? null;
	}
	return {
		auto_threshold: proposed.auto_threshold,
		review_floor: proposed.review_floor,
		category_thresholds: own,
	};
}

/**
 * Link of the labelled dataset download.
 *
 * @param base                 admin-post.php link with its nonce (data-export-url).
 * @param filters              Format and filters.
 * @param filters.format       csv or json.
 * @param filters.source       Source identifier, '' for all.
 * @param filters.since        First local date (Y-m-d), '' for none.
 * @param filters.until        Last local date (Y-m-d), '' for none.
 * @param filters.all_feedback Every feedback row instead of the latest per decision.
 */
export function exportUrl(
	base: string,
	filters: {
		format: 'csv' | 'json';
		source: string;
		since: string;
		until: string;
		all_feedback: boolean;
	}
): string {
	const url = new URL( base, window.location.href );
	url.searchParams.set( 'format', filters.format );
	for ( const key of [ 'source', 'since', 'until' ] as const ) {
		if ( filters[ key ] ) {
			url.searchParams.set( key, filters[ key ] );
		}
	}
	if ( filters.all_feedback ) {
		url.searchParams.set( 'all_feedback', '1' );
	}
	return url.toString();
}
