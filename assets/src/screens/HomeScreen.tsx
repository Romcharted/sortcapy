/**
 * External dependencies
 */
import { useMemo, useState, type ReactNode } from 'react';
import type { ColumnDef } from '@tanstack/react-table';
import { ArrowRight, CircleAlert } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { StatsReport } from '@/api/stats';
import { ApproxValue } from '@/components/ApproxValue';
import { DataTable } from '@/components/DataTable';
import {
	Illustration,
	WithIllustration,
} from '@/components/brand/Illustration';
import { ScreenTitle } from '@/components/brand/ScreenTitle';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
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
import { useHealth, type HealthState } from '@/hooks/useHealth';
import { useStats } from '@/hooks/useStats';
import { useBilledBy } from '@/lib/billing';
import {
	formatAge,
	formatCost,
	formatDay,
	formatMs,
	formatNumber,
	formatPercent,
} from '@/lib/format';
import { BarChart, type Bar } from './home/BarChart';
import { SpamOverview } from './home/SpamOverview';
import { SystemStatus } from './home/SystemStatus';

export const PERIODS = [ 7, 30, 90 ] as const;

const REVIEW_URL = 'admin.php?page=sortcapy-review';
const SETTINGS_URL = 'admin.php?page=sortcapy-settings';
const QUALITY_URL = 'admin.php?page=sortcapy-quality';

/**
 * Readable decision status.
 *
 * @param status Status identifier.
 */
export function statusName( status: string ): string {
	const names: Record< string, string > = {
		auto: __( 'Applied automatically', 'sortcapy' ),
		suggested: __( 'Suggested (cautious action)', 'sortcapy' ),
		pending_review: __( 'Held for review', 'sortcapy' ),
		error: __( 'No answer (error)', 'sortcapy' ),
	};
	return names[ status ] ?? status;
}

function StatTile( {
	label,
	value,
	detail,
	testId,
}: {
	label: string;
	value: ReactNode;
	detail?: ReactNode;
	testId?: string;
} ) {
	return (
		<Card className="sc:gap-2 sc:py-4" data-testid={ testId }>
			<CardHeader className="sc:px-4">
				<CardDescription>{ label }</CardDescription>
				<CardTitle className="sc:text-2xl sc:tabular-nums">
					{ value }
				</CardTitle>
			</CardHeader>
			{ detail && (
				<CardContent className="sc:px-4 sc:text-xs sc:text-muted-foreground">
					{ detail }
				</CardContent>
			) }
		</Card>
	);
}

interface AccuracyRow {
	key: string;
	source: string;
	model: string;
	version: string;
	current: boolean;
	feedback: number;
	accuracy: number | null;
}

/**
 * Rows of the accuracy table: one per Source, model and prompt version.
 *
 * @param report Statistics.
 */
export function accuracyRows( report: StatsReport ): AccuracyRow[] {
	return report.sources.flatMap( ( source ) =>
		source.versions.map( ( version ) => ( {
			key: `${ source.id }|${ version.model }|${ version.prompt_version }`,
			source: source.label,
			model: version.model,
			version: version.prompt_version,
			current: version.current,
			feedback: version.feedback,
			accuracy: version.accuracy,
		} ) )
	);
}

