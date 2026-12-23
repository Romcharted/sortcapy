/**
 * External dependencies
 */
import { useEffect, useMemo, useRef, useState } from 'react';
import type { ColumnDef } from '@tanstack/react-table';
import {
	CircleAlert,
	ExternalLink,
	Loader2,
	Pause,
	Play,
	CircleStop,
	X,
} from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	isRunMoving,
	operateNetworkRun,
	type NetworkRun,
	type NetworkRunOperation,
	type NetworkRunSite,
	type NetworkRunState,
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
import {
	Dialog,
	DialogClose,
	DialogContent,
	DialogDescription,
	DialogFooter,
	DialogHeader,
	DialogTitle,
} from '@/components/ui/dialog';
import { errorMessage } from '@/lib/errors';
import { formatCost, formatDateTime, formatNumber } from '@/lib/format';
import { RUN_QUEUE_COMMAND, statusLabel } from '@/screens/bulk/labels';

/** Milliseconds between two wake-ups while the run moves. */
export const RUN_TICK_MS = 5000;

/**
 * Label of a run state.
 *
 * @param state State.
 */
export function runStateLabel( state: NetworkRunState ): string {
	switch ( state ) {
		case 'estimating':
			return __( 'Estimating', 'sortcapy' );
		case 'ready':
			return __( 'Ready to start', 'sortcapy' );
		case 'running':
			return __( 'Running', 'sortcapy' );
		case 'paused':
			return __( 'Paused', 'sortcapy' );
		case 'done':
			return __( 'Done', 'sortcapy' );
		default:
			return __( 'Stopped', 'sortcapy' );
	}
}

/**
 * What a site is doing, in a few words.
 *
 * @param site Site row.
 */
export function siteStateText( site: NetworkRunSite ): string {
	if ( site.job ) {
		if ( site.job.stalled ) {
			return __( 'Stalled', 'sortcapy' );
		}
		return statusLabel( site.job.status );
	}
	switch ( site.state ) {
		case 'queued':
			return __( 'Waiting for the site', 'sortcapy' );
		case 'estimated':
			return __( 'Estimated', 'sortcapy' );
		case 'empty':
			return __( 'Nothing to clean up', 'sortcapy' );
		case 'unavailable':
			return __( 'Integration not available on this site', 'sortcapy' );
		case 'busy':
			return __( 'A job is already running for this source', 'sortcapy' );
		case 'starting':
			return __( 'Starting', 'sortcapy' );
		case 'cancelled':
			return __( 'Stopped', 'sortcapy' );
		default:
			return site.error || __( 'Error', 'sortcapy' );
	}
}

/**
 * Follows a network run: estimate per site and in total, then progress,
 * cost and controls. While it moves, it wakes the sites' queues every few
 * seconds; closing the page leaves it to each site's WP-Cron.
 *
 * @param props          Props.
 * @param props.run      Run.
 * @param props.onChange Called with the run after any change.
 */
