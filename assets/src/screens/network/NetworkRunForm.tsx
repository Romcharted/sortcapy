/**
 * External dependencies
 */
import { useEffect, useId, useMemo, useState } from 'react';
import type { ColumnDef } from '@tanstack/react-table';
import { Calculator, CircleAlert, Loader2 } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	PER_REQUEST_CHOICES,
	type BulkSelection,
	type BulkSource,
} from '@/api/jobs';
import {
	createNetworkRun,
	fetchNetworkSites,
	type NetworkRun,
	type NetworkSite,
} from '@/api/network';
import { DataTable } from '@/components/DataTable';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
	Card,
	CardContent,
	CardDescription,
	CardFooter,
	CardHeader,
	CardTitle,
} from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
	Select,
	SelectContent,
	SelectItem,
	SelectTrigger,
	SelectValue,
} from '@/components/ui/select';
import { errorMessage } from '@/lib/errors';
import { perRequestLabel } from '@/screens/bulk/NewJobForm';

/**
 * Why a site cannot take part in a run, or null when it can.
 *
 * @param site Site row.
 */
export function siteRefusal( site: NetworkSite ): string | null {
	if ( ! site.active || ! site.installed ) {
		return __( 'SortCapy is not set up on this site', 'sortcapy' );
	}
	if ( site.demo ) {
		return __( 'Demo mode', 'sortcapy' );
	}
	if ( site.key_source === 'connector' ) {
		return __( 'Uses the WordPress AI connector', 'sortcapy' );
	}
	if ( site.key_source === 'none' || ! site.has_key ) {
		return __( 'No key', 'sortcapy' );
	}
	return null;
}

/**
 * Whether a site is chosen at first: those that use the network key or the
 * wp-config.php constant. A site with its own key is left out, since its
 * owner pays: the super admin adds it knowingly.
 *
 * @param site Site row.
 */
export function chosenByDefault( site: NetworkSite ): boolean {
	return (
		siteRefusal( site ) === null &&
		( site.key_source === 'network' || site.key_source === 'constant' )
	);
}

/**
 * Picks a Source, a selection and the sites, then estimates the run.
 *
 * @param props           Props.
 * @param props.sources   Sources that can be cleaned up in bulk.
 * @param props.maxSites  Most sites in one run.
 * @param props.onCreated Called with the new run.
 */
