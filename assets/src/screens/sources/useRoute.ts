/**
 * External dependencies
 */
import {
	useCallback,
	useEffect,
	useRef,
	useState,
	type MutableRefObject,
} from 'react';

/**
 * Internal dependencies
 */
import { setUrlParams, urlParam } from '@/lib/url';

/** Called before the page is left; it goes on by calling `leave`. */
export type Blocker = ( leave: () => void ) => void;

export interface Route {
	/** Identifier of the open integration, '' for the list. */
	id: string;
	tab: string;
	/** Whether the visitor came here by a link of this page. */
	moved: boolean;
	open: ( id: string ) => void;
	setTab: ( tab: string ) => void;
	/** Set while changes are not saved. */
	blocker: MutableRefObject< Blocker | null >;
}

/**
 * The current address, on an integration or, with '', on the list.
 *
 * @param id  Identifier.
 * @param tab Tab.
 */
function addressOf( id: string, tab: string ): string {
	const url = new URL( window.location.href );
	url.hash = '';
	url.searchParams.delete( 'add' );
	for ( const [ name, value ] of [
		[ 'source', id ],
		[ 'tab', tab ],
	] as const ) {
		if ( value ) {
			url.searchParams.set( name, value );
		} else {
			url.searchParams.delete( name );
		}
	}
	return url.toString();
}

/**
 * The list and the page of each integration share one wp-admin page: the
 * address says which is open (`&source=cf7&tab=labels`), so a reload, a
 * shared link and the browser's Back button work. The filters of the list
 * stay in the address too, for the way back.
 */
export function useRoute(): Route {
	const [ place, setPlace ] = useState( () => ( {
		id: urlParam( 'source' ),
		tab: urlParam( 'tab' ),
		moved: false,
	} ) );
	const blocker = useRef< Blocker | null >( null );
	// The visitor agreed to lose the changes: the next move is not asked about.
	const leaving = useRef( false );
	const current = useRef( place );
	current.current = place;

	useEffect( () => {
		const arrive = () =>
			setPlace( {
				id: urlParam( 'source' ),
				tab: urlParam( 'tab' ),
				moved: true,
			} );
		const onPopState = () => {
			const { id, tab } = current.current;
			if (
				leaving.current ||
				! blocker.current ||
				urlParam( 'source' ) === id
			) {
				leaving.current = false;
				arrive();
				return;
			}
			// The browser has already moved: come back, ask, then go again.
			window.history.pushState( null, '', addressOf( id, tab ) );
			blocker.current( () => {
				leaving.current = true;
				window.history.back();
			} );
		};
		window.addEventListener( 'popstate', onPopState );
		return () => window.removeEventListener( 'popstate', onPopState );
	}, [] );

	const open = useCallback( ( id: string ) => {
		const go = () => {
			blocker.current = null;
			window.history.pushState( null, '', addressOf( id, '' ) );
			setPlace( { id, tab: '', moved: true } );
		};
		if ( blocker.current ) {
			blocker.current( go );
		} else {
			go();
		}
	}, [] );

	const setTab = useCallback( ( tab: string ) => {
		setUrlParams( { tab } );
		setPlace( ( before ) => ( { ...before, tab } ) );
	}, [] );

	return { ...place, open, setTab, blocker };
}