function Figures( { report }: { report: StatsReport } ) {
	const billedBy = useBilledBy();
	const { totals, latency, queue } = report;

	const days: Bar[] = report.by_day.map( ( day ) => ( {
		key: day.date,
		label: formatDay( day.date ),
		value: day.total,
		display: sprintf(
			/* translators: %s: number of decisions. */
			_n( '%s decision', '%s decisions', day.total, 'sortcapy' ),
			formatNumber( day.total )
		),
		detail: Object.entries( day.sources )
			.map( ( [ id, count ] ) => {
				const name =
					report.sources.find( ( source ) => source.id === id )
						?.label ?? id;
				return `${ name }: ${ formatNumber( count ) }`;
			} )
			.join( ', ' ),
	} ) );

	const statuses: Bar[] = report.by_status.map( ( row ) => ( {
		key: row.status,
		label: statusName( row.status ),
		value: row.count,
		display: formatNumber( row.count ),
		detail: formatPercent(
			totals.decisions > 0 ? row.count / totals.decisions : null
		),
	} ) );

	const bands: Bar[] = report.calibration
		.filter( ( band ) => band.feedback > 0 )
		.map( ( band ) => ( {
			key: String( band.from ),
			label: `${ formatPercent( band.from ) } – ${ formatPercent(
				band.to
			) }`,
			value: band.accuracy ?? 0,
			display: formatPercent( band.accuracy ),
			detail: sprintf(
				/* translators: 1: number of reviewed decisions, 2: mean confidence. */
				__( '%1$s reviewed, mean confidence %2$s', 'sortcapy' ),
				formatNumber( band.feedback ),
				formatPercent( band.mean_confidence )
			),
			marker: band.mean_confidence,
			markerDisplay: formatPercent( band.mean_confidence ),
		} ) );

	const accuracyColumns: ColumnDef< AccuracyRow >[] = [
		{ accessorKey: 'source', header: __( 'Source', 'sortcapy' ) },
		{
			accessorKey: 'model',
			header: __( 'Model', 'sortcapy' ),
			cell: ( { row } ) => (
				<code className="sc:font-mono sc:text-xs">
					{ row.original.model }
				</code>
			),
		},
		{
			accessorKey: 'version',
			header: __( 'Questions', 'sortcapy' ),
			cell: ( { row } ) => (
				<span className="sc:flex sc:items-center sc:gap-2">
					<code className="sc:font-mono sc:text-xs">
						{ row.original.version }
					</code>
					{ row.original.current && (
						<Badge variant="secondary">
							{ __( 'Current', 'sortcapy' ) }
						</Badge>
					) }
				</span>
			),
		},
		{
			accessorKey: 'feedback',
			header: __( 'Reviewed', 'sortcapy' ),
			cell: ( { row } ) => formatNumber( row.original.feedback ),
		},
		{
			accessorKey: 'accuracy',
			header: __( 'Accuracy', 'sortcapy' ),
			cell: ( { row } ) => (
				<span className="sc:font-medium sc:tabular-nums">
					{ formatPercent( row.original.accuracy, 1 ) }
				</span>
			),
		},
	];

	return (
		<>
			<SpamOverview report={ report } />
			<div className="sc:grid sc:grid-cols-2 sc:gap-4 sc:lg:grid-cols-3">
				<StatTile
					testId="sortcapy-stat-decisions"
					label={ __( 'Decisions', 'sortcapy' ) }
					value={ formatNumber( totals.decisions ) }
					detail={ sprintf(
						/* translators: %s: error rate. */
						__( 'Error rate: %s', 'sortcapy' ),
						formatPercent( totals.error_rate, 1 )
					) }
				/>
				<StatTile
					testId="sortcapy-stat-accuracy"
					label={ __( 'Accuracy', 'sortcapy' ) }
					value={ formatPercent( totals.accuracy, 1 ) }
					detail={ sprintf(
						/* translators: 1: decisions the model got right, 2: reviewed decisions. */
						__( '%1$s right out of %2$s reviewed', 'sortcapy' ),
						formatNumber( totals.correct ),
						formatNumber( totals.feedback )
					) }
				/>
				<StatTile
					testId="sortcapy-stat-cost"
					label={ __( 'Cost', 'sortcapy' ) }
					value={ formatCost( totals.cost_nanos ) }
					detail={
						<>
							{ billedBy === ''
								? __( 'As billed by the provider', 'sortcapy' )
								: sprintf(
										/* translators: %s: connector name, such as OpenAI. */
										__(
											'Connector requests: billed by %s on your account',
											'sortcapy'
										),
										billedBy
									) }
							{ report.shadow &&
								( report.shadow.enabled ||
									report.shadow.spent_nanos > 0 ) && (
									<span
										className="sc:block"
										data-testid="sortcapy-stat-shadow-cost"
									>
										{ sprintf(
											/* translators: 1: amount spent this month, 2: monthly cap. */
											__(
												'+ %1$s for the shadow model this month (cap %2$s)',
												'sortcapy'
											),
											formatCost(
												report.shadow.spent_nanos
											),
											formatCost(
												report.shadow.cap_nanos
											)
										) }
									</span>
								) }
						</>
					}
				/>
				<StatTile
					testId="sortcapy-stat-latency"
					label={ __( 'Latency (median)', 'sortcapy' ) }
					value={
						<ApproxValue
							value={ formatMs( latency.p50 ) }
							approximate={ latency.approximate === true }
						/>
					}
					detail={ sprintf(
						/* translators: 1: 95th percentile latency, 2: number of calls. */
						__(
							'95th percentile: %1$s, over %2$s calls',
							'sortcapy'
						),
						( latency.approximate ? '≈ ' : '' ) +
							formatMs( latency.p95 ),
						formatNumber( latency.samples )
					) }
				/>
				<StatTile
					testId="sortcapy-stat-queue"
					label={ __( 'Waiting for review', 'sortcapy' ) }
					value={ formatNumber( queue.size ) }
					detail={
						queue.oldest ? (
							<a
								href={ REVIEW_URL }
								className="sc:inline-flex sc:items-center sc:gap-1 sc:text-primary sc:underline-offset-4 sc:hover:underline"
							>
								{ sprintf(
									/* translators: %s: age of the oldest item, e.g. "3 days". */
									__( 'Oldest: %s — review', 'sortcapy' ),
									formatAge( queue.oldest )
								) }
								<ArrowRight
									className="sc:size-3"
									aria-hidden="true"
								/>
							</a>
						) : (
							__( 'Nothing waits', 'sortcapy' )
						)
					}
				/>
				<StatTile
					testId="sortcapy-stat-errors"
					label={ __( 'Failed calls', 'sortcapy' ) }
					value={ formatNumber( totals.errors ) }
					detail={
						report.errors.length > 0
							? report.errors
									.map(
										( error ) =>
											`${ error.code }: ${ formatNumber(
												error.count
											) }`
									)
									.join( ', ' )
							: __( 'None', 'sortcapy' )
					}
				/>
			</div>

			<Card>
				<CardContent className="sc:grid sc:gap-8 sc:lg:grid-cols-2">
					<BarChart
						title={ __( 'Decisions per day', 'sortcapy' ) }
						bars={ days }
						valueLabel={ __( 'Decisions', 'sortcapy' ) }
					/>
					<BarChart
						title={ __( 'Decisions by status', 'sortcapy' ) }
						bars={ statuses }
						orientation="horizontal"
						valueLabel={ __( 'Decisions', 'sortcapy' ) }
					/>
				</CardContent>
			</Card>

			<section className="sc:flex sc:flex-col sc:gap-3">
				<h2 className="sc:text-lg sc:font-semibold">
					{ __( 'Accuracy', 'sortcapy' ) }
				</h2>
				<p className="sc:text-sm sc:text-muted-foreground">
					{ __(
						'Share of reviewed decisions where the model chose the category the reviewer kept (confirmations, corrections and moderation in WordPress; the latest answer counts). Editing the categories of a source sends new questions, so each version is measured on its own.',
						'sortcapy'
					) }
				</p>
				<DataTable
					label={ __( 'Accuracy per source', 'sortcapy' ) }
					columns={ accuracyColumns }
					data={ accuracyRows( report ) }
					getRowId={ ( row ) => row.key }
					initialPageSize={ 10 }
					emptyMessage={ __(
						'No reviewed decision yet: confirm or correct items to measure accuracy.',
						'sortcapy'
					) }
				/>
			</section>

			<Card>
				<CardHeader>
					<CardTitle>{ __( 'Calibration', 'sortcapy' ) }</CardTitle>
					<CardDescription>
						{ __(
							'For each confidence band, how often the model was right. A well-calibrated model is right about as often as it is confident: the bar reaches the tick. Use it to set the thresholds of each source.',
							'sortcapy'
						) }
					</CardDescription>
					<CardAction>
						<a
							href={ QUALITY_URL }
							className="sc:inline-flex sc:items-center sc:gap-1 sc:text-sm sc:text-primary sc:underline-offset-4 sc:hover:underline"
						>
							{ __( 'Per source, with suggestions', 'sortcapy' ) }
							<ArrowRight
								className="sc:size-3"
								aria-hidden="true"
							/>
						</a>
					</CardAction>
				</CardHeader>
				<CardContent>
					{ bands.length > 0 ? (
						<BarChart
							title={ __( 'Accuracy by confidence', 'sortcapy' ) }
							bars={ bands }
							max={ 1 }
							orientation="horizontal"
							valueLabel={ __( 'Accuracy', 'sortcapy' ) }
							markerLabel={ __( 'Mean confidence', 'sortcapy' ) }
						/>
					) : (
						<p className="sc:text-sm sc:text-muted-foreground">
							{ __( 'No reviewed decision yet.', 'sortcapy' ) }
						</p>
					) }
				</CardContent>
			</Card>
		</>
	);
}

