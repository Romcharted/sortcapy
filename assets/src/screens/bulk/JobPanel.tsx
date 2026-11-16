/**
 * External dependencies
 */
import { useState } from 'react';
import { CircleAlert, Clock, Loader2, Pause, Play, X } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { operateJob, type Job, type JobOperation } from '@/api/jobs';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
	Card,
	CardAction,
	CardContent,
	CardFooter,
	CardHeader,
	CardTitle,
} from '@/components/ui/card';
import { errorMessage } from '@/lib/errors';
import { costOrBilledBy, useBilledBy } from '@/lib/billing';
import {
	formatCost,
	formatDateTime,
	formatDuration,
	formatNumber,
} from '@/lib/format';
import { RUN_QUEUE_COMMAND, statusLabel } from './labels';

/**
 * Progress of a running, paused or stopped job, with its controls.
 *
 * @param props          Props.
 * @param props.job      Job.
 * @param props.onChange Called with the job after an operation.
 */
export function JobPanel( {
	job,
	onChange,
}: {
	job: Job;
	onChange: ( job: Job ) => void;
} ) {
	const billedBy = useBilledBy();
	const [ busy, setBusy ] = useState< JobOperation | null >( null );
	const [ error, setError ] = useState< string | null >( null );

	const operate = async ( operation: JobOperation ) => {
		setBusy( operation );
		setError( null );
		try {
			onChange( await operateJob( job.id, operation ) );
		} catch ( failure ) {
			setError(
				errorMessage(
					failure,
					__( 'The job could not be changed.', 'sortcapy' )
				)
			);
		} finally {
			setBusy( null );
		}
	};

	const progress = job.total > 0 ? Math.min( 1, job.handled / job.total ) : 1;
	const waitingUntil =
		job.status === 'running' && job.next_allowed_at
			? job.next_allowed_at
			: null;

	return (
		<Card
			data-testid={ `sortcapy-bulk-job-${ job.id }` }
			data-status={ job.status }
		>
			<CardHeader>
				<CardTitle className="sc:flex sc:items-center sc:gap-2">
					{ job.source_label }
					<Badge
						variant={
							job.status === 'failed'
								? 'destructive'
								: 'secondary'
						}
					>
						{ statusLabel( job.status ) }
					</Badge>
					{ job.from_network && (
						<Badge
							variant="outline"
							data-testid="sortcapy-bulk-from-network"
						>
							{ __( 'Started from the network', 'sortcapy' ) }
						</Badge>
					) }
				</CardTitle>
				<CardAction className="sc:text-sm sc:text-muted-foreground">
					{ sprintf(
						/* translators: %s: date and time. */
						__( 'Started %s', 'sortcapy' ),
						formatDateTime( job.created_at )
					) }
				</CardAction>
			</CardHeader>
			<CardContent className="sc:flex sc:flex-col sc:gap-3">
				<div
					role="progressbar"
					aria-label={ __( 'Progress', 'sortcapy' ) }
					aria-valuemin={ 0 }
					aria-valuemax={ job.total }
					aria-valuenow={ job.handled }
					className="sc:h-3 sc:w-full sc:overflow-hidden sc:rounded-full sc:bg-muted"
				>
					<div
						className="sc:h-full sc:rounded-full sc:bg-primary sc:transition-all"
						style={ {
							width: `${ Math.round( progress * 100 ) }%`,
						} }
					/>
				</div>
				<p data-testid="sortcapy-bulk-progress">
					{ sprintf(
						/* translators: 1: items handled, 2: items selected, 3: sorted, 4: skipped, 5: failed. */
						__(
							'%1$s of %2$s handled: %3$s sorted, %4$s skipped, %5$s failed.',
							'sortcapy'
						),
						formatNumber( job.handled ),
						formatNumber( job.total ),
						formatNumber( job.processed ),
						formatNumber( job.skipped ),
						formatNumber( job.failed )
					) }
				</p>
				<p className="sc:text-sm sc:text-muted-foreground">
					{ job.estimate
						? sprintf(
								/* translators: 1: cost so far, 2: low estimate, 3: high estimate. */
								__(
									'Spent so far: %1$s (estimate: %2$s to %3$s).',
									'sortcapy'
								),
								costOrBilledBy( job.spent_nanos, billedBy ),
								formatCost( job.estimate.low_nanos ),
								formatCost( job.estimate.high_nanos )
							)
						: sprintf(
								/* translators: %s: cost so far. */
								__( 'Spent so far: %s.', 'sortcapy' ),
								costOrBilledBy( job.spent_nanos, billedBy )
							) }
					{ job.status === 'running' &&
						job.eta_seconds !== null &&
						' ' +
							sprintf(
								/* translators: %s: remaining time, e.g. "12 minutes". */
								__( 'About %s left.', 'sortcapy' ),
								formatDuration( job.eta_seconds )
							) }
				</p>

				{ waitingUntil && (
					<Alert>
						<Clock aria-hidden="true" />
						<AlertDescription>
							{ sprintf(
								/* translators: %s: time of the next batch. */
								__(
									'The provider asked SortCapy to slow down. The next batch starts at %s.',
									'sortcapy'
								),
								formatDateTime( waitingUntil )
							) }
						</AlertDescription>
					</Alert>
				) }

				{ job.status === 'failed' && job.error_message && (
					<Alert variant="destructive">
						<CircleAlert aria-hidden="true" />
						<AlertTitle>
							{ __( 'The job stopped', 'sortcapy' ) }
						</AlertTitle>
						<AlertDescription>
							<p>{ job.error_message }</p>
							<p>
								{ __(
									'Fix the cause, then resume: the job carries on where it stopped.',
									'sortcapy'
								) }
							</p>
						</AlertDescription>
					</Alert>
				) }

				{ job.stalled && (
					<Alert data-testid="sortcapy-bulk-stalled">
						<CircleAlert aria-hidden="true" />
						<AlertTitle>
							{ __( 'No progress for two minutes', 'sortcapy' ) }
						</AlertTitle>
						<AlertDescription>
							<p>
								{ __(
									'The background queue does not seem to run on this site (WP-Cron disabled, or no visits). Keep this page open, or run this command on the server:',
									'sortcapy'
								) }
							</p>
							<code className="sc:rounded sc:bg-muted sc:px-1.5 sc:py-0.5">
								{ RUN_QUEUE_COMMAND }
							</code>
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
			<CardFooter className="sc:flex sc:flex-wrap sc:gap-2">
				{ job.status === 'running' && (
					<Button
						variant="outline"
						onClick={ () => operate( 'pause' ) }
						disabled={ busy !== null }
					>
						{ busy === 'pause' ? (
							<Loader2
								className="sc:animate-spin"
								aria-hidden="true"
							/>
						) : (
							<Pause aria-hidden="true" />
						) }
						{ __( 'Pause', 'sortcapy' ) }
					</Button>
				) }
				{ ( job.status === 'paused' || job.status === 'failed' ) && (
					<Button
						onClick={ () => operate( 'resume' ) }
						disabled={ busy !== null }
					>
						{ busy === 'resume' ? (
							<Loader2
								className="sc:animate-spin"
								aria-hidden="true"
							/>
						) : (
							<Play aria-hidden="true" />
						) }
						{ __( 'Resume', 'sortcapy' ) }
					</Button>
				) }
				<Button
					variant="ghost"
					onClick={ () => operate( 'cancel' ) }
					disabled={ busy !== null }
				>
					<X aria-hidden="true" />
					{ __( 'Cancel the job', 'sortcapy' ) }
				</Button>
			</CardFooter>
		</Card>
	);
}
