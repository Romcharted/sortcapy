/**
 * External dependencies
 */
import { useEffect, useState } from 'react';
import { CircleAlert, Loader2, TriangleAlert } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	previewThresholds,
	thresholdUpdate,
	type CalibrationReport,
	type Preview,
	type ThresholdChange,
} from '@/api/quality';
import { updateSource } from '@/api/sources';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
	Dialog,
	DialogContent,
	DialogDescription,
	DialogFooter,
	DialogHeader,
	DialogTitle,
} from '@/components/ui/dialog';
import {
	Table,
	TableBody,
	TableCell,
	TableHead,
	TableHeader,
	TableRow,
} from '@/components/ui/table';
import { errorMessage } from '@/lib/errors';
import { formatNumber, formatPercent } from '@/lib/format';

/**
 * Name of a changed threshold.
 *
 * @param change Change.
 */
export function changeName( change: ThresholdChange ): string {
	if ( change.setting === 'auto_threshold' ) {
		return __( 'Automatic threshold', 'sortcapy' );
	}
	if ( change.setting === 'review_floor' ) {
		return __( 'Review threshold', 'sortcapy' );
	}
	return sprintf(
		/* translators: %s: category name. */
		__( 'Automatic threshold of “%s”', 'sortcapy' ),
		change.label
	);
}

/**
 * "x wrong out of y checked".
 *
 * @param wrong   Wrong answers.
 * @param checked Checked answers.
 */
function wrongOf( wrong: number, checked: number ): string {
	return sprintf(
		/* translators: 1: wrong answers, 2: checked answers. */
		__( '%1$s wrong out of %2$s checked', 'sortcapy' ),
		formatNumber( wrong ),
		formatNumber( checked )
	);
}

/**
 * Preview of the suggested thresholds, then their application: each change,
 * a clear warning when an automatic threshold goes down by more than 0.10,
 * and what the new thresholds would have done over the same period.
 *
 * @param props           Props.
 * @param props.report    Calibration holding the proposal.
 * @param props.onClose   Called when the dialog closes without saving.
 * @param props.onApplied Called once the thresholds are saved.
 */
