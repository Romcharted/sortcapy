/**
 * External dependencies
 */
import { useEffect, useMemo, useState } from 'react';
import type { ColumnDef, PaginationState } from '@tanstack/react-table';
import { CircleAlert, ExternalLink, Loader2 } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, _n, _x, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	fetchNetworkSites,
	type NetworkSite,
	type NetworkSitesResponse,
} from '@/api/network';
import { DataTable } from '@/components/DataTable';
import { ScreenTitle } from '@/components/brand/ScreenTitle';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { errorMessage } from '@/lib/errors';
import { formatCost, formatNumber } from '@/lib/format';
import { NetworkBulkTab } from '@/screens/network/NetworkBulkTab';
import { NetworkKeyTab } from '@/screens/network/NetworkKeyTab';

/** Sites per page. */
export const NETWORK_PAGE_SIZE = 50;

type State =
	| { status: 'loading' }
	| { status: 'error'; message: string }
	| { status: 'success'; data: NetworkSitesResponse };

/**
 * What a site uses to classify, in a few words.
 *
 * @param site Site row.
 */
export function providerText( site: NetworkSite ): string {
	if ( ! site.provider ) {
		// Network-active, no request yet: the site sets itself up on its
		// first visit (Installer::maybe_install()).
		return site.active
			? __( 'Set up on its first visit', 'sortcapy' )
			: '—';
	}
	if ( site.demo ) {
		return __( 'Demo mode', 'sortcapy' );
	}
	if ( site.key_source === 'connector' ) {
		return site.provider.label;
	}
	if ( ! site.has_key ) {
		return __( 'No key', 'sortcapy' );
	}
	if ( site.network_key ) {
		return sprintf(
			/* translators: %s: provider name, such as OpenRouter. */
			__( '%s (key in wp-config.php)', 'sortcapy' ),
			site.provider.label
		);
	}
	if ( site.key_source === 'network' ) {
		return sprintf(
			/* translators: %s: provider name, such as OpenRouter. */
			__( '%s (network key)', 'sortcapy' ),
			site.provider.label
		);
	}
	return sprintf(
		/* translators: %s: provider name, such as OpenRouter. */
		__( '%s (own key)', 'sortcapy' ),
		site.provider.label
	);
}

/** The tabs of the network screen. */
const TABS = [ 'sites', 'key', 'bulk' ] as const;
type Tab = ( typeof TABS )[ number ];

/**
 * The tab named in the address (`&tab=key`), so a link or a reload opens it.
 */
function initialTab(): Tab {
	const tab = new URLSearchParams( window.location.search ).get( 'tab' );
	return TABS.find( ( item ) => item === tab ) ?? 'sites';
}

/**
 * Network Admin > SortCapy, for super admins: the sites, the network key
 * and bulk processing on several sites. Each site keeps its own settings,
 * Sources and data.
 */
export function NetworkScreen() {
	const [ tab, setTab ] = useState< Tab >( initialTab );

	return (
		<div className="sc:flex sc:max-w-6xl sc:flex-col sc:gap-6 sc:py-4">
			<header className="sc:flex sc:flex-col sc:gap-1">
				<ScreenTitle>
					{ __( 'SortCapy on the network', 'sortcapy' ) }
				</ScreenTitle>
				<p className="sc:text-muted-foreground">
					{ __(
						'Each site keeps its own settings, Sources and data. From here, see every site, give the sites a network key, and clean up existing content on several sites at once.',
						'sortcapy'
					) }
				</p>
			</header>

			<Tabs
				value={ tab }
				onValueChange={ ( value ) => {
					const next = TABS.find( ( item ) => item === value );
					if ( ! next ) {
						return;
					}
					setTab( next );
					const url = new URL( window.location.href );
					url.searchParams.set( 'tab', next );
					window.history.replaceState( null, '', url.toString() );
				} }
			>
				<TabsList>
					<TabsTrigger value="sites">
						{ __( 'Sites', 'sortcapy' ) }
					</TabsTrigger>
					<TabsTrigger value="key">
						{ __( 'Network key', 'sortcapy' ) }
					</TabsTrigger>
					<TabsTrigger value="bulk">
						{ __( 'Bulk', 'sortcapy' ) }
					</TabsTrigger>
				</TabsList>
				<TabsContent value="sites" className="sc:pt-4">
					<NetworkSitesTab />
				</TabsContent>
				<TabsContent value="key" className="sc:pt-4">
					<NetworkKeyTab />
				</TabsContent>
				<TabsContent value="bulk" className="sc:pt-4">
					<NetworkBulkTab />
				</TabsContent>
			</Tabs>
		</div>
	);
}

/**
 * One row per site, read-only; the link opens the site's SortCapy.
 */
