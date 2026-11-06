/**
 * External dependencies
 */
import { useMemo } from 'react';
import type { ColumnDef } from '@tanstack/react-table';
import { CircleAlert, CircleCheck, Info, Sparkles } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { DataTable, DataTableColumnHeader } from '@/components/DataTable';
import { Illustration } from '@/components/brand/Illustration';
import { ScreenTitle } from '@/components/brand/ScreenTitle';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
	Card,
	CardAction,
	CardContent,
	CardDescription,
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
	DialogTrigger,
} from '@/components/ui/dialog';
import { useHealth } from '@/hooks/useHealth';
import {
	healthRows,
	statusLabel,
	type CheckStatus,
	type HealthRow,
} from './healthRows';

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
 * Placeholder home screen of lot 1: proves the whole chain (PHP → REST →
 * React → shadcn/ui → TanStack Table) works inside wp-admin.
 */
export function WelcomeScreen() {
	const state = useHealth();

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
	const hasError = rows.some( ( row ) => row.status === 'error' );

	return (
		<div className="sc:flex sc:max-w-4xl sc:flex-col sc:gap-6 sc:py-4">
			<header className="sc:flex sc:items-center sc:gap-3">
				<ScreenTitle>{ __( 'SortCapy', 'sortcapy' ) }</ScreenTitle>
				{ state.status === 'success' && (
					<Badge variant="secondary" data-testid="sortcapy-version">
						{ sprintf(
							/* translators: %s: plugin version. */
							__( 'Version %s', 'sortcapy' ),
							state.health.plugin_version
						) }
					</Badge>
				) }
			</header>

			<Card>
				<CardHeader>
					<CardTitle className="sc:flex sc:items-center sc:gap-2 sc:text-lg">
						<Sparkles className="sc:size-5" aria-hidden="true" />
						{ __( 'SortCapy is ready', 'sortcapy' ) }
					</CardTitle>
					<CardDescription>
						{ __(
							'The foundations and the Jev client are in place: connect a provider in Settings. Sources and the review queue arrive in the next lots.',
							'sortcapy'
						) }
					</CardDescription>
					<CardAction>
						<Illustration
							name="welcome"
							className="sc:-my-4 sc:size-28"
						/>
					</CardAction>
				</CardHeader>
				<CardContent className="sc:flex sc:flex-wrap sc:items-center sc:gap-2">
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
							<Badge
								variant={ hasError ? 'destructive' : 'default' }
							>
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
						</>
					) }

					<Dialog>
						<DialogTrigger asChild>
							<Button
								variant="outline"
								size="sm"
								className="sc:ml-auto"
							>
								{ __( 'Open demo dialog', 'sortcapy' ) }
							</Button>
						</DialogTrigger>
						<DialogContent data-testid="sortcapy-demo-dialog">
							<DialogHeader>
								<DialogTitle>
									{ __( 'Dialogs stay styled', 'sortcapy' ) }
								</DialogTitle>
								<DialogDescription>
									{ __(
										'This dialog is rendered in a portal inside #sortcapy-root, so the scoped styles still apply and wp-admin is left untouched.',
										'sortcapy'
									) }
								</DialogDescription>
							</DialogHeader>
							<DialogFooter>
								<DialogClose asChild>
									<Button>
										{ __( 'Got it', 'sortcapy' ) }
									</Button>
								</DialogClose>
							</DialogFooter>
						</DialogContent>
					</Dialog>
				</CardContent>
			</Card>

			<section className="sc:flex sc:flex-col sc:gap-3">
				<h2 className="sc:text-lg sc:font-semibold">
					{ __( 'System status', 'sortcapy' ) }
				</h2>
				<DataTable
					label={ __( 'System status', 'sortcapy' ) }
					columns={ columns }
					data={ rows }
					getRowId={ ( row ) => row.id }
					enableFilter
					enableRowSelection
					initialPageSize={ 10 }
					emptyMessage={
						state.status === 'loading'
							? __( 'Loading…', 'sortcapy' )
							: undefined
					}
				/>
			</section>
		</div>
	);
}
