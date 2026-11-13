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
	fetchShadowComparison,
	type ShadowComparisonReport,
	type ShadowComparisonRow,
} from '@/api/quality';
import { switchModel } from '@/api/settings';
import { ApproxValue } from '@/components/ApproxValue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
	Card,
	CardContent,
	CardDescription,
	CardHeader,
	CardTitle,
} from '@/components/ui/card';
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
import {
	formatCost,
	formatDay,
	formatMs,
	formatNumber,
	formatPercent,
	formatPricePerMillion,
} from '@/lib/format';

type State =
	| { status: 'loading' }
	| { status: 'error'; message: string }
	| { status: 'success'; report: ShadowComparisonReport };

/**
 * Why an item has no shadow answer, in words.
 *
 * @param code Skip reason or error code.
 */
export function skipLabel( code: string ): string {
	switch ( code ) {
		case 'cap_reached':
			return __( 'monthly cap reached', 'sortcapy' );
		case 'gone':
			return __( 'item deleted', 'sortcapy' );
		case 'changed':
			return __( 'edited since', 'sortcapy' );
		case 'prompt_changed':
			return __( 'categories changed since', 'sortcapy' );
		case 'too_long':
			return __( 'text too long for the model', 'sortcapy' );
		case 'paused':
			return __( 'calls paused', 'sortcapy' );
		case 'same_model':
			return __( 'same model as the active one', 'sortcapy' );
		case 'no_key':
			return __( 'no key', 'sortcapy' );
		case 'blocked':
			return __( 'declined by the provider', 'sortcapy' );
		default:
			return sprintf(
				/* translators: %s: error code, such as timeout. */
				__( 'error (%s)', 'sortcapy' ),
				code
			);
	}
}

/**
 * "92.0 % on 41", or a dash.
 *
 * @param share Share right.
 * @param count Items it rests on.
 */
function onCount( share: number | null, count: number ): string {
	return count > 0
		? sprintf(
				/* translators: 1: share, 2: number of items. */
				__( '%1$s on %2$s', 'sortcapy' ),
				formatPercent( share, 1 ),
				formatNumber( count )
			)
		: '—';
}

/**
 * The confirmation of "Switch to this model": both prices, what it would
 * cost, the thresholds tuned for the other model, and the swap.
 *
 * @param props            Props.
 * @param props.report     Comparison.
 * @param props.row        Shadow model to switch to.
 * @param props.onClose    Called when closed without switching.
 * @param props.onSwitched Called once switched.
 */
