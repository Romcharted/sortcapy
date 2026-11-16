/**
 * External dependencies
 */
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import type { ColumnDef } from '@tanstack/react-table';
import { CircleAlert, Loader2 } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	fetchJobs,
	isActive,
	operateJob,
	type Job,
	type JobsResponse,
} from '@/api/jobs';
import { DataTable } from '@/components/DataTable';
import { WithIllustration } from '@/components/brand/Illustration';
import { ScreenTitle } from '@/components/brand/ScreenTitle';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { errorMessage } from '@/lib/errors';
import { costOrBilledBy, useBilledBy } from '@/lib/billing';
import { formatCost, formatDateTime, formatNumber } from '@/lib/format';
import { JobPanel } from './bulk/JobPanel';
import { NewJobForm } from './bulk/NewJobForm';
import { statusLabel } from './bulk/labels';

/**
 * Pause between two ticks of a running job, in milliseconds. A tick works
 * up to 5 s on the server; Action Scheduler carries on once the tab closes.
 */
export const TICK_INTERVAL = 2000;

/**
 * Longest wait between two ticks while the provider asks to slow down.
 */
const MAX_WAIT = 30000;

type State =
	| { status: 'loading' }
	| { status: 'error'; message: string }
	| { status: 'success'; data: JobsResponse };

/**
 * Bulk screen: start a job with its estimate, follow the jobs in progress,
 * and the history.
 */
export function BulkScreen() {
	const [ state, setState ] = useState< State >( { status: 'loading' } );

	useEffect( () => {
		let cancelled = false;
		fetchJobs()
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
							__( 'The jobs could not be loaded.', 'sortcapy' )
						),
					} );
				}
			} );
		return () => {
			cancelled = true;
		};
	}, [] );

	const replace = useCallback( ( job: Job ) => {
		setState( ( current ) => {
			if ( current.status !== 'success' ) {
				return current;
			}
			const others = current.data.jobs.filter(
				( item ) => item.id !== job.id
			);
			return {
				status: 'success',
				data: {
					...current.data,
					jobs: [ job, ...others ].sort( ( a, b ) => b.id - a.id ),
				},
			};
		} );
	}, [] );

	const jobs = state.status === 'success' ? state.data.jobs : [];
	const running = jobs.find( ( job ) => job.status === 'running' );
	useTicks( running, replace );

	if ( state.status === 'loading' ) {
		return (
			<p className="sc:flex sc:items-center sc:gap-2 sc:py-4 sc:text-muted-foreground">
				<Loader2
					className="sc:size-4 sc:animate-spin"
					aria-hidden="true"
				/>
				{ __( 'Loading jobs…', 'sortcapy' ) }
			</p>
		);
	}

	if ( state.status === 'error' ) {
		return (
			<WithIllustration name="api-error" className="sc:my-4 sc:max-w-2xl">
				<Alert variant="destructive">
					<CircleAlert aria-hidden="true" />
					<AlertDescription>{ state.message }</AlertDescription>
				</Alert>
			</WithIllustration>
		);
	}

	const { data } = state;
	const current = data.jobs.filter(
		( job ) => isActive( job ) || job.status === 'failed'
	);

	return (
		<div className="sc:flex sc:max-w-4xl sc:flex-col sc:gap-6 sc:py-4">
			<WithIllustration name="bulk">
				<header className="sc:flex sc:flex-col sc:gap-1">
					<ScreenTitle>{ __( 'Bulk', 'sortcapy' ) }</ScreenTitle>
					<p className="sc:text-muted-foreground">
						{ __(
							'Check the content you already have: old comments waiting for moderation, a thousand posts to file, existing accounts. Decisions appear in the lists and the review queue, like real-time ones.',
							'sortcapy'
						) }
					</p>
				</header>
			</WithIllustration>

			{ current.length > 0 && (
				<section
					className="sc:flex sc:flex-col sc:gap-4"
					aria-label={ __( 'Jobs in progress', 'sortcapy' ) }
				>
					{ current.map( ( job ) => (
						<JobPanel
							key={ job.id }
							job={ job }
							onChange={ replace }
						/>
					) ) }
				</section>
			) }

			<NewJobForm
				sources={ data.sources }
				busySources={ data.jobs
					.filter( isActive )
					.map( ( job ) => job.source ) }
				onStarted={ replace }
			/>

			<JobHistory jobs={ data.jobs } />
		</div>
	);
}

