/**
 * External dependencies
 */
import { useState } from 'react';
import type { ColumnDef } from '@tanstack/react-table';
import { SlidersHorizontal } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { Band, CalibrationReport, Suggestion } from '@/api/quality';
import { DataTable } from '@/components/DataTable';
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
import { formatNumber, formatPercent } from '@/lib/format';
import { BarChart, type Bar } from '../home/BarChart';
import { ApplyThresholdsDialog } from './ApplyThresholdsDialog';

interface ThresholdRow {
	key: string;
	scope: string;
	own: boolean;
	checked: number;
	accuracy: number | null;
	current: number;
	suggestion: Suggestion;
	/** Review threshold: precision is measured between it and the automatic one. */
	review: boolean;
}

/**
 * Bars of the accuracy per confidence band.
 *
 * @param bands Bands.
 */
export function bandBars( bands: Band[] ): Bar[] {
	return bands
		.filter( ( band ) => band.feedback > 0 )
		.map( ( band ) => ( {
			key: String( band.from ),
			label: `${ formatPercent( band.from ) } – ${ formatPercent(
				band.to
			) }`,
			value: band.accuracy ?? 0,
			display: formatPercent( band.accuracy ),
			detail: sprintf(
				/* translators: 1: number of checked answers, 2: mean confidence. */
				__( '%1$s checked, mean confidence %2$s', 'sortcapy' ),
				formatNumber( band.feedback ),
				formatPercent( band.mean_confidence )
			),
			marker: band.mean_confidence,
			markerDisplay: formatPercent( band.mean_confidence ),
		} ) );
}

/**
 * Why a threshold is (or is not) suggested, in one sentence.
 *
 * @param suggestion Suggestion.
 * @param rules      Rules of the report.
 * @param review     Whether it is the review threshold.
 */
export function suggestionReason(
	suggestion: Suggestion,
	rules: CalibrationReport[ 'rules' ],
	review: boolean
): string {
	if ( suggestion.threshold !== null && review ) {
		return sprintf(
			/* translators: 1: right answers, 2: checked answers, 3: share. */
			__(
				'%1$s of %2$s checked answers right between it and the automatic threshold (%3$s).',
				'sortcapy'
			),
			formatNumber( suggestion.correct ),
			formatNumber( suggestion.basis ),
			formatPercent( suggestion.precision, 1 )
		);
	}
	if ( suggestion.threshold !== null ) {
		return sprintf(
			/* translators: 1: right answers, 2: checked answers, 3: share. */
			__(
				'%1$s of %2$s checked answers right at or above it (%3$s).',
				'sortcapy'
			),
			formatNumber( suggestion.correct ),
			formatNumber( suggestion.basis ),
			formatPercent( suggestion.precision, 1 )
		);
	}
	if ( suggestion.reason === 'not_enough' ) {
		return sprintf(
			/* translators: %s: number of checked answers still needed. */
			_n(
				'Not enough feedback yet: %s more checked answer needed.',
				'Not enough feedback yet: %s more checked answers needed.',
				suggestion.missing,
				'sortcapy'
			),
			formatNumber( suggestion.missing )
		);
	}
	return sprintf(
		/* translators: 1: target share, e.g. 95%, 2: minimum number of checked answers. */
		__(
			'Never %1$s right on at least %2$s checked answers: keep the current threshold.',
			'sortcapy'
		),
		formatPercent( review ? rules.target_review : rules.target_auto ),
		formatNumber( rules.min_feedback )
	);
}

/**
 * Whether no threshold at all is suggested.
 *
 * @param report Calibration.
 */
export function nothingSuggested( report: CalibrationReport ): boolean {
	return (
		report.suggestion.auto_threshold.threshold === null &&
		report.suggestion.review_floor.threshold === null &&
		report.categories.every(
			( category ) => category.suggestion.threshold === null
		)
	);
}

/**
 * Rows of the thresholds table: the Source's automatic threshold, its
 * review threshold, then each category.
 *
 * @param report Calibration.
 */
export function thresholdRows( report: CalibrationReport ): ThresholdRow[] {
	return [
		{
			key: 'auto',
			scope: __( 'Automatic threshold (all categories)', 'sortcapy' ),
			own: false,
			checked: report.feedback,
			accuracy: report.accuracy,
			current: report.current.auto_threshold,
			suggestion: report.suggestion.auto_threshold,
			review: false,
		},
		{
			key: 'floor',
			scope: __( 'Review threshold', 'sortcapy' ),
			own: false,
			checked: report.feedback,
			accuracy: report.accuracy,
			current: report.current.review_floor,
			suggestion: report.suggestion.review_floor,
			review: true,
		},
		...report.categories.map( ( category ) => ( {
			key: `category:${ category.id }`,
			scope: category.label,
			own: category.own,
			checked: category.feedback,
			accuracy: category.accuracy,
			current: category.threshold,
			suggestion: category.suggestion,
			review: false,
		} ) ),
	];
}

/**
 * Calibration of one Source: accuracy per confidence band, the thresholds
 * suggested from human feedback and why, and the button that applies them
 * after a preview.
 *
 * @param props           Props.
 * @param props.report    Calibration.
 * @param props.canManage Whether the user may change the thresholds.
 * @param props.demo      Demo mode: sample data, nothing to apply.
 * @param props.onApplied Called after the thresholds were saved.
 */
