/**
 * External dependencies
 */
import { useEffect, useMemo, useState } from 'react';
import { CircleAlert } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { fetchCalibration, type CalibrationResponse } from '@/api/quality';
import { WithIllustration } from '@/components/brand/Illustration';
import { ScreenTitle } from '@/components/brand/ScreenTitle';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import {
	Select,
	SelectContent,
	SelectItem,
	SelectTrigger,
	SelectValue,
} from '@/components/ui/select';
import { errorMessage } from '@/lib/errors';
import { CalibrationCard } from './quality/CalibrationCard';
import { ExportCard } from './quality/ExportCard';
import { ModelVersionsCard } from './quality/ModelVersionsCard';
import { ShadowComparisonCard } from './quality/ShadowComparisonCard';

export const QUALITY_PERIODS = [ 30, 90, 180, 365 ] as const;

type State =
	| { status: 'loading'; data?: CalibrationResponse }
	| { status: 'error'; message: string }
	| { status: 'success'; data: CalibrationResponse };

/**
 * SortCapy > Quality: calibration of each Source's thresholds from human
 * feedback (with a suggestion applied in one click after a preview), the
 * shadow model next to the active one (lot 20.2), the comparison of model
 * versions, and the export of the labelled data.
 *
 * @param props            Props.
 * @param props.canManage  Whether the user has manage_sortcapy (apply, export).
 * @param props.demo       Demo mode: sample figures, nothing to apply.
 * @param props.exportBase admin-post.php export link (data-export-url), if allowed.
 */
export function QualityScreen( {
	canManage = true,
	demo = false,
	exportBase = '',
}: {
	canManage?: boolean;
	demo?: boolean;
	exportBase?: string;
} ) {
	const [ days, setDays ] = useState< number >( 90 );
	const [ source, setSource ] = useState( '' );
	const [ version, setVersion ] = useState( 0 );
	const [ state, setState ] = useState< State >( { status: 'loading' } );

	useEffect( () => {
		let cancelled = false;
		setState( ( current ) => ( {
			status: 'loading',
			data: current.status === 'success' ? current.data : undefined,
		} ) );
		fetchCalibration( source, days )
			.then( ( data ) => {
				if ( ! cancelled ) {
					setState( { status: 'success', data } );
					if ( ! source && data.calibration ) {
						setSource( data.calibration.source );
					}
				}
			} )
			.catch( ( failure: unknown ) => {
				if ( ! cancelled ) {
					setState( {
						status: 'error',
						message: errorMessage(
							failure,
							__(
								'The calibration could not be loaded.',
								'sortcapy'
							)
						),
					} );
				}
			} );
		return () => {
			cancelled = true;
		};
	}, [ source, days, version ] );

	const periodLabels = useMemo(
		() => ( {
			30: __( '30 days', 'sortcapy' ),
			90: __( '90 days', 'sortcapy' ),
			180: __( '180 days', 'sortcapy' ),
			365: __( '1 year', 'sortcapy' ),
		} ),
		[]
	);

	const data =
		state.status === 'success' || state.status === 'loading'
			? state.data
			: undefined;
	const calibration =
		data?.calibration && data.calibration.source === source
			? data.calibration
			: null;

	return (
		<div className="sc:flex sc:max-w-6xl sc:flex-col sc:gap-6 sc:py-4">
			<header className="sc:flex sc:flex-wrap sc:items-end sc:gap-4">
				<ScreenTitle>{ __( 'Quality', 'sortcapy' ) }</ScreenTitle>
				{ data && data.sources.length > 0 && (
					<div className="sc:flex sc:flex-col sc:gap-1.5">
						<Label htmlFor="sortcapy-quality-source">
							{ __( 'Source', 'sortcapy' ) }
						</Label>
						<Select value={ source } onValueChange={ setSource }>
							<SelectTrigger
								id="sortcapy-quality-source"
								className="sc:w-56"
							>
								<SelectValue />
							</SelectTrigger>
							<SelectContent>
								{ data.sources.map( ( item ) => (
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
				) }
				<div
					className="sc:ml-auto sc:flex sc:gap-1"
					role="group"
					aria-label={ __( 'Period', 'sortcapy' ) }
				>
					{ QUALITY_PERIODS.map( ( period ) => (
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

			{ state.status === 'error' && (
				<WithIllustration name="api-error">
					<Alert variant="destructive">
						<CircleAlert aria-hidden="true" />
						<AlertTitle>
							{ __(
								'The calibration could not be loaded',
								'sortcapy'
							) }
						</AlertTitle>
						<AlertDescription>
							<p>{ state.message }</p>
							<Button
								size="sm"
								variant="outline"
								onClick={ () => setVersion( ( v ) => v + 1 ) }
							>
								{ __( 'Try again', 'sortcapy' ) }
							</Button>
						</AlertDescription>
					</Alert>
				</WithIllustration>
			) }

			{ state.status === 'loading' && ! calibration && (
				<p className="sc:text-sm sc:text-muted-foreground">
					{ __( 'Loading the calibration…', 'sortcapy' ) }
				</p>
			) }

			{ calibration && (
				<CalibrationCard
					report={ calibration }
					canManage={ canManage }
					demo={ demo }
					onApplied={ () => setVersion( ( v ) => v + 1 ) }
				/>
			) }

			{ source && (
				<ShadowComparisonCard
					source={ source }
					days={ days }
					canManage={ canManage }
					demo={ demo }
				/>
			) }

			{ source && <ModelVersionsCard source={ source } days={ days } /> }

			{ canManage && exportBase && ! demo && (
				<ExportCard
					base={ exportBase }
					sources={ data?.sources ?? [] }
				/>
			) }
		</div>
	);
}
