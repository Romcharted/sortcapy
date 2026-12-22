/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { SourceGroup, SourceInfo } from '@/api/sources';

/** What an integration does now: sorts, waits to be turned on, or cannot run. */
export type Status = 'on' | 'off' | 'missing';

/** Active first: what sorts now, what can, then what needs a plugin. */
export const STATUSES: readonly Status[] = [ 'on', 'off', 'missing' ];

/** Kinds, in the order of the filter. */
export const KINDS: readonly SourceGroup[] = [
	'forms',
	'comments',
	'community',
	'more',
	'custom',
];

export function statusOf( source: SourceInfo ): Status {
	if ( ! source.available ) {
		return 'missing';
	}
	return source.enabled ? 'on' : 'off';
}

/**
 * The kind of an integration; a plugin that names none is under "more".
 *
 * @param source Integration.
 */
export function kindOf( source: SourceInfo ): SourceGroup {
	return source.group && KINDS.includes( source.group )
		? source.group
		: 'more';
}

export function kindLabel( kind: SourceGroup ): string {
	const labels: Record< SourceGroup, string > = {
		forms: __( 'Forms', 'sortcapy' ),
		comments: __( 'Comments and reviews', 'sortcapy' ),
		community: __( 'Accounts and communities', 'sortcapy' ),
		more: __( 'Posts, orders and others', 'sortcapy' ),
		custom: __( 'Custom', 'sortcapy' ),
	};
	return labels[ kind ];
}

/**
 * One short sentence for the integrations SortCapy comes with; the others
 * keep their own description. The full description is on the page of each
 * integration.
 *
 * @param source Integration.
 */
export function summaryOf( source: SourceInfo ): string {
	const summaries: Record< string, string > = {
		cf7: __(
			'Blocks spam and sends each message to the right person.',
			'sortcapy'
		),
		wpforms: __(
			'Refuses spam. Without WPForms Pro, messages are not kept.',
			'sortcapy'
		),
		fluentforms: __(
			'Puts spam in the Spam tab of Fluent Forms.',
			'sortcapy'
		),
		forminator: __(
			'Keeps spam aside, without a notification.',
			'sortcapy'
		),
		ninja_forms: __(
			'Keeps spam without a notification, marked for review.',
			'sortcapy'
		),
		formidable: __(
			'Puts spam in the Spam tab of Formidable.',
			'sortcapy'
		),
		comments: __( 'Approves, blocks or holds each comment.', 'sortcapy' ),
		woocommerce_reviews: __(
			'Keeps genuine reviews, even negative ones.',
			'sortcapy'
		),
		registrations: __( 'Refuses bots at registration.', 'sortcapy' ),
		forums: __(
			'Publishes, blocks or holds each topic and reply.',
			'sortcapy'
		),
		activity: __(
			'Marks spam and hides aggressive posts until your review.',
			'sortcapy'
		),
		bp_signups: __(
			'Refuses bots and holds suspicious sign-ups.',
			'sortcapy'
		),
		posts: __(
			'Suggests the best category or tag, or adds it.',
			'sortcapy'
		),
		products: __(
			'Suggests the best product category, or adds it.',
			'sortcapy'
		),
		orders: __( 'Flags risky orders, never cancels anything.', 'sortcapy' ),
	};
	return summaries[ source.id ] ?? source.description;
}

export interface Filters {
	search: string;
	status: Status | '';
	kind: SourceGroup | '';
}

export const NO_FILTER: Filters = { search: '', status: '', kind: '' };

function plain( text: string ): string {
	return text
		.normalize( 'NFD' )
		.replace( /[\u0300-\u036f]/g, '' )
		.toLowerCase();
}

/**
 * Whether an integration has every word of a search, whatever the case and
 * the accents.
 *
 * @param source Integration.
 * @param search Search, as typed.
 */
export function matchesSearch( source: SourceInfo, search: string ): boolean {
	const haystack = plain(
		[
			source.label,
			source.id,
			summaryOf( source ),
			source.description,
			kindLabel( kindOf( source ) ),
			...source.missing.map( ( item ) => item.plugin ),
		].join( ' ' )
	);
	return plain( search )
		.split( /\s+/ )
		.filter( Boolean )
		.every( ( word ) => haystack.includes( word ) );
}

/**
 * The integrations to list, active first. `statuses` holds the state each one
 * had when the filters last changed: turning one on does not make it jump or
 * vanish under the pointer.
 *
 * Those that need a missing plugin only show with their own filter or a
 * search; `hidden` counts the ones left out.
 *
 * @param sources  Integrations.
 * @param filters  Filters.
 * @param statuses State by identifier.
 */
export function listIntegrations(
	sources: SourceInfo[],
	filters: Filters,
	statuses: Record< string, Status >
): { shown: SourceInfo[]; hidden: number } {
	const status = ( source: SourceInfo ) =>
		statuses[ source.id ] ?? statusOf( source );
	const matching = sources.filter(
		( source ) =>
			( ! filters.status || status( source ) === filters.status ) &&
			( ! filters.kind || kindOf( source ) === filters.kind ) &&
			matchesSearch( source, filters.search )
	);
	const usable = matching.filter(
		( source ) => status( source ) !== 'missing'
	);
	// Alone, they are the answer: a site without any form plugin.
	const aside =
		filters.status === '' &&
		filters.search.trim() === '' &&
		usable.length > 0;
	const shown = STATUSES.flatMap( ( wanted ) =>
		aside && wanted === 'missing'
			? []
			: matching.filter( ( source ) => status( source ) === wanted )
	);
	return { shown, hidden: matching.length - shown.length };
}

/**
 * Two letters that stand for an integration.
 *
 * @param label Name.
 */
export function initials( label: string ): string {
	const words = label.split( /[^\p{L}\p{N}]+/u ).filter( Boolean );
	const [ first = '', second = '' ] = words;
	const letters = /^\p{Lu}/u.test( second )
		? first.charAt( 0 ) + second.charAt( 0 )
		: first.slice( 0, 2 );
	return letters.charAt( 0 ).toUpperCase() + letters.slice( 1 );
}

/**
 * Where WordPress installs, or activates, the plugin an integration needs.
 *
 * @param plugin Name of the plugin.
 */
export function installUrl( plugin: string ): string {
	const query = new URLSearchParams( {
		tab: 'search',
		type: 'term',
		s: plugin,
	} );
	return `plugin-install.php?${ query.toString() }`;
}
