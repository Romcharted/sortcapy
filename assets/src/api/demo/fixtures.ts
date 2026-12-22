/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { Estimate, Job, JobsResponse } from '@/api/jobs';
import type { DecisionItem, ReviewQueue, ReviewSource } from '@/api/review';
import type { StatsReport } from '@/api/stats';

/**
 * Sample data of the demo mode. Every text is obviously fictional (example.com
 * addresses, invented names) and translatable, so a French site shows a
 * French demo. Figures are pre-computed: nothing here calls a provider.
 */

export const DEMO_MODEL = 'typesafe/jev-1.14';

/** Fixed "now" so that the demo looks the same on every load. */
const NOW = Date.UTC( 2026, 10, 7, 9, 30 );
const DAY = 24 * 60 * 60 * 1000;

function iso( offsetMs: number ): string {
	return new Date( NOW - offsetMs ).toISOString().slice( 0, 19 ) + 'Z';
}

export function demoReviewSources(): ReviewSource[] {
	return [
		{
			id: 'comments',
			label: __( 'Comments', 'sortcapy' ),
			categories: [
				{
					id: 'genuine',
					label: __( 'Genuine', 'sortcapy' ),
					action: 'approve',
					action_label: __( 'Approve', 'sortcapy' ),
				},
				{
					id: 'spam',
					label: __( 'Spam', 'sortcapy' ),
					action: 'spam',
					action_label: __( 'Mark as spam', 'sortcapy' ),
				},
				{
					id: 'question',
					label: __( 'Question', 'sortcapy' ),
					action: 'hold',
					action_label: __( 'Hold for moderation', 'sortcapy' ),
				},
			],
		},
		{
			id: 'cf7',
			label: __( 'Contact Form 7', 'sortcapy' ),
			categories: [
				{
					id: 'sales',
					label: __( 'Sales', 'sortcapy' ),
					action: 'deliver',
					action_label: __( 'Deliver', 'sortcapy' ),
				},
				{
					id: 'support',
					label: __( 'Support', 'sortcapy' ),
					action: 'deliver',
					action_label: __( 'Deliver', 'sortcapy' ),
				},
				{
					id: 'spam',
					label: __( 'Spam', 'sortcapy' ),
					action: 'spam',
					action_label: __( 'Mark as spam', 'sortcapy' ),
				},
			],
		},
		{
			id: 'registrations',
			label: __( 'Registrations', 'sortcapy' ),
			categories: [
				{
					id: 'genuine',
					label: __( 'Genuine', 'sortcapy' ),
					action: 'approve',
					action_label: __( 'Approve', 'sortcapy' ),
				},
				{
					id: 'bot',
					label: __( 'Bot', 'sortcapy' ),
					action: 'block',
					action_label: __( 'Block', 'sortcapy' ),
				},
			],
		},
	];
}

function item(
	id: number,
	fields: Partial< DecisionItem > &
		Pick< DecisionItem, 'source' | 'source_label' | 'label' | 'label_name' >
): DecisionItem {
	return {
		id,
		object_type: 'comment',
		object_id: 9000 + id,
		context: 'realtime',
		confidence: 0.7,
		status: 'pending_review',
		error_code: null,
		applied_action: 'hold',
		provider: 'openrouter',
		model: DEMO_MODEL,
		prompt_version: 'demo',
		latency_ms: 420 + id * 13,
		cost_nanos: 14700,
		created_at: iso( id * 3 * 60 * 60 * 1000 ),
		reviewed_at: null,
		reviewed_by: null,
		can_review: true,
		object: null,
		...fields,
	};
}

