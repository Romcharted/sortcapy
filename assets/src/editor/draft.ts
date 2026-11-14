/**
 * Internal dependencies
 */
import type { EditorConfig, EditorStatus } from '@/api/editor';

/** What the panel reads from the editor. */
export interface DraftText {
	title: string;
	excerpt: string;
	content: string;
	featuredMedia: number;
}

const STATUSES: EditorStatus[] = [
	'ready',
	'off',
	'demo',
	'no_key',
	'paused',
	'key_refused',
];

/**
 * window.sortcapyEditor, checked: a missing or damaged value leaves the
 * panel off rather than broken.
 *
 * @param value Value written by src/Admin/EditorAssets.php.
 */
export function readConfig( value: unknown ): EditorConfig {
	const off: EditorConfig = {
		status: 'off',
		pausedUntil: null,
		settingsUrl: '',
		billedBy: '',
		images: false,
		taxonomies: [],
		estimate: {
			baseTokens: 0,
			charsPerToken: 4,
			textLimit: 0,
			nanosPerToken: 0,
			imageTokens: null,
		},
	};
	if ( typeof value !== 'object' || value === null ) {
		return off;
	}
	const config = value as Partial< EditorConfig >;
	if (
		! STATUSES.includes( config.status as EditorStatus ) ||
		! Array.isArray( config.taxonomies ) ||
		typeof config.estimate !== 'object' ||
		config.estimate === null
	) {
		return off;
	}
	return { ...off, ...config } as EditorConfig;
}

/**
 * Plain text of serialised blocks or HTML, as the server reads it (tags and
 * block comments removed, spaces collapsed).
 *
 * @param html Serialised content.
 */
export function plainText( html: string ): string {
	return html
		.replace( /<!--[\s\S]*?-->/g, ' ' )
		.replace( /<[^>]*>/g, ' ' )
		.replace( /\s+/g, ' ' )
		.trim();
}

/**
 * Whether there is anything to classify: a title or some text.
 *
 * @param draft Content on screen.
 */
export function hasText( draft: DraftText ): boolean {
	return (
		draft.title.trim() !== '' ||
		plainText( `${ draft.excerpt } ${ draft.content }` ) !== ''
	);
}

/**
 * Estimated cost of one suggestion, in nanodollars: the tokens of the
 * questions and the state, of the text on screen (cut to the Source's text
 * length) and of the featured image when it goes with it. Null when the
 * model's price is unknown.
 *
 * @param draft  Content on screen.
 * @param config Panel settings.
 */
export function estimateNanos(
	draft: DraftText,
	config: EditorConfig
): number | null {
	const { estimate } = config;
	if ( estimate.nanosPerToken <= 0 ) {
		return null;
	}
	const perToken = Math.max( 1, estimate.charsPerToken );
	const text = Math.min(
		plainText( `${ draft.excerpt } ${ draft.content }` ).length,
		estimate.textLimit
	);
	let tokens =
		estimate.baseTokens +
		Math.ceil( draft.title.trim().length / perToken ) +
		Math.ceil( text / perToken );
	if ( config.images && draft.featuredMedia > 0 ) {
		tokens += estimate.imageTokens ?? 0;
	}
	return Math.round( tokens * estimate.nanosPerToken );
}

/**
 * A signature of the content on screen, to tell when the suggestions were
 * made for an earlier version. The terms are left out: adding a suggested
 * term does not make the other suggestions outdated.
 *
 * @param draft Content on screen.
 */
export function signature( draft: DraftText ): string {
	return JSON.stringify( [
		draft.title.trim(),
		plainText( draft.excerpt ),
		plainText( draft.content ),
		draft.featuredMedia,
	] );
}
