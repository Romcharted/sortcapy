/**
 * External dependencies
 */
import { useId, useState } from 'react';
import { CircleAlert, Loader2, Play, Calculator } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	estimateJob,
	PER_REQUEST_CHOICES,
	startJob,
	type BulkSelection,
	type BulkSource,
	type Estimate,
	type Job,
} from '@/api/jobs';
import { Alert, AlertDescription } from '@/components/ui/alert';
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
import { useBilledBy } from '@/lib/billing';
import { formatCost, formatNumber, formatPercent } from '@/lib/format';
import { SETTINGS_URL } from './labels';

/**
 * Label of an "Items per request" choice.
 *
 * @param count Items per request.
 */
export function perRequestLabel( count: number ): string {
	if ( count === 1 ) {
		return __( '1 (each item on its own)', 'sortcapy' );
	}
	if ( count === 5 ) {
		return __( '5 (recommended)', 'sortcapy' );
	}
	return __( '10 (fewest tokens)', 'sortcapy' );
}

/**
 * Picks a Source and a selection, shows the estimate, starts the job.
 *
 * @param props             Props.
 * @param props.sources     Sources that can be classified in bulk.
 * @param props.busySources Sources that already have a running or paused job.
 * @param props.onStarted   Called with the new job.
 */
export function NewJobForm( {
	sources,
	busySources,
	onStarted,
}: {
	sources: BulkSource[];
	busySources: string[];
	onStarted: ( job: Job ) => void;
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
	const [ estimate, setEstimate ] = useState< Estimate | null >( null );
	const [ busy, setBusy ] = useState< 'estimate' | 'start' | null >( null );
	const [ error, setError ] = useState< string | null >( null );

	const change = ( next: Partial< BulkSelection > ) => {
		setSelection( ( current ) => ( { ...current, ...next } ) );
		setEstimate( null );
		setError( null );
	};

	const runEstimate = async () => {
		setBusy( 'estimate' );
		setError( null );
		try {
			setEstimate( await estimateJob( selection ) );
		} catch ( failure ) {
			setError(
				errorMessage(
					failure,
					__( 'The estimate could not be made.', 'sortcapy' )
				)
			);
		} finally {
			setBusy( null );
		}
	};

	const start = async () => {
		setBusy( 'start' );
		setError( null );
		try {
			onStarted( await startJob( selection, estimate ) );
			setEstimate( null );
		} catch ( failure ) {
			setError(
				errorMessage(
					failure,
					__( 'The job could not be started.', 'sortcapy' )
				)
			);
		} finally {
			setBusy( null );
		}
	};

	if ( ! first ) {
		return null;
	}

	const source = sources.find( ( item ) => item.id === selection.source );
	const taken = busySources.includes( selection.source );

	return (
		<Card data-testid="sortcapy-bulk-new">
			<CardHeader>
				<CardTitle>
					{ __( 'Clean up existing content', 'sortcapy' ) }
				</CardTitle>
				<CardDescription>
					{ __(
						'Choose what to check, see the estimated cost, then start. The job runs in the background: you can close this page.',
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
							<SelectTrigger
								id={ `${ id }-per-request` }
								aria-describedby={ `${ id }-per-request-help` }
							>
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
						<p
							id={ `${ id }-per-request-help` }
							className="sc:text-xs sc:text-muted-foreground"
						>
							{ __(
								'Several items share one request, with the questions asked about each of them: fewer tokens are paid.',
								'sortcapy'
							) }
						</p>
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

				{ estimate && <EstimateSummary estimate={ estimate } /> }

				{ taken && (
					<Alert>
						<CircleAlert aria-hidden="true" />
						<AlertDescription>
							{ __(
								'A job is already running or paused for this source. Resume or cancel it before starting another one.',
								'sortcapy'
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
			<CardFooter className="sc:flex sc:flex-col sc:items-start sc:gap-3">
				<div className="sc:flex sc:flex-wrap sc:gap-2">
					<Button
						variant={ estimate ? 'outline' : 'default' }
						onClick={ runEstimate }
						disabled={ busy !== null || ! source }
					>
						{ busy === 'estimate' ? (
							<Loader2
								className="sc:animate-spin"
								aria-hidden="true"
							/>
						) : (
							<Calculator aria-hidden="true" />
						) }
						{ __( 'Estimate the cost', 'sortcapy' ) }
					</Button>
					{ estimate && estimate.count > 0 && (
						<Button
							onClick={ start }
							disabled={ busy !== null || taken }
						>
							{ busy === 'start' ? (
								<Loader2
									className="sc:animate-spin"
									aria-hidden="true"
								/>
							) : (
								<Play aria-hidden="true" />
							) }
							{ sprintf(
								/* translators: %s: number of items. */
								_n(
									'Check %s item',
									'Check %s items',
									estimate.count,
									'sortcapy'
								),
								formatNumber( estimate.count )
							) }
						</Button>
					) }
				</div>
				<p className="sc:text-sm sc:text-muted-foreground">
					{ __(
						'Estimating sends up to 25 of the selected items to your provider, exactly as they would be sent when checked. Their answers are not kept.',
						'sortcapy'
					) }
				</p>
			</CardFooter>
		</Card>
	);
}

/**
 * The estimate: count, cost range, and how it was measured.
 *
 * @param props          Props.
 * @param props.estimate Estimate.
 */
function EstimateSummary( { estimate }: { estimate: Estimate } ) {
	const billedBy = useBilledBy();
	if ( estimate.count === 0 ) {
		return (
			<p data-testid="sortcapy-bulk-estimate" role="status">
				{ __( 'Nothing matches this selection.', 'sortcapy' ) }
			</p>
		);
	}
	if ( billedBy !== '' ) {
		// The WordPress AI connector: tokens only, SortCapy knows no price.
		return (
			<div
				data-testid="sortcapy-bulk-estimate"
				role="status"
				className="sc:flex sc:flex-col sc:gap-1 sc:rounded-md sc:border sc:bg-muted/40 sc:p-4"
			>
				<p className="sc:text-base sc:font-medium">
					{ sprintf(
						/* translators: 1: number of items, 2: tokens per item, 3: connector name, such as OpenAI. */
						_n(
							'%1$s item selected, about %2$s tokens each, billed by %3$s on your account.',
							'%1$s items selected, about %2$s tokens each, billed by %3$s on your account.',
							estimate.count,
							'sortcapy'
						),
						formatNumber( estimate.count ),
						formatNumber( Math.round( estimate.tokens_per_item ) ),
						billedBy
					) }
				</p>
			</div>
		);
	}

	return (
		<div
			data-testid="sortcapy-bulk-estimate"
			role="status"
			className="sc:flex sc:flex-col sc:gap-1 sc:rounded-md sc:border sc:bg-muted/40 sc:p-4"
		>
			<p className="sc:text-base sc:font-medium">
				{ estimate.sample_size > 0
					? sprintf(
							/* translators: 1: number of items, 2: low cost, 3: high cost. */
							_n(
								'%1$s item selected. Estimated cost: %2$s to %3$s.',
								'%1$s items selected. Estimated cost: %2$s to %3$s.',
								estimate.count,
								'sortcapy'
							),
							formatNumber( estimate.count ),
							formatCost( estimate.low_nanos ),
							formatCost( estimate.high_nanos )
						)
					: sprintf(
							/* translators: %s: number of items. */
							_n(
								'%s item selected. The cost could not be measured.',
								'%s items selected. The cost could not be measured.',
								estimate.count,
								'sortcapy'
							),
							formatNumber( estimate.count )
						) }
			</p>
			{ estimate.sample_size > 0 && (
				<p className="sc:text-sm sc:text-muted-foreground">
					{ sprintf(
						/* translators: 1: sample size, 2: tokens per item, 3: unit price, 4: margin, 5: cost of the sample. */
						__(
							'Measured on %1$s of them (about %2$s tokens each) at %3$s per million tokens, ±%4$s. The sample cost %5$s.',
							'sortcapy'
						),
						formatNumber( estimate.sample_size ),
						formatNumber( Math.round( estimate.tokens_per_item ) ),
						formatCost( estimate.price * 1e9 ),
						formatPercent( estimate.margin ),
						formatCost( estimate.sample_nanos )
					) }{ ' ' }
					<a href={ SETTINGS_URL } className="sc:underline">
						{ __( 'Change the price', 'sortcapy' ) }
					</a>
				</p>
			) }
		</div>
	);
}