/** Decisions waiting for a human, then those blocked with confidence. */
export function demoDecisions(): DecisionItem[] {
	const comments = __( 'Comments', 'sortcapy' );
	const forms = __( 'Contact Form 7', 'sortcapy' );
	const registrations = __( 'Registrations', 'sortcapy' );
	return [
		item( 1, {
			source: 'comments',
			source_label: comments,
			label: 'question',
			label_name: __( 'Question', 'sortcapy' ),
			confidence: 0.71,
			object: {
				title: __( 'Ten tips for a greener garden', 'sortcapy' ),
				excerpt: __(
					'Does tip 4 also work on a balcony facing north? Thanks for the article!',
					'sortcapy'
				),
				author: 'Camille (demo)',
				url: '#demo',
				state: __( 'Pending', 'sortcapy' ),
			},
		} ),
		item( 2, {
			source: 'comments',
			source_label: comments,
			label: 'spam',
			label_name: __( 'Spam', 'sortcapy' ),
			confidence: 0.64,
			object: {
				title: __( 'Ten tips for a greener garden', 'sortcapy' ),
				excerpt: __(
					'Great post. My cousin earns 500 dollars a day from home, see example.com/cash',
					'sortcapy'
				),
				author: 'Best Deals (demo)',
				url: '#demo',
				state: __( 'Pending', 'sortcapy' ),
			},
		} ),
		item( 3, {
			source: 'cf7',
			source_label: forms,
			object_type: 'post',
			label: 'sales',
			label_name: __( 'Sales', 'sortcapy' ),
			confidence: 0.68,
			applied_action: 'deliver',
			object: {
				title: __( 'Contact form', 'sortcapy' ),
				excerpt: __(
					'Hello, could you send me a quote for 40 garden chairs? [provided]',
					'sortcapy'
				),
				author: '[provided]',
				url: '#demo',
				state: __( 'Inbox', 'sortcapy' ),
			},
		} ),
		item( 4, {
			source: 'registrations',
			source_label: registrations,
			object_type: 'user',
			label: 'bot',
			label_name: __( 'Bot', 'sortcapy' ),
			confidence: 0.66,
			object: {
				title: 'xq7_promo_bot',
				excerpt: __( 'E-mail domain: example.net', 'sortcapy' ),
				author: 'xq7_promo_bot',
				url: '#demo',
				state: __( 'Awaiting approval', 'sortcapy' ),
			},
		} ),
		item( 5, {
			source: 'comments',
			source_label: comments,
			label: 'spam',
			label_name: __( 'Spam', 'sortcapy' ),
			confidence: 0.99,
			status: 'auto',
			applied_action: 'spam',
			object: {
				title: __( 'Ten tips for a greener garden', 'sortcapy' ),
				excerpt: __(
					'CHEAP WATCHES!!! Best prices, visit example.com/watches now',
					'sortcapy'
				),
				author: 'Watch Shop (demo)',
				url: '#demo',
				state: __( 'Spam', 'sortcapy' ),
			},
		} ),
	];
}

/**
 * Response of GET /review for the demo store.
 * @param items
 * @param status
 * @param source
 */
export function demoQueue(
	items: DecisionItem[],
	status: string,
	source: string
): ReviewQueue {
	const shown = items.filter( ( entry ) => {
		if ( source && entry.source !== source ) {
			return false;
		}
		if ( status === 'blocked' ) {
			return entry.status === 'auto' && entry.applied_action === 'spam';
		}
		if ( status === 'error' ) {
			return entry.status === 'error';
		}
		return entry.status === 'pending_review' && ! entry.reviewed_at;
	} );
	return {
		items: shown,
		total: shown.length,
		total_pages: 1,
		sources: demoReviewSources(),
	};
}

type Volume = NonNullable< StatsReport[ 'by_category' ] >[ number ];

/**
 * Messages per category of one demo Source: each share of the total, the
 * last category taking what is left, and the share applied automatically
 * (spam is the most clear-cut).
 *
 * @param source      Source identifier.
 * @param sourceLabel Source name.
 * @param total       Messages of the Source.
 * @param categories  Category id, name and share of the total.
 */
function demoVolumes(
	source: string,
	sourceLabel: string,
	total: number,
	categories: Array< [ string, string, number ] >
): Volume[] {
	let left = total;
	return categories.map( ( [ category, label, share ], index ) => {
		const decisions =
			index === categories.length - 1
				? left
				: Math.min( left, Math.round( total * share ) );
		left -= decisions;
		const rate = category === 'spam' || category === 'bot' ? 0.92 : 0.85;
		return {
			source,
			source_label: sourceLabel,
			category,
			label,
			decisions,
			auto: Math.round( decisions * rate ),
		};
	} );
}

