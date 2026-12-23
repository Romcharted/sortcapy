/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type {
	Band,
	CalibrationResponse,
	Metrics,
	ModelVersionsReport,
	Preview,
	ShadowComparisonReport,
	Suggestion,
	Thresholds,
} from '@/api/quality';
import { daysAgo } from './fixtures';

/**
 * Sample data of the Accuracy screen in demo mode: pre-computed, no request
 * leaves the browser, and nothing can be applied.
 */

const SINCE = `${ daysAgo( 90 ) }T00:00:00+00:00`;

const RULES = {
	target_auto: 0.95,
	target_review: 0.8,
	min_feedback: 30,
	step: 0.05,
	big_drop: 0.1,
};

function bands( counts: Array< [ number, number ] > ): Band[] {
	return counts.map( ( [ feedback, correct ], index ) => ( {
		from: index / 10,
		to: ( index + 1 ) / 10,
		feedback,
		correct,
		accuracy: feedback > 0 ? correct / feedback : null,
		mean_confidence: feedback > 0 ? index / 10 + 0.05 : null,
	} ) );
}

function suggestion(
	threshold: number | null,
	basis: number,
	correct: number,
	missing = 0
): Suggestion {
	let reason: Suggestion[ 'reason' ] = null;
	if ( threshold === null ) {
		reason = missing > 0 ? 'not_enough' : 'not_precise';
	}
	return {
		threshold,
		basis,
		correct,
		precision: basis > 0 ? correct / basis : null,
		reason,
		missing,
	};
}

const SOURCES = (): CalibrationResponse[ 'sources' ] => [
	{ id: 'comments', label: __( 'Comments', 'sortcapy' ), enabled: true },
	{ id: 'cf7', label: __( 'Contact Form 7', 'sortcapy' ), enabled: true },
	{
		id: 'registrations',
		label: __( 'Registrations', 'sortcapy' ),
		enabled: true,
	},
];

/**
 * GET /calibration in demo mode: Comments has enough feedback for a
 * suggestion; the other Sources do not.
 *
 * @param source Source identifier ('' for the first one).
 * @param days   Period.
 */
export function demoCalibration(
	source: string,
	days: number
): CalibrationResponse {
	const id = source || 'comments';
	const sources = SOURCES();
	const label = sources.find( ( item ) => item.id === id )?.label ?? id;
	const current: Thresholds = {
		auto_threshold: 0.85,
		review_floor: 0.6,
		category_thresholds: {},
	};

	if ( id !== 'comments' ) {
		return {
			sources,
			calibration: {
				source: id,
				label,
				days,
				since: SINCE,
				rules: RULES,
				feedback: 12,
				correct: 11,
				accuracy: 11 / 12,
				bands: bands( [
					[ 0, 0 ],
					[ 0, 0 ],
					[ 0, 0 ],
					[ 0, 0 ],
					[ 0, 0 ],
					[ 0, 0 ],
					[ 1, 0 ],
					[ 2, 2 ],
					[ 3, 3 ],
					[ 6, 6 ],
				] ),
				current,
				suggestion: {
					auto_threshold: suggestion( null, 12, 11, 18 ),
					review_floor: suggestion( null, 3, 2, 27 ),
				},
				categories: [],
				proposed: current,
				changed: false,
			},
		};
	}

	const proposed: Thresholds = {
		auto_threshold: 0.8,
		review_floor: 0.55,
		category_thresholds: { spam: 0.7 },
	};
	return {
		sources,
		calibration: {
			source: id,
			label,
			days,
			since: SINCE,
			rules: RULES,
			feedback: 214,
			correct: 197,
			accuracy: 197 / 214,
			bands: bands( [
				[ 0, 0 ],
				[ 1, 0 ],
				[ 2, 1 ],
				[ 3, 1 ],
				[ 6, 3 ],
				[ 14, 11 ],
				[ 22, 19 ],
				[ 31, 30 ],
				[ 48, 47 ],
				[ 87, 85 ],
			] ),
			current,
			suggestion: {
				auto_threshold: suggestion( 0.8, 135, 134 ),
				review_floor: suggestion( 0.55, 47, 40 ),
			},
			categories: [
				{
					id: 'genuine',
					label: __( 'Genuine', 'sortcapy' ),
					feedback: 132,
					correct: 125,
					accuracy: 125 / 132,
					threshold: 0.85,
					own: false,
					bands: [],
					suggestion: suggestion( 0.8, 88, 87 ),
				},
				{
					id: 'spam',
					label: __( 'Spam', 'sortcapy' ),
					feedback: 64,
					correct: 63,
					accuracy: 63 / 64,
					threshold: 0.85,
					own: false,
					bands: [],
					suggestion: suggestion( 0.7, 58, 58 ),
				},
				{
					id: 'aggressive',
					label: __( 'Aggressive', 'sortcapy' ),
					feedback: 18,
					correct: 13,
					accuracy: 13 / 18,
					threshold: 0.85,
					own: false,
					bands: [],
					suggestion: suggestion( null, 18, 13, 12 ),
				},
			],
			proposed,
			changed: true,
		},
	};
}