function NetworkSitesTab() {
	const [ state, setState ] = useState< State >( { status: 'loading' } );
	const [ pagination, setPagination ] = useState< PaginationState >( {
		pageIndex: 0,
		pageSize: NETWORK_PAGE_SIZE,
	} );
	const [ search, setSearch ] = useState( '' );
	const [ query, setQuery ] = useState( '' );

	useEffect( () => {
		let cancelled = false;
		setState( { status: 'loading' } );
		fetchNetworkSites( {
			page: pagination.pageIndex + 1,
			per_page: pagination.pageSize,
			search: query,
		} )
			.then( ( data ) => {
				if ( ! cancelled ) {
					setState( { status: 'success', data } );
				}
			} )
			.catch( ( error: unknown ) => {
				if ( ! cancelled ) {
					setState( {
						status: 'error',
						message: errorMessage(
							error,
							__( 'The sites could not be loaded.', 'sortcapy' )
						),
					} );
				}
			} );
		return () => {
			cancelled = true;
		};
	}, [ pagination.pageIndex, pagination.pageSize, query ] );

	const days = state.status === 'success' ? state.data.days : 30;
	const columns = useMemo< ColumnDef< NetworkSite >[] >(
		() => [
			{
				accessorKey: 'name',
				header: __( 'Site', 'sortcapy' ),
				enableSorting: false,
				cell: ( { row } ) => (
					<div className="sc:flex sc:flex-col">
						<span className="sc:font-medium">
							{ row.original.name || row.original.url }
						</span>
						<a
							href={ row.original.url }
							className="sc:text-xs sc:text-muted-foreground"
						>
							{ row.original.url }
						</a>
					</div>
				),
			},
			{
				accessorKey: 'active',
				header: __( 'SortCapy', 'sortcapy' ),
				enableSorting: false,
				cell: ( { row } ) =>
					row.original.active ? (
						<Badge variant="secondary">
							{ _x( 'Active', 'plugin state', 'sortcapy' ) }
						</Badge>
					) : (
						<Badge variant="outline">
							{ _x( 'Not active', 'plugin state', 'sortcapy' ) }
						</Badge>
					),
			},
			{
				id: 'provider',
				header: __( 'Provider', 'sortcapy' ),
				enableSorting: false,
				cell: ( { row } ) => providerText( row.original ),
			},
			{
				accessorKey: 'sources',
				header: __( 'Sources in use', 'sortcapy' ),
				enableSorting: false,
				cell: ( { row } ) =>
					row.original.installed
						? formatNumber( row.original.sources )
						: '—',
			},
			{
				accessorKey: 'decisions',
				header: sprintf(
					/* translators: %d: number of days. */
					_n(
						'Decisions (%d day)',
						'Decisions (%d days)',
						days,
						'sortcapy'
					),
					days
				),
				enableSorting: false,
				cell: ( { row } ) =>
					row.original.installed
						? formatNumber( row.original.decisions )
						: '—',
			},
			{
				accessorKey: 'to_review',
				header: __( 'To review', 'sortcapy' ),
				enableSorting: false,
				cell: ( { row } ) =>
					row.original.installed
						? formatNumber( row.original.to_review )
						: '—',
			},
			{
				accessorKey: 'cost_nanos',
				header: sprintf(
					/* translators: %d: number of days. */
					_n( 'Cost (%d day)', 'Cost (%d days)', days, 'sortcapy' ),
					days
				),
				enableSorting: false,
				cell: ( { row } ) =>
					row.original.installed
						? formatCost( row.original.cost_nanos )
						: '—',
			},
			{
				id: 'open',
				header: () => (
					<span className="sc:sr-only">
						{ __( 'Actions', 'sortcapy' ) }
					</span>
				),
				enableSorting: false,
				cell: ( { row } ) =>
					row.original.active ? (
						<a
							href={ row.original.admin_url }
							className="sc:inline-flex sc:items-center sc:gap-1 sc:whitespace-nowrap"
						>
							{ __( 'Open SortCapy', 'sortcapy' ) }
							<ExternalLink
								aria-hidden="true"
								className="sc:size-3.5"
							/>
						</a>
					) : null,
			},
		],
		[ days ]
	);

	return (
		<div className="sc:flex sc:flex-col sc:gap-6">
			<p className="sc:text-muted-foreground">
				{ __(
					'This tab only reads the sites: open a site’s SortCapy to change anything there.',
					'sortcapy'
				) }
			</p>

			<form
				role="search"
				className="sc:flex sc:max-w-md sc:items-center sc:gap-2"
				onSubmit={ ( event ) => {
					event.preventDefault();
					setPagination( ( previous ) => ( {
						...previous,
						pageIndex: 0,
					} ) );
					setQuery( search.trim() );
				} }
			>
				<Input
					type="search"
					value={ search }
					onChange={ ( event ) => setSearch( event.target.value ) }
					placeholder={ __( 'Site address', 'sortcapy' ) }
					aria-label={ __( 'Search sites', 'sortcapy' ) }
				/>
				<Button type="submit" variant="outline">
					{ __( 'Search sites', 'sortcapy' ) }
				</Button>
			</form>

			{ state.status === 'error' && (
				<Alert variant="destructive" className="sc:max-w-2xl">
					<CircleAlert aria-hidden="true" />
					<AlertDescription>{ state.message }</AlertDescription>
				</Alert>
			) }

			{ state.status === 'loading' && (
				<p className="sc:flex sc:items-center sc:gap-2 sc:text-muted-foreground">
					<Loader2
						aria-hidden="true"
						className="sc:size-4 sc:animate-spin"
					/>
					{ __( 'Loading the sites…', 'sortcapy' ) }
				</p>
			) }

			{ state.status === 'success' && (
				<DataTable
					label={ __( 'Sites of the network', 'sortcapy' ) }
					columns={ columns }
					data={ state.data.sites }
					getRowId={ ( site ) => String( site.id ) }
					manualPagination
					pagination={ pagination }
					onPaginationChange={ setPagination }
					rowCount={ state.data.total }
					pageSizeOptions={ [ NETWORK_PAGE_SIZE ] }
					emptyMessage={ __( 'No site matches.', 'sortcapy' ) }
				/>
			) }
		</div>
	);
}
