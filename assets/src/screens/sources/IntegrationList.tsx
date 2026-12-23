/**
 * External dependencies
 */
import { useEffect, useMemo, useState } from 'react';
import { LayoutGrid, List, Search } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, _x, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { SourceGroup, SourceInfo } from '@/api/sources';
import { WithIllustration } from '@/components/brand/Illustration';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
	Select,
	SelectContent,
	SelectItem,
	SelectTrigger,
	SelectValue,
} from '@/components/ui/select';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { setUrlParams, urlParam } from '@/lib/url';
import { IntegrationItem } from './IntegrationItem';
import {
	KINDS,
	NO_FILTER,
	STATUSES,
	kindLabel,
	kindOf,
	listIntegrations,
	statusOf,
	type Filters,
	type Status,
} from './integrations';
import { useUsage } from './usage';

/** Radix refuses an empty value: this one stands for "no filter". */
const ALL = 'all';

type View = 'grid' | 'list';

/** The view each person chose, kept in their browser. */
export const VIEW_KEY = 'sortcapy-integrations-view';

function savedView(): View {
	try {
		return window.localStorage.getItem( VIEW_KEY ) === 'list'
			? 'list'
			: 'grid';
	} catch {
		return 'grid';
	}
}

/**
 * The filters named in the address. An anchor (#forms), as the setup
 * assistant writes it, stands for a kind.
 */
function initialFilters(): Filters {
	const kind = urlParam( 'kind' ) || window.location.hash.slice( 1 );
	return {
		search: urlParam( 'search' ),
		status:
			STATUSES.find( ( value ) => value === urlParam( 'status' ) ) ?? '',
		kind: KINDS.find( ( value ) => value === kind ) ?? '',
	};
}

function statusesOf( sources: SourceInfo[] ): Record< string, Status > {
	return Object.fromEntries(
		sources.map( ( source ) => [ source.id, statusOf( source ) ] )
	);
}

/**
 * Every integration, active first: search, filters kept in the address, grid
 * or list.
 *
 * @param props            Props.
 * @param props.sources    Integrations.
 * @param props.canInstall Whether the user may install plugins.
 * @param props.focus      Integration whose page was just left.
 * @param props.onOpen     Opens the page of an integration.
 * @param props.onCreate   Opens the form of a custom integration.
 * @param props.onChange   Called with an integration once changed.
 * @param props.onDeleted  Called once a custom integration is deleted.
 */
