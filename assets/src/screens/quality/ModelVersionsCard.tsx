/**
 * External dependencies
 */
import { useEffect, useState } from 'react';
import type { ColumnDef } from '@tanstack/react-table';
import { CircleAlert, TriangleAlert } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	fetchModelVersions,
	type Metrics,
	type ModelRow,
	type ModelVersionsReport,
} from '@/api/quality';
import { ApproxValue } from '@/components/ApproxValue';
import { DataTable } from '@/components/DataTable';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import {
	Card,
	CardContent,
	CardDescription,
	CardHeader,
	CardTitle,
} from '@/components/ui/card';
import {
	Table,
	TableBody,
	TableCell,
	TableHead,
	TableHeader,
	TableRow,
} from '@/components/ui/table';
import { errorMessage } from '@/lib/errors';
import {
	formatCost,
	formatDateTime,
	formatDay,
	formatMs,
	formatNumber,
	formatPercent,
} from '@/lib/format';

type State =
	| { status: 'loading' }
	| { status: 'error'; message: string }
	| { status: 'success'; report: ModelVersionsReport };

/**
 * The figures compared for a model or a period, in display order.
 */
export function metricLines(): Array< {
	key: string;
	label: string;
	value: ( metrics: Metrics ) => React.ReactNode;
} > {
	return [
		{
			key: 'decisions',
			label: __( 'Decisions', 'sortcapy' ),
			value: ( m ) => formatNumber( m.decisions ),
		},
		{
			key: 'accuracy',
			label: __( 'Accuracy (checked answers)', 'sortcapy' ),
			value: ( m ) =>
				m.feedback > 0
					? sprintf(
							/* translators: 1: accuracy, 2: number of checked answers. */
							__( '%1$s on %2$s', 'sortcapy' ),
							formatPercent( m.accuracy, 1 ),
							formatNumber( m.feedback )
						)
					: '—',
		},
		{
			key: 'confidence',
			label: __( 'Mean confidence', 'sortcapy' ),
			value: ( m ) => formatPercent( m.mean_confidence ),
		},
		{
			key: 'auto',
			label: __( 'Acted on automatically', 'sortcapy' ),
			value: ( m ) => formatPercent( m.auto_share ),
		},
		{
			key: 'errors',
			label: __( 'Error rate', 'sortcapy' ),
			value: ( m ) => formatPercent( m.error_rate, 1 ),
		},
		{
			key: 'cost',
			label: __( 'Cost per 1,000 decisions', 'sortcapy' ),
			value: ( m ) =>
				m.cost_per_1000_nanos === null
					? '—'
					: formatCost( m.cost_per_1000_nanos ),
		},
		{
			key: 'p50',
			label: __( 'Latency (median)', 'sortcapy' ),
			value: ( m ) => (
				<ApproxValue value={ formatMs( m.latency_p50 ) } approximate />
			),
		},
		{
			key: 'p95',
			label: __( 'Latency (95th percentile)', 'sortcapy' ),
			value: ( m ) => (
				<ApproxValue value={ formatMs( m.latency_p95 ) } approximate />
			),
		},
	];
}

/**
 * The model versions that answered, before / after each change of model,
 * and a warning when the provider changed the version behind the selected
 * model.
 *
 * @param props        Props.
 * @param props.source Source identifier ('' for all).
 * @param props.days   Period.
 */
