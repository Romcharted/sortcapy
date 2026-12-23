/**
 * External dependencies
 */
import { useEffect, useMemo, useState } from 'react';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { fetchCalibration, type CalibrationResponse } from '@/api/quality';
import { LoadError, Loading, Page } from '@/components/Page';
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
 * SortCapy > Accuracy: calibration of each Source's thresholds from human
 * feedback (with a suggestion applied in one click after a preview), the
 * shadow model next to the active one, the comparison of model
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
		<Page
			title={ __( 'Accuracy', 'sortcapy' ) }
			description={ __(
				'How often SortCapy is right, measured on the items you checked, and when it can act alone.',
				'sortcapy'
			) }
			actions={
				<>
					{ data && data.sources.length > 0 && (
						<div className="sc:flex sc:flex-col sc:gap-1.5">
							<Label htmlFor="sortcapy-quality-source">
								{ __( 'Integration', 'sortcapy' ) }
							</Label>
							<Select
								value={ source }
								onValueChange={ setSource }
							>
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
						className="sc:flex sc:gap-1"
						role="group"
						aria-label={ __( 'Period', 'sortcapy' ) }
					>
						{ QUALITY_PERIODS.map( ( period ) => (
							<Button
								key={ period }
								size="sm"
								variant={
									period === days ? 'secondary' : 'ghost'
								}
								aria-pressed={ period === days }
								onClick={ () => setDays( period ) }
							>
								{ periodLabels[ period ] }
							</Button>
						) ) }
					</div>
				</>
			}
		>
			{ state.status === 'error' && (
				<LoadError
					title={ __(
						'The calibration could not be loaded',
						'sortcapy'
					) }
					message={ state.message }
					onRetry={ () => setVersion( ( v ) => v + 1 ) }
				/>
			) }

			{ state.status === 'loading' && ! calibration && (
				<Loading
					label={ __( 'Loading the calibration…', 'sortcapy' ) }
				/>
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
		</Page>
	);
}
