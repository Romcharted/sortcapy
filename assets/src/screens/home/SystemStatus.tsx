/**
 * External dependencies
 */
import { useMemo } from 'react';
import type { ColumnDef } from '@tanstack/react-table';
import { CircleAlert, CircleCheck, Info } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { DataTable, DataTableColumnHeader } from '@/components/DataTable';
import { Badge } from '@/components/ui/badge';
import type { HealthState } from '@/hooks/useHealth';
import {
	healthRows,
	statusLabel,
	type CheckStatus,
	type HealthRow,
} from '../healthRows';

const statusOrder: Record< CheckStatus, number > = {
	error: 0,
	warning: 1,
	ok: 2,
	info: 3,
};

function StatusBadge( { status }: { status: CheckStatus } ) {
	const variant = {
		ok: 'default',
		warning: 'secondary',
		error: 'destructive',
		info: 'outline',
	} as const;
	return (
		<Badge variant={ variant[ status ] } data-status={ status }>
			{ statusLabel( status ) }
		</Badge>
	);
}

/**
 * Versions and requirements (GET /sortcapy/v1/health), for users who manage
 * SortCapy. Moved from the former welcome screen.
 *
 * @param root0       Props.
 * @param root0.state Health request state.
 */
export function SystemStatus( { state }: { state: HealthState } ) {
	const columns = useMemo< ColumnDef< HealthRow, string >[] >(
		() => [
			{
				accessorKey: 'name',
				header: ( { column } ) => (
					<DataTableColumnHeader
						column={ column }
						title={ __( 'Name', 'sortcapy' ) }
					/>
				),
				cell: ( { row } ) => (
					<span className="sc:font-medium">
						{ row.original.name }
					</span>
				),
			},
			{
				accessorKey: 'value',
				header: ( { column } ) => (
					<DataTableColumnHeader
						column={ column }
						title={ __( 'Value', 'sortcapy' ) }
					/>
				),
				cell: ( { row } ) => (
					<code className="sc:font-mono sc:text-xs">
						{ row.original.value }
					</code>
				),
			},
			{
				accessorKey: 'status',
				header: ( { column } ) => (
					<DataTableColumnHeader
						column={ column }
						title={ __( 'Status', 'sortcapy' ) }
					/>
				),
				sortingFn: ( a, b ) =>
					statusOrder[ a.original.status ] -
					statusOrder[ b.original.status ],
				cell: ( { row } ) => (
					<StatusBadge status={ row.original.status } />
				),
			},
		],
		[]
	);

	const rows = state.status === 'success' ? healthRows( state.health ) : [];
	// The provider row is not a requirement: a refused key has its own badge.
	const hasError = rows.some(
		( row ) => row.id !== 'provider' && row.status === 'error'
	);
	const paused = state.status === 'success' && state.health.breaker?.open;

	return (
		<section className="sc:flex sc:flex-col sc:gap-3">
			<h2 className="sc:text-lg sc:font-semibold">
				{ __( 'System status', 'sortcapy' ) }
			</h2>
			<div className="sc:flex sc:flex-wrap sc:items-center sc:gap-2">
				{ state.status === 'loading' && (
					<Badge variant="outline">
						<Info aria-hidden="true" />
						{ __( 'Checking status…', 'sortcapy' ) }
					</Badge>
				) }
				{ state.status === 'error' && (
					<Badge variant="destructive" role="alert">
						<CircleAlert aria-hidden="true" />
						{ sprintf(
							/* translators: %s: error message. */
							__( 'Status unavailable: %s', 'sortcapy' ),
							state.message
						) }
					</Badge>
				) }
				{ state.status === 'success' && (
					<>
						<Badge variant={ hasError ? 'destructive' : 'default' }>
							{ hasError ? (
								<CircleAlert aria-hidden="true" />
							) : (
								<CircleCheck aria-hidden="true" />
							) }
							{ hasError
								? __( 'Requirements not met', 'sortcapy' )
								: __( 'Requirements met', 'sortcapy' ) }
						</Badge>
						<Badge
							variant={
								state.health.action_scheduler.ready
									? 'secondary'
									: 'destructive'
							}
						>
							{ state.health.action_scheduler.ready
								? __( 'Action Scheduler ready', 'sortcapy' )
								: __(
										'Action Scheduler not ready',
										'sortcapy'
									) }
						</Badge>
						{ paused && (
							<Badge variant="destructive">
								<CircleAlert aria-hidden="true" />
								{ __( 'Provider calls paused', 'sortcapy' ) }
							</Badge>
						) }
					</>
				) }
			</div>
			<DataTable
				label={ __( 'System status', 'sortcapy' ) }
				columns={ columns }
				data={ rows }
				getRowId={ ( row ) => row.id }
				initialPageSize={ 10 }
				emptyMessage={
					state.status === 'loading'
						? __( 'Loading…', 'sortcapy' )
						: undefined
				}
			/>
		</section>
	);
}