/**
 * POST /calibration/{source}/preview in demo mode.
 *
 * @param source Source identifier.
 * @param days   Period.
 */
export function demoPreview( source: string, days: number ): Preview {
	const thresholds = {
		auto_threshold: 0.8,
		review_floor: 0.55,
		category_thresholds: { spam: 0.7 },
	};
	return {
		source,
		days,
		current: {
			auto: 412,
			suggested: 61,
			pending_review: 23,
			checked_auto: 135,
			wrong_auto: 1,
			checked_suggested: 57,
			wrong_suggested: 9,
			thresholds: {
				auto_threshold: 0.85,
				review_floor: 0.6,
				category_thresholds: {},
			},
		},
		proposed: {
			auto: 455,
			suggested: 29,
			pending_review: 12,
			checked_auto: 161,
			wrong_auto: 2,
			checked_suggested: 39,
			wrong_suggested: 7,
			thresholds,
		},
		changes: [
			{
				setting: 'auto_threshold',
				category: null,
				label: '',
				current: 0.85,
				proposed: 0.8,
				big_drop: false,
			},
			{
				setting: 'review_floor',
				category: null,
				label: '',
				current: 0.6,
				proposed: 0.55,
				big_drop: false,
			},
			{
				setting: 'category_threshold',
				category: 'spam',
				label: __( 'Spam', 'sortcapy' ),
				current: 0.85,
				proposed: 0.7,
				big_drop: true,
			},
		],
	};
}

function metrics( fields: Partial< Metrics > ): Metrics {
	return {
		decisions: 0,
		errors: 0,
		error_rate: 0,
		feedback: 0,
		correct: 0,
		accuracy: null,
		mean_confidence: null,
		auto_share: null,
		cost_nanos: 0,
		cost_per_1000_nanos: null,
		latency_p50: null,
		latency_p95: null,
		...fields,
	};
}

/**
 * GET /model-versions in demo mode: a switch from Jev 1.13 to Jev 1.14.
 *
 * @param source Source identifier.
 * @param days   Period.
 */
export function demoModelVersions(
	source: string,
	days: number
): ModelVersionsReport {
	const before = metrics( {
		decisions: 382,
		error_rate: 0.0026,
		errors: 1,
		feedback: 51,
		correct: 47,
		accuracy: 0.9216,
		mean_confidence: 0.81,
		auto_share: 0.79,
		cost_nanos: 382 * 15100,
		cost_per_1000_nanos: 15100000,
		latency_p50: 460,
		latency_p95: 1120,
	} );
	const after = metrics( {
		decisions: 405,
		feedback: 49,
		correct: 47,
		accuracy: 0.9592,
		mean_confidence: 0.86,
		auto_share: 0.86,
		cost_nanos: 405 * 14700,
		cost_per_1000_nanos: 14700000,
		latency_p50: 410,
		latency_p95: 980,
	} );
	return {
		source: source || null,
		days,
		since: SINCE,
		selected: { provider: 'openrouter', model: 'typesafe/jev-1.14' },
		models: [
			{
				provider: 'openrouter',
				model: 'typesafe/jev-1.13-20260815',
				first_seen: daysAgo( 90 ),
				last_seen: daysAgo( 29 ),
				...before,
			},
			{
				provider: 'openrouter',
				model: 'typesafe/jev-1.14-20261014',
				first_seen: daysAgo( 28 ),
				last_seen: daysAgo( 0 ),
				...after,
			},
		],
		changes: [
			{
				at: `${ daysAgo( 29 ) } 16:20:00`,
				provider: 'openrouter',
				model: 'typesafe/jev-1.14',
				previous_provider: 'openrouter',
				previous_model: 'typesafe/jev-1.13',
				before: {
					from: daysAgo( 43 ),
					to: daysAgo( 30 ),
					models: [ 'typesafe/jev-1.13-20260815' ],
					...before,
				},
				after: {
					from: daysAgo( 28 ),
					to: daysAgo( 15 ),
					models: [ 'typesafe/jev-1.14-20261014' ],
					...after,
				},
			},
		],
		drift: { detected: false, since: daysAgo( 29 ), versions: [] },
	};
}