export function IntegrationList( {
	sources,
	canInstall,
	focus,
	onOpen,
	onCreate,
	onChange,
	onDeleted,
}: {
	sources: SourceInfo[];
	canInstall: boolean;
	focus: string;
	onOpen: ( id: string ) => void;
	onCreate: () => void;
	onChange: ( source: SourceInfo ) => void;
	onDeleted: ( id: string ) => void;
} ) {
	const [ filters, setFilters ] = useState( initialFilters );
	const [ statuses, setStatuses ] = useState( () => statusesOf( sources ) );
	const [ view, setView ] = useState( savedView );
	const usage = useUsage();

	// The way back from a page: focus returns to the button that opened it.
	useEffect( () => {
		if ( focus ) {
			document
				.querySelector< HTMLElement >(
					`#sortcapy-root [data-configure="${ focus }"]`
				)
				?.focus();
		}
	}, [ focus ] );

	const change = ( values: Partial< Filters > ) => {
		const next = { ...filters, ...values };
		if ( window.location.hash ) {
			window.history.replaceState(
				null,
				'',
				window.location.pathname + window.location.search
			);
		}
		setFilters( next );
		setStatuses( statusesOf( sources ) );
		setUrlParams( { ...next } );
	};
	const changeView = ( value: string ) => {
		const next: View = value === 'list' ? 'list' : 'grid';
		setView( next );
		try {
			window.localStorage.setItem( VIEW_KEY, next );
		} catch {
			// Storage refused: the view lasts until the page is left.
		}
	};

	const { shown, hidden } = useMemo(
		() => listIntegrations( sources, filters, statuses ),
		[ sources, filters, statuses ]
	);
	const kinds = KINDS.filter( ( kind ) =>
		sources.some( ( source ) => kindOf( source ) === kind )
	);
	const filtered = Object.values( filters ).some( Boolean );
	const row = view === 'list';

	return (
		<div className="sc:flex sc:flex-col sc:gap-4">
			<div
				className="sc:flex sc:flex-wrap sc:items-center sc:gap-3"
				role="search"
				aria-label={ __( 'Filter the integrations', 'sortcapy' ) }
			>
				<div className="sc:relative sc:w-56 sc:max-sm:w-full">
					<Search
						className="sc:pointer-events-none sc:absolute sc:top-1/2 sc:left-2.5 sc:size-4 sc:-translate-y-1/2 sc:text-muted-foreground"
						aria-hidden="true"
					/>
					<Input
						type="search"
						value={ filters.search }
						onChange={ ( event ) =>
							change( { search: event.target.value } )
						}
						placeholder={ __( 'Search…', 'sortcapy' ) }
						aria-label={ __( 'Search an integration', 'sortcapy' ) }
						className="sc:pl-8 sc:max-sm:h-11"
						data-testid="sortcapy-integrations-search"
					/>
				</div>
				<ToggleGroup
					value={ filters.status || ALL }
					onValueChange={ ( value ) =>
						change( {
							status: value === ALL ? '' : ( value as Status ),
						} )
					}
					aria-label={ __( 'State', 'sortcapy' ) }
					className="sc:max-sm:w-full sc:max-sm:*:flex-1"
				>
					<ToggleGroupItem value={ ALL }>
						{ __( 'All', 'sortcapy' ) }
					</ToggleGroupItem>
					<ToggleGroupItem value="on">
						{ _x( 'On', 'integration', 'sortcapy' ) }
					</ToggleGroupItem>
					<ToggleGroupItem value="off">
						{ _x( 'Off', 'integration', 'sortcapy' ) }
					</ToggleGroupItem>
					<ToggleGroupItem value="missing">
						{ __( 'Not installed', 'sortcapy' ) }
					</ToggleGroupItem>
				</ToggleGroup>
				<Select
					value={ filters.kind || ALL }
					onValueChange={ ( value ) =>
						change( {
							kind: value === ALL ? '' : ( value as SourceGroup ),
						} )
					}
				>
					<SelectTrigger
						aria-label={ __( 'Kind', 'sortcapy' ) }
						className="sc:w-56 sc:max-sm:w-auto sc:max-sm:min-w-0 sc:max-sm:flex-1 sc:max-sm:data-[size=default]:h-11"
						data-testid="sortcapy-integrations-kind"
					>
						<SelectValue />
					</SelectTrigger>
					<SelectContent>
						<SelectItem value={ ALL }>
							{ __( 'All kinds', 'sortcapy' ) }
						</SelectItem>
						{ KINDS.filter(
							( kind ) =>
								kinds.includes( kind ) || kind === filters.kind
						).map( ( kind ) => (
							<SelectItem key={ kind } value={ kind }>
								{ kindLabel( kind ) }
							</SelectItem>
						) ) }
					</SelectContent>
				</Select>
				<ToggleGroup
					value={ view }
					onValueChange={ changeView }
					aria-label={ __( 'View', 'sortcapy' ) }
					className="sc:sm:ml-auto"
				>
					<ToggleGroupItem
						value="grid"
						aria-label={ __( 'Grid', 'sortcapy' ) }
						title={ __( 'Grid', 'sortcapy' ) }
						className="sc:max-sm:w-10"
					>
						<LayoutGrid aria-hidden="true" />
					</ToggleGroupItem>
					<ToggleGroupItem
						value="list"
						aria-label={ __( 'List', 'sortcapy' ) }
						title={ __( 'List', 'sortcapy' ) }
						className="sc:max-sm:w-10"
					>
						<List aria-hidden="true" />
					</ToggleGroupItem>
				</ToggleGroup>
			</div>

			<p className="sc:sr-only" aria-live="polite">
				{ sprintf(
					/* translators: %d: number of integrations. */
					_n(
						'%d integration',
						'%d integrations',
						shown.length,
						'sortcapy'
					),
					shown.length
				) }
			</p>

			{ shown.length > 0 ? (
				<ul
					aria-label={ __( 'Integrations', 'sortcapy' ) }
					data-view={ view }
					className={
						row
							? 'sc:m-0 sc:flex sc:list-none sc:flex-col sc:overflow-hidden sc:rounded-xl sc:border sc:bg-card sc:p-0'
							: 'sc:m-0 sc:grid sc:list-none sc:gap-4 sc:p-0 sc:sm:grid-cols-2 sc:xl:grid-cols-3'
					}
				>
					{ shown.map( ( source ) => (
						<IntegrationItem
							key={ source.id }
							source={ source }
							row={ row }
							usage={ usage }
							canInstall={ canInstall }
							onOpen={ onOpen }
							onChange={ onChange }
							onDeleted={ onDeleted }
						/>
					) ) }
				</ul>
			) : (
				<NoMatch
					filters={ filters }
					filtered={ filtered }
					onClear={ () => change( NO_FILTER ) }
					onCreate={ onCreate }
				/>
			) }

			{ hidden > 0 && (
				<p className="sc:m-0 sc:flex sc:flex-wrap sc:items-center sc:gap-x-2 sc:text-sm sc:text-muted-foreground">
					{ sprintf(
						/* translators: %d: number of integrations. */
						_n(
							'%d more integration needs a plugin this site does not have.',
							'%d more integrations need a plugin this site does not have.',
							hidden,
							'sortcapy'
						),
						hidden
					) }
					<Button
						type="button"
						variant="link"
						size="sm"
						className="sc:cursor-pointer sc:px-0 sc:max-sm:h-11"
						onClick={ () => change( { status: 'missing' } ) }
					>
						{ __( 'Show them', 'sortcapy' ) }
					</Button>
				</p>
			) }
		</div>
	);
}