/**
 * Calls the tick route while a job is running and the screen is open.
 *
 * @param job      Running job, if any.
 * @param onChange Called with the job after each tick.
 */
function useTicks( job: Job | undefined, onChange: ( job: Job ) => void ) {
	const id = job?.id;
	const waitUntil = job?.next_allowed_at ?? null;
	const busy = useRef( false );

	useEffect( () => {
		if ( id === undefined ) {
			return undefined;
		}
		let wait = TICK_INTERVAL;
		if ( waitUntil ) {
			wait = Math.min(
				MAX_WAIT,
				Math.max(
					TICK_INTERVAL,
					new Date( waitUntil ).getTime() - Date.now()
				)
			);
		}
		const timer = window.setTimeout( () => {
			if ( busy.current ) {
				return;
			}
			busy.current = true;
			operateJob( id, 'tick' )
				.then( onChange )
				// A failed tick is not fatal: Action Scheduler keeps going.
				.catch( () => undefined )
				.finally( () => {
					busy.current = false;
				} );
		}, wait );
		return () => window.clearTimeout( timer );
		// The job object changes after every tick, which schedules the next.
	}, [ id, waitUntil, job, onChange ] );
}

/**
 * Table of the latest jobs.
 *
 * @param props      Props.
 * @param props.jobs Jobs, newest first.
 */
function JobHistory( { jobs }: { jobs: Job[] } ) {
	const billedBy = useBilledBy();
	const columns = useMemo< ColumnDef< Job >[] >(
		() => [
			{
				accessorKey: 'source_label',
				header: __( 'Source', 'sortcapy' ),
				cell: ( { row } ) => (
					<span className="sc:inline-flex sc:flex-wrap sc:items-center sc:gap-2">
						{ row.original.source_label }
						{ row.original.from_network && (
							<Badge
								variant="outline"
								data-testid="sortcapy-bulk-from-network"
							>
								{ __( 'Started from the network', 'sortcapy' ) }
							</Badge>
						) }
					</span>
				),
			},
			{
				id: 'status',
				header: __( 'Status', 'sortcapy' ),
				cell: ( { row } ) => statusLabel( row.original.status ),
			},
			{
				id: 'progress',
				header: __( 'Handled', 'sortcapy' ),
				cell: ( { row } ) =>
					sprintf(
						/* translators: 1: items handled, 2: items selected. */
						__( '%1$s of %2$s', 'sortcapy' ),
						formatNumber( row.original.handled ),
						formatNumber( row.original.total )
					),
			},
			{
				id: 'cost',
				header: __( 'Cost', 'sortcapy' ),
				cell: ( { row } ) =>
					costOrBilledBy( row.original.spent_nanos, billedBy ),
			},
			{
				id: 'estimate',
				header: __( 'Estimate', 'sortcapy' ),
				cell: ( { row } ) =>
					row.original.estimate
						? sprintf(
								/* translators: 1: low estimate, 2: high estimate. */
								__( '%1$s to %2$s', 'sortcapy' ),
								formatCost( row.original.estimate.low_nanos ),
								formatCost( row.original.estimate.high_nanos )
							)
						: '—',
			},
			{
				id: 'created',
				header: __( 'Started', 'sortcapy' ),
				cell: ( { row } ) => formatDateTime( row.original.created_at ),
			},
		],
		[ billedBy ]
	);

	return (
		<section className="sc:flex sc:flex-col sc:gap-2">
			<h2 className="sc:text-lg sc:font-semibold">
				{ __( 'Latest jobs', 'sortcapy' ) }
			</h2>
			<DataTable
				columns={ columns }
				data={ jobs }
				label={ __( 'Latest jobs', 'sortcapy' ) }
				getRowId={ ( job ) => String( job.id ) }
				emptyMessage={ __( 'No job yet.', 'sortcapy' ) }
			/>
		</section>
	);
}
