/**
 * External dependencies
 */
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import type { ColumnDef } from '@tanstack/react-table';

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
import { Illustration } from '@/components/brand/Illustration';
import { LoadError, Loading, Page } from '@/components/Page';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
	Card,
	CardAction,
	CardDescription,
	CardHeader,
	CardTitle,
} from '@/components/ui/card';
import { errorMessage } from '@/lib/errors';
import { costOrBilledBy, useBilledBy } from '@/lib/billing';
import { formatCost, formatDateTime, formatNumber } from '@/lib/format';
import { JobPanel } from './bulk/JobPanel';
import { NewJobForm } from './bulk/NewJobForm';
import { SETUP_URL, statusLabel } from './bulk/labels';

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
 * SortCapy > Existing content: start a job with its estimate, follow the jobs in progress,
 * and the history.
 */
export function BulkScreen() {
	const [ state, setState ] = useState< State >( { status: 'loading' } );

	const [ version, setVersion ] = useState( 0 );

	useEffect( () => {
		let cancelled = false;
		setState( { status: 'loading' } );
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
	}, [ version ] );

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

	return (
		<Page
			title={ __( 'Existing content', 'sortcapy' ) }
			description={ __(
				'Sort what arrived before SortCapy: old comments, posts to file, existing accounts. You see the cost before anything starts.',
				'sortcapy'
			) }
		>
			{ state.status === 'loading' && (
				<Loading label={ __( 'Loading jobs…', 'sortcapy' ) } />
			) }
			{ state.status === 'error' && (
				<LoadError
					title={ __( 'The jobs could not be loaded', 'sortcapy' ) }
					message={ state.message }
					onRetry={ () => setVersion( ( v ) => v + 1 ) }
				/>
			) }
			{ state.status === 'success' && (
				<BulkContent data={ state.data } replace={ replace } />
			) }
		</Page>
	);
}

function BulkContent( {
	data,
	replace,
}: {
	data: JobsResponse;
	replace: ( job: Job ) => void;
} ) {
	const current = data.jobs.filter(
		( job ) => isActive( job ) || job.status === 'failed'
	);

	return (
		<>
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

			{ data.has_key ? (
				<NewJobForm
					sources={ data.sources }
					busySources={ data.jobs
						.filter( isActive )
						.map( ( job ) => job.source ) }
					onStarted={ replace }
				/>
			) : (
				<Card data-testid="sortcapy-bulk-no-key">
					<CardHeader>
						<CardTitle className="sc:text-lg">
							{ __( 'Connect a provider first', 'sortcapy' ) }
						</CardTitle>
						<CardDescription>
							{ __(
								'SortCapy needs an API key to read your content and to measure what it costs.',
								'sortcapy'
							) }
						</CardDescription>
						<div className="sc:pt-2">
							<Button asChild size="sm">
								<a href={ SETUP_URL }>
									{ __( 'Connect a provider', 'sortcapy' ) }
								</a>
							</Button>
						</div>
						<CardAction>
							<Illustration
								name="bulk"
								className="sc:-my-4 sc:size-28"
							/>
						</CardAction>
					</CardHeader>
				</Card>
			) }

			<JobHistory jobs={ data.jobs } />
		</>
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
				header: __( 'Integration', 'sortcapy' ),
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
				accessorFn: ( job ) => job.handled,
				meta: { align: 'right' },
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
				accessorFn: ( job ) => job.spent_nanos,
				meta: { align: 'right' },
				header: __( 'Cost', 'sortcapy' ),
				cell: ( { row } ) =>
					costOrBilledBy( row.original.spent_nanos, billedBy ),
			},
			{
				id: 'estimate',
				meta: { align: 'right' },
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
				accessorFn: ( job ) => job.created_at,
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
