/**
 * External dependencies
 */
import {
	createContext,
	useCallback,
	useContext,
	useEffect,
	useMemo,
	useRef,
	useState,
	type ReactNode,
} from 'react';
import { CircleAlert, Loader2 } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { useToast } from '@/components/Toaster';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { useDiscardGuard } from '@/hooks/useDiscardGuard';
import { useLeaveWarning } from '@/hooks/useLeaveWarning';
import { errorMessage } from '@/lib/errors';
import { SECTIONS, type SectionId } from './sections';

/**
 * Something the save bar saves in one request: the connection, the weekly
 * e-mail… A new setting joins the bar with one call of useSavePart().
 */
export interface SavePart {
	/** Name in the messages of the bar. */
	name: string;
	section: SectionId;
	/** Place among the parts of the section, when one depends on another. */
	order?: number;
	/** Number of settings changed and not saved. */
	changes: number;
	/** Why it cannot be saved as it is, or null. */
	problem: string | null;
	/** Saves it; rejects with the error of the server. */
	save: () => Promise< void >;
	/** Goes back to what is saved. */
	reset: () => void;
}

interface Registry {
	parts: SavePart[];
	put: ( id: string, part: SavePart ) => void;
	drop: ( id: string ) => void;
}

const SavingContext = createContext< Registry >( {
	parts: [],
	put: () => undefined,
	drop: () => undefined,
} );

/**
 * Gives a part of the page to the save bar.
 *
 * @param id   Identifier of the part.
 * @param part Its state and how to save it.
 */
export function useSavePart( id: string, part: SavePart ): void {
	const { put, drop } = useContext( SavingContext );
	const latest = useRef( part );
	const { name, section, order, changes, problem } = part;

	useEffect( () => {
		latest.current = part;
	} );
	useEffect( () => {
		put( id, {
			name,
			section,
			order,
			changes,
			problem,
			save: () => latest.current.save(),
			reset: () => latest.current.reset(),
		} );
	}, [ id, name, section, order, changes, problem, put ] );
	useEffect( () => () => drop( id ), [ id, drop ] );
}

/** Sections with unsaved changes. */
export function useChangedSections(): SectionId[] {
	const { parts } = useContext( SavingContext );
	return SECTIONS.filter( ( id ) =>
		parts.some( ( part ) => part.section === id && part.changes > 0 )
	);
}

/**
 * Holds the parts of the page that can be saved.
 *
 * @param root0
 * @param root0.children
 */
export function SavingProvider( { children }: { children: ReactNode } ) {
	const [ byId, setById ] = useState< Record< string, SavePart > >( {} );
	const put = useCallback(
		( id: string, part: SavePart ) =>
			setById( ( current ) => ( { ...current, [ id ]: part } ) ),
		[]
	);
	const drop = useCallback(
		( id: string ) =>
			setById( ( current ) => {
				const next = { ...current };
				delete next[ id ];
				return next;
			} ),
		[]
	);
	const registry = useMemo(
		() => ( {
			parts: Object.values( byId ).sort(
				( a, b ) =>
					SECTIONS.indexOf( a.section ) -
						SECTIONS.indexOf( b.section ) ||
					( a.order ?? 0 ) - ( b.order ?? 0 )
			),
			put,
			drop,
		} ),
		[ byId, put, drop ]
	);
	return (
		<SavingContext.Provider value={ registry }>
			{ children }
		</SavingContext.Provider>
	);
}

interface Failure {
	saved: string[];
	failed: Array< { name: string; message: string } >;
}

/**
 * The form of the page: its content, and one bar at the bottom that counts
 * the changes and saves them all. Each part goes through its own route, one
 * after the other: when one fails, the others are saved and the bar says
 * which is which.
 *
 * @param root0
 * @param root0.section  Section shown.
 * @param root0.onOpen   Opens a section.
 * @param root0.onDone   Called once the bar is gone, to place the focus.
 * @param root0.children
 */