/**
 * Nothing to list: say why, and offer the way out.
 *
 * @param props          Props.
 * @param props.filters  Filters.
 * @param props.filtered Whether one is set.
 * @param props.onClear
 * @param props.onCreate
 */
function NoMatch( {
	filters,
	filtered,
	onClear,
	onCreate,
}: {
	filters: Filters;
	filtered: boolean;
	onClear: () => void;
	onCreate: () => void;
} ) {
	let text: string = __( 'No integration matches.', 'sortcapy' );
	if ( filters.status === 'on' && ! filters.search && ! filters.kind ) {
		text = __(
			'No integration is on: SortCapy sorts nothing yet.',
			'sortcapy'
		);
	} else if ( filters.kind === 'custom' && ! filters.search ) {
		text = __(
			'No custom integration here. Create one to sort a text sent by Zapier, Make, n8n or your code.',
			'sortcapy'
		);
	}
	return (
		<div
			className="sc:rounded-xl sc:border sc:bg-card sc:p-6"
			data-testid="sortcapy-integrations-empty"
		>
			<WithIllustration name="review-empty">
				<div className="sc:flex sc:flex-col sc:items-start sc:gap-3">
					<p className="sc:m-0 sc:text-sm">{ text }</p>
					<div className="sc:flex sc:flex-wrap sc:gap-2">
						{ filters.kind === 'custom' && (
							<Button
								type="button"
								size="sm"
								className="sc:max-sm:h-11"
								onClick={ onCreate }
							>
								{ __( 'Create an integration', 'sortcapy' ) }
							</Button>
						) }
						{ filtered && (
							<Button
								type="button"
								size="sm"
								variant="outline"
								className="sc:max-sm:h-11"
								onClick={ onClear }
							>
								{ __( 'Clear the filters', 'sortcapy' ) }
							</Button>
						) }
					</div>
				</div>
			</WithIllustration>
		</div>
	);
}