export function ApplyThresholdsDialog( {
	report,
	onClose,
	onApplied,
}: {
	report: CalibrationReport;
	onClose: () => void;
	onApplied: () => void;
} ) {
	const [ preview, setPreview ] = useState< Preview | null >( null );
	const [ error, setError ] = useState< string | null >( null );
	const [ saving, setSaving ] = useState( false );

	useEffect( () => {
		let cancelled = false;
		previewThresholds( report.source, report.proposed, report.days )
			.then( ( result ) => {
				if ( ! cancelled ) {
					setPreview( result );
				}
			} )
			.catch( ( failure: unknown ) => {
				if ( ! cancelled ) {
					setError(
						errorMessage(
							failure,
							__( 'The preview could not be loaded.', 'sortcapy' )
						)
					);
				}
			} );
		return () => {
			cancelled = true;
		};
	}, [ report ] );

	const apply = async () => {
		setSaving( true );
		setError( null );
		try {
			await updateSource(
				report.source,
				thresholdUpdate(
					report.proposed,
					report.categories.map( ( category ) => category.id )
				)
			);
			onApplied();
		} catch ( failure ) {
			setError(
				errorMessage(
					failure,
					__( 'The thresholds could not be saved.', 'sortcapy' )
				)
			);
			setSaving( false );
		}
	};

	const drops =
		preview?.changes.filter( ( change ) => change.big_drop ) ?? [];

	return (
		<Dialog
			open
			onOpenChange={ ( open ) => {
				if ( ! open && ! saving ) {
					onClose();
				}
			} }
		>
			<DialogContent
				className="sc:max-h-[85vh] sc:overflow-y-auto sc:sm:max-w-2xl"
				data-testid="sortcapy-apply-thresholds"
			>
				<DialogHeader>
					<DialogTitle>
						{ sprintf(
							/* translators: %s: source name. */
							__(
								'Apply the suggested thresholds to %s',
								'sortcapy'
							),
							report.label
						) }
					</DialogTitle>
					<DialogDescription>
						{ sprintf(
							/* translators: %s: number of days. */
							__(
								'What these thresholds would have done with the decisions of the last %s days. New items follow them as soon as you apply.',
								'sortcapy'
							),
							formatNumber( report.days )
						) }
					</DialogDescription>
				</DialogHeader>

				{ ! preview && ! error && (
					<p className="sc:flex sc:items-center sc:gap-2 sc:text-sm sc:text-muted-foreground">
						<Loader2
							className="sc:size-4 sc:animate-spin"
							aria-hidden="true"
						/>
						{ __( 'Computing the preview…', 'sortcapy' ) }
					</p>
				) }

				{ drops.length > 0 && (
					<Alert
						variant="destructive"
						data-testid="sortcapy-big-drop"
					>
						<TriangleAlert aria-hidden="true" />
						<AlertTitle>
							{ __(
								'An automatic threshold drops sharply',
								'sortcapy'
							) }
						</AlertTitle>
						<AlertDescription>
							<ul className="sc:list-disc sc:pl-4">
								{ drops.map( ( change ) => (
									<li
										key={
											change.category ?? change.setting
										}
									>
										{ sprintf(
											/* translators: 1: threshold name, 2: current value, 3: new value. */
											__(
												'%1$s: from %2$s to %3$s.',
												'sortcapy'
											),
											changeName( change ),
											formatPercent( change.current ),
											formatPercent( change.proposed )
										) }
									</li>
								) ) }
							</ul>
							<p>
								{ sprintf(
									/* translators: %s: drop, e.g. 10%. */
									__(
										'More than %s lower at once: many more items will be acted on without a human. Check the table below, or lower the threshold in steps from SortCapy > Integrations.',
										'sortcapy'
									),
									formatPercent( report.rules.big_drop )
								) }
							</p>
						</AlertDescription>
					</Alert>
				) }

				{ preview && (
					<>
						<section className="sc:flex sc:flex-col sc:gap-2">
							<h3 className="sc:text-sm sc:font-medium">
								{ __( 'Changes', 'sortcapy' ) }
							</h3>
							<ul
								className="sc:flex sc:flex-col sc:gap-1 sc:text-sm"
								data-testid="sortcapy-threshold-changes"
							>
								{ preview.changes.map( ( change ) => (
									<li
										key={
											change.category ?? change.setting
										}
									>
										{ sprintf(
											/* translators: 1: threshold name, 2: current value, 3: new value. */
											__(
												'%1$s: %2$s → %3$s',
												'sortcapy'
											),
											changeName( change ),
											formatPercent( change.current ),
											formatPercent( change.proposed )
										) }
									</li>
								) ) }
							</ul>
						</section>
						<Table data-testid="sortcapy-threshold-preview">
							<TableHeader>
								<TableRow>
									<TableHead>
										{ sprintf(
											/* translators: %s: number of days. */
											__( 'Last %s days', 'sortcapy' ),
											formatNumber( report.days )
										) }
									</TableHead>
									<TableHead>
										{ __( 'Now', 'sortcapy' ) }
									</TableHead>
									<TableHead>
										{ __(
											'With the suggestion',
											'sortcapy'
										) }
									</TableHead>
								</TableRow>
							</TableHeader>
							<TableBody>
								<TableRow>
									<TableCell>
										{ __(
											'Acted on automatically',
											'sortcapy'
										) }
									</TableCell>
									<TableCell>
										{ formatNumber( preview.current.auto ) }
									</TableCell>
									<TableCell>
										{ formatNumber(
											preview.proposed.auto
										) }
									</TableCell>
								</TableRow>
								<TableRow>
									<TableCell>
										{ __( 'Cautious action', 'sortcapy' ) }
									</TableCell>
									<TableCell>
										{ formatNumber(
											preview.current.suggested
										) }
									</TableCell>
									<TableCell>
										{ formatNumber(
											preview.proposed.suggested
										) }
									</TableCell>
								</TableRow>
								<TableRow>
									<TableCell>
										{ __( 'Held for review', 'sortcapy' ) }
									</TableCell>
									<TableCell>
										{ formatNumber(
											preview.current.pending_review
										) }
									</TableCell>
									<TableCell>
										{ formatNumber(
											preview.proposed.pending_review
										) }
									</TableCell>
								</TableRow>
								<TableRow>
									<TableCell>
										{ __(
											'Automatic actions a human checked',
											'sortcapy'
										) }
									</TableCell>
									<TableCell>
										{ wrongOf(
											preview.current.wrong_auto,
											preview.current.checked_auto
										) }
									</TableCell>
									<TableCell>
										{ wrongOf(
											preview.proposed.wrong_auto,
											preview.proposed.checked_auto
										) }
									</TableCell>
								</TableRow>
							</TableBody>
						</Table>
					</>
				) }

				{ error && (
					<Alert variant="destructive">
						<CircleAlert aria-hidden="true" />
						<AlertDescription>{ error }</AlertDescription>
					</Alert>
				) }

				<DialogFooter>
					<Button
						type="button"
						variant="outline"
						disabled={ saving }
						onClick={ onClose }
					>
						{ __( 'Cancel', 'sortcapy' ) }
					</Button>
					<Button
						type="button"
						disabled={ saving || ! preview }
						onClick={ () => void apply() }
					>
						{ saving && (
							<Loader2
								className="sc:animate-spin"
								aria-hidden="true"
							/>
						) }
						{ __( 'Apply these thresholds', 'sortcapy' ) }
					</Button>
				</DialogFooter>
			</DialogContent>
		</Dialog>
	);
}