export function ModelVersionsCard( {
	source,
	days,
}: {
	source: string;
	days: number;
} ) {
	const [ state, setState ] = useState< State >( { status: 'loading' } );

	useEffect( () => {
		let cancelled = false;
		setState( { status: 'loading' } );
		fetchModelVersions( source, days )
			.then( ( report ) => {
				if ( ! cancelled ) {
					setState( { status: 'success', report } );
				}
			} )
			.catch( ( failure: unknown ) => {
				if ( ! cancelled ) {
					setState( {
						status: 'error',
						message: errorMessage(
							failure,
							__(
								'The model versions could not be loaded.',
								'sortcapy'
							)
						),
					} );
				}
			} );
		return () => {
			cancelled = true;
		};
	}, [ source, days ] );

	const lines = metricLines();
	const columns: ColumnDef< ModelRow >[] = [
		{
			accessorKey: 'model',
			header: __( 'Version that answered', 'sortcapy' ),
			cell: ( { row } ) => (
				<span className="sc:flex sc:flex-col">
					<code className="sc:font-mono sc:text-xs">
						{ row.original.model }
					</code>
					<span className="sc:text-xs sc:text-muted-foreground">
						{ sprintf(
							/* translators: 1: provider, 2: first day, 3: last day. */
							__( '%1$s · %2$s – %3$s', 'sortcapy' ),
							row.original.provider,
							formatDay( row.original.first_seen ),
							formatDay( row.original.last_seen )
						) }
					</span>
				</span>
			),
		},
		...lines.map( ( line ): ColumnDef< ModelRow > => ( {
			id: line.key,
			header: line.label,
			meta: { align: 'right' },
			cell: ( { row } ) => line.value( row.original ),
		} ) ),
	];

	return (
		<Card data-testid="sortcapy-model-versions">
			<CardHeader>
				<CardTitle>{ __( 'Model versions', 'sortcapy' ) }</CardTitle>
				<CardDescription>
					{ __(
						'Every decision records the version of the model that answered. Compare them, and the two weeks before and after each change of model in SortCapy > Settings.',
						'sortcapy'
					) }
				</CardDescription>
			</CardHeader>
			<CardContent className="sc:flex sc:flex-col sc:gap-6">
				{ state.status === 'loading' && (
					<p className="sc:text-sm sc:text-muted-foreground">
						{ __( 'Loading the model versions…', 'sortcapy' ) }
					</p>
				) }
				{ state.status === 'error' && (
					<Alert variant="destructive">
						<CircleAlert aria-hidden="true" />
						<AlertDescription>{ state.message }</AlertDescription>
					</Alert>
				) }
				{ state.status === 'success' && (
					<>
						<p className="sc:text-sm">
							{ sprintf(
								/* translators: 1: provider, 2: model identifier. */
								__( 'Selected model: %1$s, %2$s.', 'sortcapy' ),
								state.report.selected.provider,
								state.report.selected.model
							) }
						</p>
						{ state.report.drift.detected && (
							<Alert data-testid="sortcapy-model-drift">
								<TriangleAlert aria-hidden="true" />
								<AlertTitle>
									{ __(
										'The provider changed the version of the model',
										'sortcapy'
									) }
								</AlertTitle>
								<AlertDescription>
									{ sprintf(
										/* translators: 1: list of versions with their first day. */
										__(
											'Without a change of model in SortCapy, the provider answered with: %1$s. Compare them below and check the calibration of the thresholds.',
											'sortcapy'
										),
										state.report.drift.versions
											.map(
												( version ) =>
													`${ version.model } (${ formatDay(
														version.first_seen
													) })`
											)
											.join( ', ' )
									) }
								</AlertDescription>
							</Alert>
						) }
						<DataTable
							label={ __( 'Model versions', 'sortcapy' ) }
							columns={ columns }
							data={ state.report.models }
							getRowId={ ( row ) =>
								`${ row.provider }|${ row.model }`
							}
							initialPageSize={ 10 }
							emptyMessage={ __(
								'No decision in this period.',
								'sortcapy'
							) }
						/>
						{ state.report.changes.map( ( change, index ) => (
							<section
								// Two changes may share a second (a switch
								// right after a save): the position tells
								// them apart.
								key={ `${ change.at }|${ index }` }
								className="sc:flex sc:flex-col sc:gap-2"
								data-testid="sortcapy-model-change"
							>
								<h3 className="sc:text-sm sc:font-medium">
									{ sprintf(
										/* translators: 1: date and time, 2: previous model, 3: new model. */
										__( '%1$s: %2$s → %3$s', 'sortcapy' ),
										formatDateTime(
											change.at.replace( ' ', 'T' ) + 'Z'
										),
										change.previous_model,
										change.model
									) }
								</h3>
								<Table>
									<TableHeader>
										<TableRow>
											<TableHead />
											<TableHead>
												{ sprintf(
													/* translators: 1: first day, 2: last day. */
													__(
														'Before (%1$s – %2$s)',
														'sortcapy'
													),
													formatDay(
														change.before.from
													),
													formatDay(
														change.before.to
													)
												) }
											</TableHead>
											<TableHead>
												{ sprintf(
													/* translators: 1: first day, 2: last day. */
													__(
														'After (%1$s – %2$s)',
														'sortcapy'
													),
													formatDay(
														change.after.from
													),
													formatDay( change.after.to )
												) }
											</TableHead>
										</TableRow>
									</TableHeader>
									<TableBody>
										{ lines.map( ( line ) => (
											<TableRow key={ line.key }>
												<TableCell>
													{ line.label }
												</TableCell>
												<TableCell>
													{ line.value(
														change.before
													) }
												</TableCell>
												<TableCell>
													{ line.value(
														change.after
													) }
												</TableCell>
											</TableRow>
										) ) }
									</TableBody>
								</Table>
							</section>
						) ) }
					</>
				) }
			</CardContent>
		</Card>
	);
}