export function NetworkRunForm( {
	sources,
	maxSites,
	onCreated,
}: {
	sources: BulkSource[];
	maxSites: number;
	onCreated: ( run: NetworkRun ) => void;
} ) {
	const id = useId();
	const first = sources[ 0 ];
	const [ selection, setSelection ] = useState< BulkSelection >( {
		source: first?.id ?? '',
		status: first?.statuses[ 0 ]?.value ?? '',
		after: '',
		before: '',
		unclassified: true,
		per_request: PER_REQUEST_CHOICES[ 0 ],
	} );
	const [ sites, setSites ] = useState< NetworkSite[] | null >( null );
	const [ chosen, setChosen ] = useState< Set< number > >( new Set() );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState< string | null >( null );

	useEffect( () => {
		let cancelled = false;
		fetchNetworkSites( { page: 1, per_page: maxSites } )
			.then( ( data ) => {
				if ( cancelled ) {
					return;
				}
				setSites( data.sites );
				setChosen(
					new Set(
						data.sites
							.filter( chosenByDefault )
							.map( ( site ) => site.id )
					)
				);
			} )
			.catch( ( failure: unknown ) => {
				if ( ! cancelled ) {
					setError(
						errorMessage(
							failure,
							__( 'The sites could not be loaded.', 'sortcapy' )
						)
					);
				}
			} );
		return () => {
			cancelled = true;
		};
	}, [ maxSites ] );

	const toggle = ( site: number, on: boolean ) =>
		setChosen( ( current ) => {
			const next = new Set( current );
			if ( on ) {
				next.add( site );
			} else {
				next.delete( site );
			}
			return next;
		} );

	const columns = useMemo< ColumnDef< NetworkSite >[] >(
		() => [
			{
				id: 'pick',
				header: () => (
					<span className="sc:sr-only">
						{ __( 'Include', 'sortcapy' ) }
					</span>
				),
				enableSorting: false,
				cell: ( { row } ) => {
					const site = row.original;
					return (
						<Checkbox
							checked={ chosen.has( site.id ) }
							disabled={ siteRefusal( site ) !== null }
							onCheckedChange={ ( checked ) =>
								toggle( site.id, checked === true )
							}
							aria-label={ sprintf(
								/* translators: %s: site name. */
								__( 'Include %s', 'sortcapy' ),
								site.name || site.url
							) }
						/>
					);
				},
			},
			{
				accessorKey: 'name',
				header: __( 'Site', 'sortcapy' ),
				enableSorting: false,
				cell: ( { row } ) => (
					<div className="sc:flex sc:flex-col">
						<span className="sc:font-medium">
							{ row.original.name || row.original.url }
						</span>
						<span className="sc:text-xs sc:text-muted-foreground">
							{ row.original.url }
						</span>
					</div>
				),
			},
			{
				id: 'key',
				header: __( 'Key', 'sortcapy' ),
				enableSorting: false,
				cell: ( { row } ) => {
					const refusal = siteRefusal( row.original );
					if ( refusal ) {
						return (
							<span className="sc:text-muted-foreground">
								{ refusal }
							</span>
						);
					}
					switch ( row.original.key_source ) {
						case 'network':
							return __( 'Network key', 'sortcapy' );
						case 'constant':
							return __( 'wp-config.php', 'sortcapy' );
						default:
							return (
								<Badge variant="outline">
									{ __(
										'Own key: its owner pays',
										'sortcapy'
									) }
								</Badge>
							);
					}
				},
			},
		],
		[ chosen ]
	);

	if ( ! first ) {
		return (
			<Alert>
				<CircleAlert aria-hidden="true" />
				<AlertDescription>
					{ __(
						'No source can be cleaned up in bulk from here.',
						'sortcapy'
					) }
				</AlertDescription>
			</Alert>
		);
	}

	const change = ( next: Partial< BulkSelection > ) =>
		setSelection( ( current ) => ( { ...current, ...next } ) );
	const source = sources.find( ( item ) => item.id === selection.source );
	const ownKeys = ( sites ?? [] ).filter(
		( site ) => chosen.has( site.id ) && site.key_source === 'database'
	).length;

	const estimate = async () => {
		setBusy( true );
		setError( null );
		try {
			onCreated(
				await createNetworkRun( {
					...selection,
					sites: [ ...chosen ],
				} )
			);
		} catch ( failure ) {
			setError(
				errorMessage(
					failure,
					__( 'The estimate could not be started.', 'sortcapy' )
				)
			);
		} finally {
			setBusy( false );
		}
	};

	return (
		<Card data-testid="sortcapy-network-run-form">
			<CardHeader>
				<CardTitle>
					{ __(
						'Clean up existing content on several sites',
						'sortcapy'
					) }
				</CardTitle>
				<CardDescription>
					{ __(
						'Each site estimates its own selection with its own plugins, then runs an ordinary job of its own: its data stays on that site. You see the total cost before anything starts.',
						'sortcapy'
					) }
				</CardDescription>
			</CardHeader>
			<CardContent className="sc:flex sc:flex-col sc:gap-4">
				<div className="sc:grid sc:gap-4 sc:sm:grid-cols-2">
					<div className="sc:flex sc:flex-col sc:gap-1.5">
						<Label htmlFor={ `${ id }-source` }>
							{ __( 'Source', 'sortcapy' ) }
						</Label>
						<Select
							value={ selection.source }
							onValueChange={ ( value ) =>
								change( {
									source: value,
									status:
										sources.find(
											( item ) => item.id === value
										)?.statuses[ 0 ]?.value ?? '',
								} )
							}
						>
							<SelectTrigger id={ `${ id }-source` }>
								<SelectValue />
							</SelectTrigger>
							<SelectContent>
								{ sources.map( ( item ) => (
									<SelectItem
										key={ item.id }
										value={ item.id }
									>
										{ item.label }
									</SelectItem>
								) ) }
							</SelectContent>
						</Select>
					</div>
					<div className="sc:flex sc:flex-col sc:gap-1.5">
						<Label htmlFor={ `${ id }-status` }>
							{ __( 'Which items', 'sortcapy' ) }
						</Label>
						<Select
							value={ selection.status }
							onValueChange={ ( value ) =>
								change( { status: value } )
							}
						>
							<SelectTrigger id={ `${ id }-status` }>
								<SelectValue />
							</SelectTrigger>
							<SelectContent>
								{ ( source?.statuses ?? [] ).map( ( item ) => (
									<SelectItem
										key={ item.value }
										value={ item.value }
									>
										{ item.label }
									</SelectItem>
								) ) }
							</SelectContent>
						</Select>
					</div>
					<div className="sc:flex sc:flex-col sc:gap-1.5">
						<Label htmlFor={ `${ id }-after` }>
							{ __( 'From (optional)', 'sortcapy' ) }
						</Label>
						<Input
							id={ `${ id }-after` }
							type="date"
							value={ selection.after }
							onChange={ ( event ) =>
								change( { after: event.target.value } )
							}
						/>
					</div>
					<div className="sc:flex sc:flex-col sc:gap-1.5">
						<Label htmlFor={ `${ id }-before` }>
							{ __( 'To (optional)', 'sortcapy' ) }
						</Label>
						<Input
							id={ `${ id }-before` }
							type="date"
							value={ selection.before }
							onChange={ ( event ) =>
								change( { before: event.target.value } )
							}
						/>
					</div>
					<div className="sc:flex sc:flex-col sc:gap-1.5">
						<Label htmlFor={ `${ id }-per-request` }>
							{ __( 'Items per request', 'sortcapy' ) }
						</Label>
						<Select
							value={ String( selection.per_request ) }
							onValueChange={ ( value ) =>
								change( { per_request: Number( value ) } )
							}
						>
							<SelectTrigger id={ `${ id }-per-request` }>
								<SelectValue />
							</SelectTrigger>
							<SelectContent>
								{ PER_REQUEST_CHOICES.map( ( count ) => (
									<SelectItem
										key={ count }
										value={ String( count ) }
									>
										{ perRequestLabel( count ) }
									</SelectItem>
								) ) }
							</SelectContent>
						</Select>
					</div>
				</div>
				<div className="sc:flex sc:items-center sc:gap-2">
					<Checkbox
						id={ `${ id }-unclassified` }
						checked={ selection.unclassified }
						onCheckedChange={ ( checked ) =>
							change( { unclassified: checked === true } )
						}
					/>
					<Label htmlFor={ `${ id }-unclassified` }>
						{ __(
							'Skip what SortCapy already checked',
							'sortcapy'
						) }
					</Label>
				</div>

				{ sites === null && ! error && (
					<p className="sc:flex sc:items-center sc:gap-2 sc:text-muted-foreground">
						<Loader2
							aria-hidden="true"
							className="sc:size-4 sc:animate-spin"
						/>
						{ __( 'Loading the sites…', 'sortcapy' ) }
					</p>
				) }
				{ sites !== null && (
					<DataTable
						label={ __( 'Sites to clean up', 'sortcapy' ) }
						columns={ columns }
						data={ sites }
						getRowId={ ( site ) => String( site.id ) }
						initialPageSize={ 20 }
						emptyMessage={ __( 'No site.', 'sortcapy' ) }
					/>
				) }

				{ ownKeys > 0 && (
					<Alert data-testid="sortcapy-network-own-keys">
						<CircleAlert aria-hidden="true" />
						<AlertDescription>
							{ sprintf(
								/* translators: %d: number of sites. */
								_n(
									'%d chosen site uses its own key: its owner pays for its part.',
									'%d chosen sites use their own key: their owners pay for their part.',
									ownKeys,
									'sortcapy'
								),
								ownKeys
							) }
						</AlertDescription>
					</Alert>
				) }

				{ error && (
					<Alert variant="destructive" role="alert">
						<CircleAlert aria-hidden="true" />
						<AlertDescription>{ error }</AlertDescription>
					</Alert>
				) }
			</CardContent>
			<CardFooter>
				<Button
					onClick={ () => void estimate() }
					disabled={ busy || chosen.size === 0 || ! source }
				>
					{ busy ? (
						<Loader2
							className="sc:animate-spin"
							aria-hidden="true"
						/>
					) : (
						<Calculator aria-hidden="true" />
					) }
					{ sprintf(
						/* translators: %d: number of sites. */
						_n(
							'Estimate on %d site',
							'Estimate on %d sites',
							chosen.size,
							'sortcapy'
						),
						chosen.size
					) }
				</Button>
			</CardFooter>
		</Card>
	);
}