/**
 * Response of GET /stats for the demo: a busy month on a small blog.
 * @param days
 */
export function demoStats( days: number ): StatsReport {
	const span = Math.max( 1, Math.min( 90, days ) );
	const byDay: StatsReport[ 'by_day' ] = [];
	let comments = 0;
	let forms = 0;
	let registrations = 0;
	for ( let i = span - 1; i >= 0; i-- ) {
		// A steady, deterministic wave: weekdays busier than weekends.
		const c = 6 + ( ( i * 7 ) % 5 ) + ( i % 7 < 2 ? 0 : 4 );
		const f = 1 + ( i % 3 );
		const r = i % 4 === 0 ? 1 : 0;
		comments += c;
		forms += f;
		registrations += r;
		byDay.push( {
			date: iso( i * DAY ).slice( 0, 10 ),
			total: c + f + r,
			sources: { comments: c, cf7: f, registrations: r },
		} );
	}
	const total = comments + forms + registrations;
	const nanos = ( count: number ) => count * 14700;
	const byCategory = [
		...demoVolumes( 'cf7', __( 'Contact Form 7', 'sortcapy' ), forms, [
			[ 'quote', __( 'Quote request', 'sortcapy' ), 0.3 ],
			[ 'support', __( 'Support', 'sortcapy' ), 0.2 ],
			[ 'complaint', __( 'Complaint', 'sortcapy' ), 0.08 ],
			[ 'spam', __( 'Spam', 'sortcapy' ), 0.32 ],
			[ 'other', __( 'Other', 'sortcapy' ), 0 ],
		] ),
		...demoVolumes( 'comments', __( 'Comments', 'sortcapy' ), comments, [
			[ 'ham', __( 'Legitimate', 'sortcapy' ), 0.52 ],
			[ 'spam', __( 'Spam', 'sortcapy' ), 0.42 ],
			[ 'toxic', __( 'Aggressive', 'sortcapy' ), 0 ],
		] ),
		...demoVolumes(
			'registrations',
			__( 'Registrations', 'sortcapy' ),
			registrations,
			[
				[ 'legit', __( 'Genuine person', 'sortcapy' ), 0.6 ],
				[ 'bot', __( 'Bot or fake account', 'sortcapy' ), 0 ],
			]
		),
	].filter( ( row ) => row.decisions > 0 );
	const spamRows = byCategory.filter(
		( row ) => row.category === 'spam' || row.category === 'bot'
	);
	const stopped = spamRows.reduce( ( sum, row ) => sum + row.auto, 0 );
	const held = spamRows.reduce(
		( sum, row ) => sum + row.decisions - row.auto,
		0
	);
	const feedback = Math.round( total * 0.12 );
	const correct = Math.round( feedback * 0.94 );
	return {
		has_key: true,
		period: {
			days: span,
			since: iso( span * DAY ).slice( 0, 10 ),
			until: iso( 0 ).slice( 0, 10 ),
		},
		totals: {
			decisions: total,
			errors: 1,
			error_rate: total > 0 ? 1 / total : null,
			cost_nanos: nanos( total ),
			feedback,
			correct,
			accuracy: feedback > 0 ? correct / feedback : null,
		},
		spam: { stopped, held },
		by_category: byCategory,
		by_status: [
			{ status: 'auto', count: Math.round( total * 0.86 ) },
			{ status: 'pending_review', count: 4 },
			{ status: 'suggested', count: Math.round( total * 0.1 ) },
			{ status: 'error', count: 1 },
		],
		by_day: byDay,
		sources: [
			{
				id: 'comments',
				label: __( 'Comments', 'sortcapy' ),
				registered: true,
				decisions: comments,
				errors: 1,
				cost_nanos: nanos( comments ),
				feedback: Math.round( feedback * 0.7 ),
				correct: Math.round( correct * 0.7 ),
				accuracy: 0.95,
				current_prompt_version: 'demo',
				versions: demoVersions( 0.95, Math.round( feedback * 0.7 ) ),
			},
			{
				id: 'cf7',
				label: __( 'Contact Form 7', 'sortcapy' ),
				registered: true,
				decisions: forms,
				errors: 0,
				cost_nanos: nanos( forms ),
				feedback: Math.round( feedback * 0.2 ),
				correct: Math.round( correct * 0.2 ),
				accuracy: 0.92,
				current_prompt_version: 'demo',
				versions: demoVersions( 0.92, Math.round( feedback * 0.2 ) ),
			},
			{
				id: 'registrations',
				label: __( 'Registrations', 'sortcapy' ),
				registered: true,
				decisions: registrations,
				errors: 0,
				cost_nanos: nanos( registrations ),
				feedback: Math.round( feedback * 0.1 ),
				correct: Math.round( correct * 0.1 ),
				accuracy: 0.9,
				current_prompt_version: 'demo',
				versions: demoVersions( 0.9, Math.round( feedback * 0.1 ) ),
			},
		],
		calibration: [
			{
				from: 0.5,
				to: 0.7,
				feedback: 12,
				correct: 8,
				accuracy: 0.67,
				mean_confidence: 0.62,
			},
			{
				from: 0.7,
				to: 0.85,
				feedback: 18,
				correct: 15,
				accuracy: 0.83,
				mean_confidence: 0.78,
			},
			{
				from: 0.85,
				to: 1,
				feedback: 40,
				correct: 39,
				accuracy: 0.98,
				mean_confidence: 0.95,
			},
		],
		latency: { p50: 410, p95: 980, samples: total, approximate: true },
		errors: [ { code: 'timeout', count: 1 } ],
		queue: { size: 4, oldest: iso( 12 * 60 * 60 * 1000 ) },
	};
}

