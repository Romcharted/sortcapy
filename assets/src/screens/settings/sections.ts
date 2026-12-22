/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { urlParam } from '@/lib/url';

/** The sections of SortCapy > Settings, in order, as named in the address. */
export const SECTIONS = [ 'connection', 'email', 'data', 'system' ] as const;

export type SectionId = ( typeof SECTIONS )[ number ];

/**
 * Name of a section.
 *
 * @param id Section.
 */
export function sectionName( id: SectionId ): string {
	switch ( id ) {
		case 'connection':
			return __( 'Connection', 'sortcapy' );
		case 'email':
			return __( 'Weekly e-mail', 'sortcapy' );
		case 'data':
			return __( 'Data and privacy', 'sortcapy' );
		case 'system':
			return __( 'System', 'sortcapy' );
	}
}

/**
 * Address of a section, for the links of the page.
 *
 * @param id Section.
 */
export function sectionUrl( id: SectionId ): string {
	return `admin.php?page=sortcapy-settings&section=${ id }`;
}

/**
 * The section that holds a field. The page was one long list before it had
 * sections: a link to one of its fields (#sortcapy-digest-enabled) still
 * opens the right place.
 *
 * @param field Id of a field, from the hash of the address.
 */
export function sectionOfField( field: string ): SectionId | null {
	if ( ! field.startsWith( 'sortcapy-' ) ) {
		return null;
	}
	if ( /^sortcapy-(digest|weekly)/.test( field ) ) {
		return 'email';
	}
	if (
		/^sortcapy-(raw_days|decision_days|feedback_days|erase|data)/.test(
			field
		)
	) {
		return 'data';
	}
	if ( field.startsWith( 'sortcapy-demo' ) ) {
		return 'system';
	}
	return 'connection';
}

/** What the address asks for: a section, and a field to show in it. */
export function requestedSection(): { section: SectionId; field: string } {
	const field = window.location.hash.replace( /^#/, '' );
	const named = SECTIONS.find( ( id ) => id === urlParam( 'section' ) );
	return {
		section: named ?? sectionOfField( field ) ?? 'connection',
		field,
	};
}