export function CalibrationCard( {
	report,
	canManage,
	demo,
	onApplied,
}: {
	report: CalibrationReport;
	canManage: boolean;
	demo: boolean;
	onApplied: () => void;
} ) {
	const [ applying, setApplying ] = useState( false );
	const bars = bandBars( report.bands );

	const columns: ColumnDef< ThresholdRow >[] = [
		{
			accessorKey: 'scope',
			header: __( 'Threshold', 'sortcapy' ),
			cell: ( { row } ) => (
				<span className="sc:flex sc:flex-wrap sc:items-center sc:gap-2">
					{ row.original.scope }
					{ row.original.own && (
						<Badge variant="secondary">
							{ __( 'Own threshold', 'sortcapy' ) }
						</Badge>
					) }
				</span>
			),
		},
		{
			accessorKey: 'checked',
			meta: { align: 'right' },
			header: __( 'Checked', 'sortcapy' ),
			cell: ( { row } ) =>
				row.original.review ? '' : formatNumber( row.original.checked ),
		},
		{
			accessorKey: 'accuracy',
			meta: { align: 'right' },
			header: __( 'Accuracy', 'sortcapy' ),
			cell: ( { row } ) =>
				row.original.review
					? ''
					: formatPercent( row.original.accuracy, 1 ),
		},
		{
			accessorKey: 'current',
			meta: { align: 'right' },
			header: __( 'Now', 'sortcapy' ),
			cell: ( { row } ) => (
				<span className="sc:tabular-nums">
					{ formatPercent( row.original.current ) }
				</span>
			),
		},
		{
			id: 'suggested',
			meta: { align: 'right' },
			header: __( 'Suggested', 'sortcapy' ),
			cell: ( { row } ) => {
				const { threshold } = row.original.suggestion;
				if ( threshold === null ) {
					return (
						<span className="sc:text-muted-foreground">
							{ __( 'None', 'sortcapy' ) }
						</span>
					);
				}
				return (
					<span className="sc:font-medium sc:tabular-nums">
						{ formatPercent( threshold ) }
					</span>
				);
			},
		},
		{
			id: 'why',
			header: __( 'Based on', 'sortcapy' ),
			cell: ( { row } ) => (
				<span className="sc:block sc:min-w-56 sc:max-w-sm sc:text-xs sc:whitespace-normal sc:text-muted-foreground">
					{ suggestionReason(
						row.original.suggestion,
						report.rules,
						row.original.review
					) }
				</span>
			),
		},
	];

	return (
		<Card data-testid="sortcapy-calibration">
			<CardHeader>
				<CardTitle>{ __( 'Calibration', 'sortcapy' ) }</CardTitle>
				<CardDescription>
					{ sprintf(
						/* translators: 1: target share for automatic actions, 2: target share for cautious actions, 3: minimum number of checked answers. */
						__(
							'How often the model was right, for the answers a human checked. SortCapy suggests the lowest automatic threshold that was right at least %1$s of the time, the lowest review threshold right at least %2$s of the time in the cautious zone, each on at least %3$s checked answers.',
							'sortcapy'
						),
						formatPercent( report.rules.target_auto ),
						formatPercent( report.rules.target_review ),
						formatNumber( report.rules.min_feedback )
					) }
				</CardDescription>
			</CardHeader>
			<CardContent className="sc:flex sc:flex-col sc:gap-6">
				{ bars.length > 0 ? (
					<BarChart
						title={ sprintf(
							/* translators: %s: number of checked answers. */
							_n(
								'Accuracy by confidence (%s checked answer)',
								'Accuracy by confidence (%s checked answers)',
								report.feedback,
								'sortcapy'
							),
							formatNumber( report.feedback )
						) }
						bars={ bars }
						max={ 1 }
						orientation="horizontal"
						valueLabel={ __( 'Accuracy', 'sortcapy' ) }
						markerLabel={ __( 'Mean confidence', 'sortcapy' ) }
					/>
				) : (
					<p className="sc:text-sm sc:text-muted-foreground">
						{ __(
							'No checked answer for this source in this period: confirm or correct items in Review to calibrate its thresholds.',
							'sortcapy'
						) }
					</p>
				) }
				<DataTable
					label={ __( 'Thresholds', 'sortcapy' ) }
					columns={ columns }
					data={ thresholdRows( report ) }
					getRowId={ ( row ) => row.key }
					initialPageSize={ 25 }
				/>
				<p className="sc:text-xs sc:text-muted-foreground">
					{ __(
						'Only answers a human checked count. Automatic actions are rarely checked unless someone undoes them, so the high bands tend to look less accurate than they are: the suggestions err on the safe side.',
						'sortcapy'
					) }
				</p>
			</CardContent>
			{ canManage && (
				<CardFooter className="sc:flex sc:flex-wrap sc:items-center sc:gap-3">
					<Button
						disabled={ demo || ! report.changed }
						onClick={ () => setApplying( true ) }
					>
						<SlidersHorizontal aria-hidden="true" />
						{ __( 'Apply the suggestion…', 'sortcapy' ) }
					</Button>
					<span className="sc:text-sm sc:text-muted-foreground">
						{ demo &&
							__(
								'Demo mode: these are sample figures, there is nothing to apply.',
								'sortcapy'
							) }
						{ ! demo &&
							! report.changed &&
							( nothingSuggested( report )
								? __(
										'Nothing to suggest yet: more checked answers are needed.',
										'sortcapy'
									)
								: __(
										'The thresholds already follow the suggestion.',
										'sortcapy'
									) ) }
						{ ! demo &&
							report.changed &&
							__(
								'You will see what changes before anything is saved.',
								'sortcapy'
							) }
					</span>
				</CardFooter>
			) }
			{ applying && (
				<ApplyThresholdsDialog
					report={ report }
					onClose={ () => setApplying( false ) }
					onApplied={ () => {
						setApplying( false );
						onApplied();
					} }
				/>
			) }
		</Card>
	);
}