export function SaveForm( {
	section,
	onOpen,
	onDone,
	children,
}: {
	section: SectionId;
	onOpen: ( id: SectionId ) => void;
	onDone: () => void;
	children: ReactNode;
} ) {
	const toast = useToast();
	const { parts } = useContext( SavingContext );
	const [ saving, setSaving ] = useState( false );
	const [ failure, setFailure ] = useState< Failure | null >( null );

	const waiting = parts.filter( ( part ) => part.changes > 0 );
	const count = waiting.reduce( ( sum, part ) => sum + part.changes, 0 );
	const blocked = waiting.find( ( part ) => part.problem !== null );
	useLeaveWarning( count > 0 );

	// The bar goes away with the button that had the focus.
	const leaving = useRef( false );
	useEffect( () => {
		if ( count === 0 && leaving.current ) {
			leaving.current = false;
			setFailure( null );
			onDone();
		}
	}, [ count, onDone ] );

	const discard = useDiscardGuard( count > 0, () => {
		leaving.current = true;
		waiting.forEach( ( part ) => part.reset() );
	} );

	const save = async () => {
		if ( saving || waiting.length === 0 || blocked ) {
			return;
		}
		setSaving( true );
		setFailure( null );
		const result: Failure = { saved: [], failed: [] };
		for ( const part of waiting ) {
			try {
				await part.save();
				result.saved.push( part.name );
			} catch ( error ) {
				result.failed.push( {
					name: part.name,
					message: errorMessage(
						error,
						__( 'The settings could not be saved.', 'sortcapy' )
					),
				} );
			}
		}
		setSaving( false );
		if ( result.failed.length > 0 ) {
			setFailure( result );
			return;
		}
		leaving.current = true;
		toast( { title: __( 'Settings saved.', 'sortcapy' ) } );
	};

	const countText = sprintf(
		/* translators: %d: number of settings. */
		_n( '%d unsaved change', '%d unsaved changes', count, 'sortcapy' ),
		count
	);

	return (
		<form
			noValidate
			// A field that gets the focus scrolls above the bar, not under it.
			className="sc:flex sc:flex-col sc:gap-6 sc:[&_:is(a,button,input)]:scroll-mb-36"
			aria-busy={ saving }
			onSubmit={ ( event ) => {
				event.preventDefault();
				void save();
			} }
		>
			{ children }
			<span role="status" className="sc:sr-only">
				{ count > 0 && countText }
			</span>
			{ count > 0 && (
				<div
					role="group"
					aria-label={ __( 'Unsaved changes', 'sortcapy' ) }
					className="sc:sticky sc:bottom-3 sc:z-10 sc:flex sc:flex-col sc:gap-3 sc:rounded-xl sc:border sc:bg-card sc:p-3 sc:shadow-lg"
					data-testid="sortcapy-save-bar"
				>
					{ failure && <SaveFailure failure={ failure } /> }
					<div className="sc:flex sc:flex-wrap sc:items-center sc:gap-x-4 sc:gap-y-2">
						<div className="sc:flex sc:min-w-0 sc:flex-1 sc:basis-52 sc:flex-col sc:gap-0.5 sc:text-sm">
							<span className="sc:font-medium">
								{ countText }
							</span>
							{ blocked ? (
								<span className="sc:text-destructive">
									{ sprintf(
										/* translators: 1: name of a group of settings, 2: what is wrong in it. */
										__( '%1$s: %2$s', 'sortcapy' ),
										blocked.name,
										blocked.problem ?? ''
									) }{ ' ' }
									{ blocked.section !== section && (
										<button
											type="button"
											className="sc:min-h-6 sc:cursor-pointer sc:border-0 sc:bg-transparent sc:p-0 sc:text-sm sc:text-primary sc:underline sc:underline-offset-4"
											onClick={ () =>
												onOpen( blocked.section )
											}
										>
											{ __( 'Show it', 'sortcapy' ) }
										</button>
									) }
								</span>
							) : (
								<span className="sc:text-muted-foreground">
									{ waiting
										.map( ( part ) => part.name )
										.join( ', ' ) }
								</span>
							) }
						</div>
						<div className="sc:flex sc:gap-2">
							<Button
								type="button"
								variant="ghost"
								className="sc:max-sm:h-11"
								disabled={ saving }
								onClick={ discard.close }
							>
								{ __( 'Discard', 'sortcapy' ) }
							</Button>
							<Button
								type="submit"
								className="sc:max-sm:h-11"
								// Not disabled while saving: it keeps the focus.
								aria-disabled={ saving }
								disabled={ blocked !== undefined }
							>
								{ saving && (
									<Loader2
										className="sc:animate-spin"
										aria-hidden="true"
									/>
								) }
								{ __( 'Save', 'sortcapy' ) }
							</Button>
						</div>
					</div>
				</div>
			) }
			{ discard.question }
		</form>
	);
}

function SaveFailure( { failure }: { failure: Failure } ) {
	return (
		<Alert variant="destructive" data-testid="sortcapy-save-error">
			<CircleAlert aria-hidden="true" />
			<AlertTitle>
				{ sprintf(
					/* translators: %s: names of groups of settings. */
					__( 'Not saved: %s', 'sortcapy' ),
					failure.failed.map( ( item ) => item.name ).join( ', ' )
				) }
			</AlertTitle>
			<AlertDescription>
				{ failure.failed.map( ( item ) => (
					<p key={ item.name }>{ item.message }</p>
				) ) }
				{ failure.saved.length > 0 && (
					<p>
						{ sprintf(
							/* translators: %s: names of groups of settings. */
							__( 'Saved: %s', 'sortcapy' ),
							failure.saved.join( ', ' )
						) }
					</p>
				) }
			</AlertDescription>
		</Alert>
	);
}