function SwitchDialog( {
	report,
	row,
	onClose,
	onSwitched,
}: {
	report: ShadowComparisonReport;
	row: ShadowComparisonRow;
	onClose: () => void;
	onSwitched: () => void;
} ) {
	const [ saving, setSaving ] = useState( false );
	const [ error, setError ] = useState< string | null >( null );

	const confirm = async () => {
		setSaving( true );
		setError( null );
		try {
			await switchModel();
			onSwitched();
		} catch ( failure ) {
			setError(
				errorMessage(
					failure,
					__( 'The model could not be switched.', 'sortcapy' )
				)
			);
			setSaving( false );
		}
	};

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
				className="sc:sm:max-w-xl"
				data-testid="sortcapy-switch-model"
			>
				<DialogHeader>
					<DialogTitle>
						{ sprintf(
							/* translators: %s: model name. */
							__( 'Switch to %s?', 'sortcapy' ),
							row.model_label
						) }
					</DialogTitle>
					<DialogDescription>
						{ sprintf(
							/* translators: 1: new active model, 2: provider, 3: current active model. */
							__(
								'%1$s (%2$s) becomes the active model and decides for every new item. %3$s becomes the shadow model, with the same share and cap, so the comparison goes on and you can switch back.',
								'sortcapy'
							),
							row.model_label,
							row.provider_label,
							report.active.model_label
						) }
					</DialogDescription>
				</DialogHeader>
				<ul className="sc:m-0 sc:flex sc:list-disc sc:flex-col sc:gap-2 sc:ps-5 sc:text-sm">
					<li>
						{ sprintf(
							/* translators: 1: model, 2: price, 3: model, 4: price. */
							__(
								'Price per million input tokens: %1$s %2$s, %3$s %4$s.',
								'sortcapy'
							),
							report.active.model_label,
							formatPricePerMillion( report.active.price ),
							row.model_label,
							row.price === null
								? '—'
								: formatPricePerMillion( row.price )
						) }
					</li>
					{ row.cost.switch_month !== null && (
						<li>
							{ sprintf(
								/* translators: %s: amount in USD. */
								__(
									'At the last 30 days’ traffic, about %s in 30 days.',
									'sortcapy'
								),
								formatCost( row.cost.switch_month )
							) }
						</li>
					) }
					<li>
						{ __(
							'The thresholds stay as they are, tuned on the current model: check the calibration and the review queue in the days after switching.',
							'sortcapy'
						) }
					</li>
				</ul>
				{ ! row.enough_checked && (
					<Alert>
						<TriangleAlert aria-hidden="true" />
						<AlertDescription>
							{ sprintf(
								/* translators: 1: checked items, 2: items needed. */
								__(
									'Only %1$s of the compared items were checked by a person (%2$s are needed for a reliable accuracy).',
									'sortcapy'
								),
								formatNumber( row.checked ),
								formatNumber( report.min_checked )
							) }
						</AlertDescription>
					</Alert>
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
						disabled={ saving }
						onClick={ () => void confirm() }
					>
						{ saving && (
							<Loader2
								className="sc:animate-spin"
								aria-hidden="true"
							/>
						) }
						{ __( 'Switch to this model', 'sortcapy' ) }
					</Button>
				</DialogFooter>
			</DialogContent>
		</Dialog>
	);
}

/**
 * One shadow model next to the active one, on the same items.
 *
 * @param props           Props.
 * @param props.report    Comparison.
 * @param props.row       Shadow model.
 * @param props.canSwitch Whether "Switch to this model" is offered.
 * @param props.onSwitch  Opens the confirmation.
 */
function Comparison( {
	report,
	row,
	canSwitch,
	onSwitch,
}: {
	report: ShadowComparisonReport;
	row: ShadowComparisonRow;
	canSwitch: boolean;
	onSwitch: () => void;
} ) {
	const lines: Array< {
		key: string;
		label: string;
		active: React.ReactNode;
		shadow: React.ReactNode;
	} > = [
		{
			key: 'accuracy',
			label: __( 'Accuracy on checked items', 'sortcapy' ),
			active: onCount( row.accuracy.active, row.checked ),
			shadow: onCount( row.accuracy.shadow, row.checked ),
		},
		{
			key: 'confidence',
			label: __( 'Mean confidence', 'sortcapy' ),
			active: formatPercent( row.mean_confidence.active ),
			shadow: formatPercent( row.mean_confidence.shadow ),
		},
		{
			key: 'auto',
			label: __(
				'Acted on automatically (today’s thresholds)',
				'sortcapy'
			),
			active: formatPercent( row.auto_share.active ),
			shadow: formatPercent( row.auto_share.shadow ),
		},
		{
			key: 'p50',
			label: __( 'Latency (median)', 'sortcapy' ),
			active: (
				<ApproxValue
					value={ formatMs( row.latency.active.p50 ) }
					approximate
				/>
			),
			shadow: (
				<ApproxValue
					value={ formatMs( row.latency.shadow.p50 ) }
					approximate
				/>
			),
		},
		{
			key: 'p95',
			label: __( 'Latency (95th percentile)', 'sortcapy' ),
			active: (
				<ApproxValue
					value={ formatMs( row.latency.active.p95 ) }
					approximate
				/>
			),
			shadow: (
				<ApproxValue
					value={ formatMs( row.latency.shadow.p95 ) }
					approximate
				/>
			),
		},
		{
			key: 'cost',
			label: __( 'Cost per 1,000 items', 'sortcapy' ),
			active:
				row.cost.active_per_1000 === null
					? '—'
					: formatCost( row.cost.active_per_1000 ),
			shadow:
				row.cost.shadow_per_1000 === null
					? '—'
					: formatCost( row.cost.shadow_per_1000 ),
		},
		{
			key: 'price',
			label: __( 'Price per million input tokens', 'sortcapy' ),
			active: formatPricePerMillion( report.active.price ),
			shadow:
				row.price === null ? '—' : formatPricePerMillion( row.price ),
		},
	];
	const skipped = Object.entries( row.skipped );
	const activeMonth =
		row.cost.active_per_1000 === null
			? null
			: Math.round(
					( row.cost.active_per_1000 * report.month_decisions ) / 1000
				);

	return (
		<section
			className="sc:flex sc:flex-col sc:gap-4"
			data-testid="sortcapy-shadow-comparison"
		>
			<div className="sc:flex sc:flex-wrap sc:items-center sc:gap-2">
				<h3 className="sc:m-0 sc:text-base sc:font-medium">
					{ sprintf(
						/* translators: 1: active model, 2: shadow model, 3: shadow provider. */
						__( '%1$s and %2$s (%3$s)', 'sortcapy' ),
						report.active.model_label,
						row.model_label,
						row.provider_label
					) }
				</h3>
				{ row.current ? (
					<Badge variant="secondary">
						{ __( 'Current shadow model', 'sortcapy' ) }
					</Badge>
				) : (
					<Badge variant="outline">
						{ __( 'Earlier shadow model', 'sortcapy' ) }
					</Badge>
				) }
			</div>
			<p className="sc:m-0 sc:text-sm" data-testid="sortcapy-agreement">
				{ row.pairs > 0
					? sprintf(
							/* translators: 1: share of items, 2: number of items, 3: first day, 4: last day. */
							__(
								'Both models put %1$s of %2$s items in the same category (%3$s – %4$s).',
								'sortcapy'
							),
							formatPercent( row.agreement, 1 ),
							formatNumber( row.pairs ),
							formatDay( row.first_seen.slice( 0, 10 ) ),
							formatDay( row.last_seen.slice( 0, 10 ) )
						)
					: __( 'No item answered by both models yet.', 'sortcapy' ) }
			</p>
			{ ( row.mixed_inputs ?? 0 ) > 0 && (
				<p
					className="sc:m-0 sc:text-sm sc:text-muted-foreground"
					data-testid="sortcapy-mixed-inputs"
				>
					{ row.agreement_same === null ||
					row.agreement_same === undefined
						? sprintf(
								/* translators: %s: number of items. */
								__(
									'Compared on different inputs: only one of the models read the images of %s items.',
									'sortcapy'
								),
								formatNumber( row.mixed_inputs ?? 0 )
							)
						: sprintf(
								/* translators: 1: number of items, 2: share of items. */
								__(
									'Compared on different inputs: only one of the models read the images of %1$s items. On the items both read alike, they agree on %2$s.',
									'sortcapy'
								),
								formatNumber( row.mixed_inputs ?? 0 ),
								formatPercent( row.agreement_same, 1 )
							) }
				</p>
			) }
			{ ! row.enough_checked && row.pairs > 0 && (
				<p className="sc:m-0 sc:text-sm sc:text-muted-foreground">
					{ sprintf(
						/* translators: 1: checked items, 2: items needed. */
						__(
							'Not enough checked items yet (%1$s of %2$s): read the accuracy as a hint. Confirm or correct items in the review queue to sharpen it.',
							'sortcapy'
						),
						formatNumber( row.checked ),
						formatNumber( report.min_checked )
					) }
				</p>
			) }

			<Table>
				<TableHeader>
					<TableRow>
						<TableHead />
						<TableHead>
							{ sprintf(
								/* translators: %s: model name. */
								__( 'Active: %s', 'sortcapy' ),
								report.active.model_label
							) }
						</TableHead>
						<TableHead>
							{ sprintf(
								/* translators: %s: model name. */
								__( 'Shadow: %s', 'sortcapy' ),
								row.model_label
							) }
						</TableHead>
					</TableRow>
				</TableHeader>
				<TableBody>
					{ lines.map( ( line ) => (
						<TableRow key={ line.key }>
							<TableCell>{ line.label }</TableCell>
							<TableCell>{ line.active }</TableCell>
							<TableCell>{ line.shadow }</TableCell>
						</TableRow>
					) ) }
				</TableBody>
			</Table>
			<p className="sc:m-0 sc:text-xs sc:text-muted-foreground">
				{ __(
					'The shadow model answers in the background, with a longer timeout than a visitor’s request: its latency is an indication.',
					'sortcapy'
				) }
			</p>

			{ row.disagreements.length > 0 && (
				<div className="sc:flex sc:flex-col sc:gap-2">
					<h4 className="sc:m-0 sc:text-sm sc:font-medium">
						{ __( 'Most frequent disagreements', 'sortcapy' ) }
					</h4>
					<Table>
						<TableHeader>
							<TableRow>
								<TableHead>
									{ __( 'Active model said', 'sortcapy' ) }
								</TableHead>
								<TableHead>
									{ __( 'Shadow model said', 'sortcapy' ) }
								</TableHead>
								<TableHead>
									{ __( 'Items', 'sortcapy' ) }
								</TableHead>
							</TableRow>
						</TableHeader>
						<TableBody>
							{ row.disagreements.map( ( item ) => (
								<TableRow
									key={ `${ item.active }|${ item.shadow }` }
								>
									<TableCell>
										<code>{ item.active }</code>
									</TableCell>
									<TableCell>
										<code>{ item.shadow }</code>
									</TableCell>
									<TableCell>
										{ formatNumber( item.count ) }
									</TableCell>
								</TableRow>
							) ) }
						</TableBody>
					</Table>
				</div>
			) }

			{ row.checked > 0 && (
				<div className="sc:flex sc:flex-col sc:gap-2">
					<h4 className="sc:m-0 sc:text-sm sc:font-medium">
						{ __( 'Calibration on checked items', 'sortcapy' ) }
					</h4>
					<Table>
						<TableHeader>
							<TableRow>
								<TableHead>
									{ __( 'Confidence', 'sortcapy' ) }
								</TableHead>
								<TableHead>
									{ __( 'Active: right', 'sortcapy' ) }
								</TableHead>
								<TableHead>
									{ __( 'Shadow: right', 'sortcapy' ) }
								</TableHead>
							</TableRow>
						</TableHeader>
						<TableBody>
							{ row.calibration.map( ( band ) => (
								<TableRow key={ band.from }>
									<TableCell>
										{ sprintf(
											/* translators: 1: lower bound, 2: upper bound. */
											__( '%1$s – %2$s', 'sortcapy' ),
											formatPercent( band.from ),
											formatPercent( band.to )
										) }
									</TableCell>
									<TableCell>
										{ onCount(
											band.active.answers > 0
												? band.active.correct /
														band.active.answers
												: null,
											band.active.answers
										) }
									</TableCell>
									<TableCell>
										{ onCount(
											band.shadow.answers > 0
												? band.shadow.correct /
														band.shadow.answers
												: null,
											band.shadow.answers
										) }
									</TableCell>
								</TableRow>
							) ) }
						</TableBody>
					</Table>
				</div>
			) }

			{ skipped.length > 0 && (
				<p
					className="sc:m-0 sc:text-sm sc:text-muted-foreground"
					data-testid="sortcapy-shadow-skipped"
				>
					{ sprintf(
						/* translators: %s: list of reasons with their number of items. */
						__( 'Without a shadow answer: %s.', 'sortcapy' ),
						skipped
							.map(
								( [ code, count ] ) =>
									`${ formatNumber( count ) } ${ skipLabel(
										code
									) }`
							)
							.join( ', ' )
					) }
				</p>
			) }

			{ row.cost.switch_month !== null && (
				<p
					className="sc:m-0 sc:text-sm"
					data-testid="sortcapy-switch-cost"
				>
					{ activeMonth === null
						? sprintf(
								/* translators: %s: amount in USD. */
								__(
									'With this model for every item, about %s in 30 days at the last 30 days’ traffic.',
									'sortcapy'
								),
								formatCost( row.cost.switch_month )
							)
						: sprintf(
								/* translators: 1: amount in USD, 2: amount in USD. */
								__(
									'With this model for every item, about %1$s in 30 days at the last 30 days’ traffic, against about %2$s now.',
									'sortcapy'
								),
								formatCost( row.cost.switch_month ),
								formatCost( activeMonth )
							) }
				</p>
			) }

			{ canSwitch && row.current && (
				<div>
					<Button type="button" onClick={ onSwitch }>
						{ __( 'Switch to this model', 'sortcapy' ) }
					</Button>
				</div>
			) }
		</section>
	);
}

/**
 * SortCapy > Quality, "Shadow model" (lot 20.2): the active model and the
 * shadow model on the same items: agreement, accuracy on checked items,
 * calibration, latency and cost, then "Switch to this model".
 *
 * @param props           Props.
 * @param props.source    Source identifier ('' for all).
 * @param props.days      Period.
 * @param props.canManage Whether the user may switch (manage_sortcapy).
 * @param props.demo      Demo mode: sample figures, nothing to switch.
 */
export function ShadowComparisonCard( {
	source,
	days,
	canManage,
	demo,
}: {
	source: string;
	days: number;
	canManage: boolean;
	demo: boolean;
} ) {
	const [ state, setState ] = useState< State >( { status: 'loading' } );
	const [ version, setVersion ] = useState( 0 );
	const [ switching, setSwitching ] = useState< ShadowComparisonRow | null >(
		null
	);
	const [ switched, setSwitched ] = useState( false );

	useEffect( () => {
		let cancelled = false;
		setState( { status: 'loading' } );
		fetchShadowComparison( source, days )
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
								'The comparison could not be loaded.',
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

	const report = state.status === 'success' ? state.report : null;
	const canSwitch =
		canManage &&
		! demo &&
		report !== null &&
		report.shadow.enabled &&
		report.shadow.state !== 'same_model';

	return (
		<Card data-testid="sortcapy-shadow-comparison-card">
			<CardHeader>
				<CardTitle>{ __( 'Shadow model', 'sortcapy' ) }</CardTitle>
				<CardDescription>
					{ __(
						'A second model classifies a sample of the real traffic again, in the background, and decides nothing. Compare both on the same items before you switch.',
						'sortcapy'
					) }
				</CardDescription>
			</CardHeader>
			<CardContent className="sc:flex sc:flex-col sc:gap-6">
				{ state.status === 'loading' && (
					<p className="sc:text-sm sc:text-muted-foreground">
						{ __( 'Loading the comparison…', 'sortcapy' ) }
					</p>
				) }
				{ state.status === 'error' && (
					<Alert variant="destructive">
						<CircleAlert aria-hidden="true" />
						<AlertDescription>{ state.message }</AlertDescription>
					</Alert>
				) }
				{ switched && (
					<Alert data-testid="sortcapy-switched">
						<AlertTitle>
							{ __( 'Model switched', 'sortcapy' ) }
						</AlertTitle>
						<AlertDescription>
							{ __(
								'New items are classified by the new active model, and the previous one keeps answering in the shadow.',
								'sortcapy'
							) }
						</AlertDescription>
					</Alert>
				) }
				{ report && report.comparisons.length === 0 && (
					<p
						className="sc:text-sm sc:text-muted-foreground"
						data-testid="sortcapy-shadow-empty"
					>
						{ report.shadow.enabled
							? __(
									'No answer of the shadow model yet for this source and period. It answers a sample of the new items, in the background.',
									'sortcapy'
								)
							: __(
									'No shadow model is set. Choose one in SortCapy > Settings to compare two models on your real traffic.',
									'sortcapy'
								) }
					</p>
				) }
				{ report &&
					report.comparisons.map( ( row ) => (
						<Comparison
							key={ `${ row.provider }|${ row.model }` }
							report={ report }
							row={ row }
							canSwitch={ canSwitch }
							onSwitch={ () => setSwitching( row ) }
						/>
					) ) }
				{ report && switching && (
					<SwitchDialog
						report={ report }
						row={ switching }
						onClose={ () => setSwitching( null ) }
						onSwitched={ () => {
							setSwitching( null );
							setSwitched( true );
							setVersion( ( value ) => value + 1 );
						} }
					/>
				) }
			</CardContent>
		</Card>
	);
}