function HomeContent( {
	canManage,
	health,
}: {
	canManage: boolean;
	health: HealthState | null;
} ) {
	const [ days, setDays ] = useState< number >( 30 );
	const { state, reload } = useStats( days );
	const report = state.status === 'success' ? state.report : undefined;
	const loadingReport = state.status === 'loading' ? state.report : undefined;
	const shown = report ?? loadingReport;

	const periodLabels = useMemo(
		() => ( {
			7: __( '7 days', 'sortcapy' ),
			30: __( '30 days', 'sortcapy' ),
			90: __( '90 days', 'sortcapy' ),
		} ),
		[]
	);

	return (
		<div className="sc:flex sc:max-w-6xl sc:flex-col sc:gap-6 sc:py-4">
			<header className="sc:flex sc:flex-wrap sc:items-center sc:gap-3">
				<ScreenTitle>{ __( 'SortCapy', 'sortcapy' ) }</ScreenTitle>
				{ health?.status === 'success' && (
					<Badge variant="secondary" data-testid="sortcapy-version">
						{ sprintf(
							/* translators: %s: plugin version. */
							__( 'Version %s', 'sortcapy' ),
							health.health.plugin_version
						) }
					</Badge>
				) }
				<div
					className="sc:ml-auto sc:flex sc:gap-1"
					role="group"
					aria-label={ __( 'Period', 'sortcapy' ) }
				>
					{ PERIODS.map( ( period ) => (
						<Button
							key={ period }
							size="sm"
							variant={ period === days ? 'secondary' : 'ghost' }
							aria-pressed={ period === days }
							onClick={ () => setDays( period ) }
						>
							{ periodLabels[ period ] }
						</Button>
					) ) }
				</div>
			</header>

			{ shown && ! shown.has_key && (
				<Card data-testid="sortcapy-welcome">
					<CardHeader>
						<CardTitle className="sc:text-lg">
							{ __( 'Welcome to SortCapy', 'sortcapy' ) }
						</CardTitle>
						<CardDescription>
							{ canManage
								? __(
										'Connect a provider and add your API key, then turn on a source: new items are sorted as they arrive, and the figures appear here.',
										'sortcapy'
									)
								: __(
										'SortCapy is not connected to a provider yet: ask an administrator to add an API key in SortCapy > Settings.',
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
					{ canManage && (
						<CardContent>
							<Button asChild>
								<a href={ SETTINGS_URL }>
									{ __( 'Open the settings', 'sortcapy' ) }
								</a>
							</Button>
						</CardContent>
					) }
				</Card>
			) }

			{ state.status === 'error' && (
				<WithIllustration name="api-error">
					<Alert variant="destructive">
						<CircleAlert aria-hidden="true" />
						<AlertTitle>
							{ __(
								'The statistics could not be loaded',
								'sortcapy'
							) }
						</AlertTitle>
						<AlertDescription>
							<p>{ state.message }</p>
							<Button
								size="sm"
								variant="outline"
								onClick={ reload }
							>
								{ __( 'Try again', 'sortcapy' ) }
							</Button>
						</AlertDescription>
					</Alert>
				</WithIllustration>
			) }

			{ state.status === 'loading' && ! shown && (
				<p className="sc:text-sm sc:text-muted-foreground">
					{ __( 'Loading the statistics…', 'sortcapy' ) }
				</p>
			) }

			{ shown && shown.totals.decisions === 0 && (
				<Card data-testid="sortcapy-stats-empty">
					<CardHeader>
						<CardTitle className="sc:text-lg">
							{ __( 'No decisions in this period', 'sortcapy' ) }
						</CardTitle>
						<CardDescription>
							{ __(
								'Once a source is on, every message checked is counted here: spam stopped, categories, accuracy, cost.',
								'sortcapy'
							) }
						</CardDescription>
						<CardAction>
							<Illustration
								name="stats"
								className="sc:-my-4 sc:size-28"
							/>
						</CardAction>
					</CardHeader>
					{ shown.queue.size > 0 && (
						<CardContent>
							<a href={ REVIEW_URL } className="sc:text-primary">
								{ sprintf(
									/* translators: %s: number of items. */
									_n(
										'%s older item waits for review',
										'%s older items wait for review',
										shown.queue.size,
										'sortcapy'
									),
									formatNumber( shown.queue.size )
								) }
							</a>
						</CardContent>
					) }
				</Card>
			) }

			{ shown && shown.totals.decisions > 0 && (
				<Figures report={ shown } />
			) }

			{ health && <SystemStatus state={ health } /> }
		</div>
	);
}

function HomeWithHealth() {
	const health = useHealth();
	return <HomeContent canManage health={ health } />;
}

/**
 * SortCapy > Dashboard: the statistics of every Source over a period, and,
 * for users who manage SortCapy, the system status. Replaces the former
 * welcome screen.
 *
 * @param root0           Props.
 * @param root0.canManage Whether the user has manage_sortcapy (system status, settings link).
 */
export function HomeScreen( { canManage = true }: { canManage?: boolean } ) {
	return canManage ? (
		<HomeWithHealth />
	) : (
		<HomeContent canManage={ false } health={ null } />
	);
}