/**
 * A finished demo job, shown in the bulk history.
 * @param fields
 */
export function demoJob( fields: Partial< Job > = {} ): Job {
	return {
		id: 1,
		source: 'posts',
		source_label: __( 'Posts', 'sortcapy' ),
		status: 'done',
		selection: {
			status: 'publish',
			after: '',
			before: '',
			unclassified: true,
		},
		total: 1000,
		processed: 1000,
		skipped: 0,
		failed: 0,
		handled: 1000,
		batch_size: 50,
		per_request: 5,
		next_allowed_at: null,
		estimate: { low_nanos: 17500000, high_nanos: 29100000 },
		spent_tokens: 512000,
		spent_nanos: 21500000,
		last_error: null,
		error_message: null,
		stalled: false,
		eta_seconds: null,
		created_at: iso( 2 * DAY ),
		updated_at: iso( 2 * DAY - 6 * 60 * 1000 ),
		finished_at: iso( 2 * DAY - 6 * 60 * 1000 ),
		...fields,
	};
}

export function demoJobs( jobs: Job[] ): JobsResponse {
	return {
		has_key: true,
		jobs,
		sources: [
			{
				id: 'posts',
				label: __( 'Posts', 'sortcapy' ),
				statuses: [
					{ value: 'publish', label: __( 'Published', 'sortcapy' ) },
				],
			},
			{
				id: 'comments',
				label: __( 'Comments', 'sortcapy' ),
				statuses: [
					{
						value: 'pending',
						label: __( 'Waiting for moderation', 'sortcapy' ),
					},
				],
			},
		],
		price: 0.042,
	};
}

/**
 * Pre-computed estimate: 1,000 items, about 350 tokens each.
 * @param perRequest
 */
export function demoEstimate( perRequest: number ): Estimate {
	const factor = perRequest > 1 ? 0.6 : 1;
	return {
		count: 1000,
		sample_size: 10,
		tokens_per_item: Math.round( 350 * factor ),
		low_nanos: Math.round( 11025000 * factor ),
		high_nanos: Math.round( 18375000 * factor ),
		margin: 0.25,
		price: 0.042,
		sample_nanos: 0,
		error: '',
	};
}

/**
 * One measured version of the questions of a demo Source.
 *
 * @param accuracy Share of right answers.
 * @param reviewed Reviewed decisions.
 */
function demoVersions(
	accuracy: number,
	reviewed: number
): StatsReport[ 'sources' ][ number ][ 'versions' ] {
	return [
		{
			model: DEMO_MODEL,
			prompt_version: 'demo',
			current: true,
			feedback: reviewed,
			correct: Math.round( reviewed * accuracy ),
			accuracy,
		},
	];
}