/**
 * GET /shadow-comparison in demo mode: Gemini Decision 1 on Google AI Studio
 * in the shadow of Jev 1.14.
 *
 * @param source Source identifier.
 * @param days   Period.
 */
export function demoShadowComparison(
	source: string,
	days: number
): ShadowComparisonReport {
	const side = ( answers: number, correct: number ) => ( {
		answers,
		correct,
	} );
	return {
		source: source || null,
		days,
		since: SINCE,
		month_decisions: 1240,
		min_checked: 30,
		shadow: {
			enabled: true,
			provider: 'google',
			model: 'gemini-decision-1',
			sample_rate: 10,
			monthly_cap: 1,
			provider_label: 'Google AI Studio',
			model_label: 'Gemini Decision 1',
			price: 0.1,
			output_price: 0,
			text_limit: 200000,
			state: 'active',
			has_key: true,
			month: '202611',
			spent_nanos: 9_600_000,
			cap_nanos: 1_000_000_000,
			estimate_nanos: 11_800_000,
			breaker: {
				open: false,
				until: null,
				until_label: null,
				reason: null,
				provider: null,
				key_refused: false,
			},
		},
		active: {
			provider: 'openrouter',
			provider_label: 'OpenRouter',
			model: 'typesafe/jev-1.14',
			model_label: 'Jev 1.14',
			price: 0.042,
		},
		comparisons: [
			{
				provider: 'google',
				provider_label: 'Google AI Studio',
				model: 'gemini-decision-1',
				model_label: 'Gemini Decision 1',
				price: 0.1,
				models: [ 'gemini-decision-1' ],
				active_models: [ 'typesafe/jev-1.14-20261014' ],
				current: true,
				first_seen: `${ daysAgo( 24 ) } 09:12:00`,
				last_seen: `${ daysAgo( 1 ) } 18:40:00`,
				rows: 131,
				answered: 124,
				pairs: 124,
				agreement: 0.9194,
				disagreements: [
					{ active: 'ham', shadow: 'spam', count: 4 },
					{ active: 'spam', shadow: 'ham', count: 3 },
					{ active: 'toxic', shadow: 'ham', count: 3 },
				],
				checked: 41,
				enough_checked: true,
				accuracy: { active: 0.9268, shadow: 0.9512 },
				calibration: [
					{
						from: 0,
						to: 0.6,
						active: side( 2, 1 ),
						shadow: side( 2, 1 ),
					},
					{
						from: 0.6,
						to: 0.7,
						active: side( 4, 3 ),
						shadow: side( 3, 2 ),
					},
					{
						from: 0.7,
						to: 0.8,
						active: side( 6, 5 ),
						shadow: side( 5, 5 ),
					},
					{
						from: 0.8,
						to: 0.9,
						active: side( 9, 9 ),
						shadow: side( 10, 10 ),
					},
					{
						from: 0.9,
						to: 1,
						active: side( 20, 20 ),
						shadow: side( 21, 21 ),
					},
				],
				auto_share: { active: 0.81, shadow: 0.85 },
				mean_confidence: { active: 0.88, shadow: 0.9 },
				latency: {
					active: { p50: 420, p95: 1010 },
					shadow: { p50: 650, p95: 1480 },
				},
				cost: {
					active_nanos: 124 * 14_700,
					shadow_nanos: 124 * 77_400,
					active_per_1000: 14_700_000,
					shadow_per_1000: 77_400_000,
					switch_month: 95_976_000,
				},
				skipped: { too_long: 1, changed: 2, gone: 4 },
			},
		],
	};
}