export function NetworkRunPanel( {
	run,
	onChange,
}: {
	run: NetworkRun;
	onChange: ( run: NetworkRun ) => void;
} ) {
	const [ busy, setBusy ] = useState< NetworkRunOperation | null >( null );
	const [ error, setError ] = useState< string | null >( null );
	const [ confirm, setConfirm ] = useState< 'start' | 'cancel' | null >(
		null
	);
	const latest = useRef( onChange );
	latest.current = onChange;

	const moving = isRunMoving( run );
	useEffect( () => {
		if ( ! moving ) {
			return;
		}
		const timer = window.setInterval( () => {
			operateNetworkRun( run.id, 'tick' )
				.then( ( next ) => latest.current( next ) )
				.catch( () => undefined );
		}, RUN_TICK_MS );
		return () => window.clearInterval( timer );
	}, [ run.id, moving ] );

	const operate = async ( operation: NetworkRunOperation ) => {
		setBusy( operation );
		setError( null );
		try {
			onChange( await operateNetworkRun( run.id, operation ) );
		} catch ( failure ) {
			setError(
				errorMessage(
					failure,
					__( 'The run could not be changed.', 'sortcapy' )
				)
			);
		} finally {
			setBusy( null );
		}
	};

	const columns = useMemo< ColumnDef< NetworkRunSite >[] >(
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
						<span className="sc:text-xs sc:text-muted-foreground">
							{ row.original.url }
						</span>
					</div>
				),
			},
			{
				id: 'state',
				header: __( 'State', 'sortcapy' ),
				enableSorting: false,
				cell: ( { row } ) => (
					<span
						className={
							row.original.state === 'error' ||
							row.original.job?.stalled
								? 'sc:text-destructive'
								: undefined
						}
					>
						{ siteStateText( row.original ) }
						{ row.original.job?.error_message && (
							<span className="sc:block sc:text-xs sc:text-muted-foreground">
								{ row.original.job.error_message }
							</span>
						) }
					</span>
				),
			},
			{
				id: 'items',
				header: __( 'Items', 'sortcapy' ),
				enableSorting: false,
				cell: ( { row } ) =>
					row.original.job
						? sprintf(
								/* translators: 1: items handled, 2: items selected. */
								__( '%1$s of %2$s', 'sortcapy' ),
								formatNumber( row.original.job.handled ),
								formatNumber( row.original.job.total )
							)
						: formatNumber( row.original.count ),
			},
			{
				id: 'cost',
				header: __( 'Cost', 'sortcapy' ),
				enableSorting: false,
				cell: ( { row } ) => {
					const estimate =
						row.original.count > 0
							? sprintf(
									/* translators: 1: low estimate, 2: high estimate. */
									__( '%1$s – %2$s', 'sortcapy' ),
									formatCost( row.original.low_nanos ),
									formatCost( row.original.high_nanos )
								)
							: '—';
					return row.original.job
						? sprintf(
								/* translators: 1: cost spent, 2: estimate. */
								__( '%1$s (estimate %2$s)', 'sortcapy' ),
								formatCost( row.original.job.spent_nanos ),
								estimate
							)
						: estimate;
				},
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
					row.original.job ? (
						<a
							href={ row.original.bulk_url }
							className="sc:inline-flex sc:items-center sc:gap-1 sc:whitespace-nowrap"
						>
							{ __( 'Open the site’s Bulk', 'sortcapy' ) }
							<ExternalLink
								aria-hidden="true"
								className="sc:size-3.5"
							/>
						</a>
					) : null,
			},
		],
		[]
	);

	const { totals } = run;
	const started = run.state !== 'estimating' && run.state !== 'ready';
	const progress = totals.total > 0 ? totals.handled / totals.total : 0;
	const stalled = run.sites.some( ( site ) => site.job?.stalled );

	return (
		<Card data-testid="sortcapy-network-run">
			<CardHeader>
				<CardTitle className="sc:flex sc:items-center sc:gap-2">
					{ sprintf(
						/* translators: %d: number of sites. */
						_n(
							'Network run on %d site',
							'Network run on %d sites',
							totals.sites,
							'sortcapy'
						),
						totals.sites
					) }
					<Badge
						variant="secondary"
						data-testid="sortcapy-network-run-state"
					>
						{ runStateLabel( run.state ) }
					</Badge>
				</CardTitle>
				<CardDescription>
					{ sprintf(
						/* translators: %s: date and time. */
						__( 'Created %s', 'sortcapy' ),
						formatDateTime( run.created_at )
					) }
				</CardDescription>
			</CardHeader>
			<CardContent className="sc:flex sc:flex-col sc:gap-4">
				<p data-testid="sortcapy-network-run-total">
					{ sprintf(
						/* translators: 1: low estimate, 2: high estimate, 3: number of items. */
						__(
							'Estimated cost: %1$s – %2$s for %3$s items.',
							'sortcapy'
						),
						formatCost( totals.low_nanos ),
						formatCost( totals.high_nanos ),
						formatNumber( totals.count )
					) }
					{ run.state === 'estimating' && (
						<span className="sc:ms-2 sc:inline-flex sc:items-center sc:gap-1 sc:text-muted-foreground">
							<Loader2
								aria-hidden="true"
								className="sc:size-4 sc:animate-spin"
							/>
							{ __( 'Sites are still estimating…', 'sortcapy' ) }
						</span>
					) }
				</p>

				{ started && (
					<>
						<div
							role="progressbar"
							aria-label={ __( 'Progress', 'sortcapy' ) }
							aria-valuemin={ 0 }
							aria-valuemax={ totals.total }
							aria-valuenow={ totals.handled }
							className="sc:h-3 sc:w-full sc:overflow-hidden sc:rounded-full sc:bg-muted"
						>
							<div
								className="sc:h-full sc:rounded-full sc:bg-primary sc:transition-all"
								style={ {
									width: `${ Math.round( progress * 100 ) }%`,
								} }
							/>
						</div>
						<p data-testid="sortcapy-network-run-progress">
							{ sprintf(
								/* translators: 1: items handled, 2: items selected, 3: cost spent. */
								__(
									'%1$s of %2$s items handled, %3$s spent.',
									'sortcapy'
								),
								formatNumber( totals.handled ),
								formatNumber( totals.total ),
								formatCost( totals.spent_nanos )
							) }
						</p>
					</>
				) }

				{ stalled && (
					<Alert>
						<CircleAlert aria-hidden="true" />
						<AlertDescription>
							<p>
								{ __(
									'Some sites made no progress for two minutes: their background queue may not run (loopback requests blocked, or WP-Cron disabled without a system cron). Run their queues from the command line:',
									'sortcapy'
								) }
							</p>
							<code className="sc:mt-1 sc:block sc:rounded sc:bg-muted sc:px-2 sc:py-1 sc:font-mono sc:text-xs">
								{ `wp site list --field=url | xargs -I % wp --url=% ${ RUN_QUEUE_COMMAND.replace(
									/^wp /,
									''
								) }` }
							</code>
						</AlertDescription>
					</Alert>
				) }

				<DataTable
					label={ __( 'Sites of the run', 'sortcapy' ) }
					columns={ columns }
					data={ run.sites }
					getRowId={ ( site ) => String( site.id ) }
					initialPageSize={ 20 }
				/>

				{ error && (
					<Alert variant="destructive" role="alert">
						<CircleAlert aria-hidden="true" />
						<AlertDescription>{ error }</AlertDescription>
					</Alert>
				) }
			</CardContent>
			<CardFooter className="sc:flex sc:flex-wrap sc:gap-2">
				{ ( run.state === 'ready' || run.state === 'estimating' ) && (
					<Button
						onClick={ () => setConfirm( 'start' ) }
						disabled={
							busy !== null ||
							run.startable === 0 ||
							run.state === 'estimating'
						}
					>
						<Play aria-hidden="true" />
						{ sprintf(
							/* translators: %d: number of sites. */
							_n(
								'Start on %d site',
								'Start on %d sites',
								run.startable,
								'sortcapy'
							),
							run.startable
						) }
					</Button>
				) }
				{ run.state === 'running' && (
					<Button
						variant="outline"
						onClick={ () => void operate( 'pause' ) }
						disabled={ busy !== null }
					>
						<Pause aria-hidden="true" />
						{ __( 'Pause', 'sortcapy' ) }
					</Button>
				) }
				{ run.state === 'paused' && (
					<Button
						variant="outline"
						onClick={ () => void operate( 'resume' ) }
						disabled={ busy !== null }
					>
						<Play aria-hidden="true" />
						{ __( 'Resume', 'sortcapy' ) }
					</Button>
				) }
				{ run.state !== 'done' && run.state !== 'cancelled' && (
					<Button
						variant="ghost"
						onClick={ () => setConfirm( 'cancel' ) }
						disabled={ busy !== null }
					>
						{ started ? (
							<CircleStop aria-hidden="true" />
						) : (
							<X aria-hidden="true" />
						) }
						{ started
							? __( 'Stop on every site', 'sortcapy' )
							: __( 'Discard', 'sortcapy' ) }
					</Button>
				) }
			</CardFooter>

			<Dialog
				open={ confirm !== null }
				onOpenChange={ ( open ) => ! open && setConfirm( null ) }
			>
				<DialogContent data-testid="sortcapy-network-run-confirm">
					<DialogHeader>
						<DialogTitle>
							{ confirm === 'start'
								? sprintf(
										/* translators: %d: number of sites. */
										_n(
											'Start on %d site?',
											'Start on %d sites?',
											run.startable,
											'sortcapy'
										),
										run.startable
									)
								: __(
										'Stop the run on every site?',
										'sortcapy'
									) }
						</DialogTitle>
						<DialogDescription>
							{ confirm === 'start'
								? sprintf(
										/* translators: 1: low estimate, 2: high estimate. */
										__(
											'Estimated cost: %1$s – %2$s, paid with the key each site uses (the network key, or a site’s own). Each site runs its own job in the background: you can close this page.',
											'sortcapy'
										),
										formatCost( totals.low_nanos ),
										formatCost( totals.high_nanos )
									)
								: __(
										'Nothing more is sent. What was already checked stays checked on each site.',
										'sortcapy'
									) }
						</DialogDescription>
					</DialogHeader>
					<DialogFooter>
						<DialogClose asChild>
							<Button variant="outline">
								{ __( 'Cancel', 'sortcapy' ) }
							</Button>
						</DialogClose>
						<Button
							variant={
								confirm === 'cancel' ? 'destructive' : 'default'
							}
							onClick={ () => {
								const operation =
									confirm === 'start' ? 'start' : 'cancel';
								setConfirm( null );
								void operate( operation );
							} }
						>
							{ confirm === 'start'
								? __( 'Start', 'sortcapy' )
								: __( 'Stop', 'sortcapy' ) }
						</Button>
					</DialogFooter>
				</DialogContent>
			</Dialog>
		</Card>
	);
}
