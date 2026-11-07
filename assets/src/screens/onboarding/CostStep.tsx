/**
 * External dependencies
 */
import { useEffect, useState } from 'react';
import { CircleAlert, Loader2 } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { fetchMonthlyEstimate, type MonthlyEstimate } from '@/api/onboarding';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
	Table,
	TableBody,
	TableCell,
	TableHead,
	TableHeader,
	TableRow,
} from '@/components/ui/table';
import { errorMessage } from '@/lib/errors';
import { formatCost, formatNumber } from '@/lib/format';

/**
 * What sorting this site would cost per month: the items each available
 * Source received over the last 30 days, times the input tokens of a
 * request and the unit price. No provider is called for it.
 *
 * @param root0        Props.
 * @param root0.onBack Back to the key step.
 * @param root0.onNext Next step.
 */
export function CostStep( {
	onBack,
	onNext,
}: {
	onBack: () => void;
	onNext: () => void;
} ) {
	const [ estimate, setEstimate ] = useState< MonthlyEstimate | null >(
		null
	);
	const [ error, setError ] = useState< string | null >( null );

	useEffect( () => {
		let cancelled = false;
		fetchMonthlyEstimate()
			.then( ( value ) => ! cancelled && setEstimate( value ) )
			.catch(
				( caught: unknown ) =>
					! cancelled &&
					setError(
						errorMessage(
							caught,
							__(
								'The estimate could not be computed.',
								'sortcapy'
							)
						)
					)
			);
		return () => {
			cancelled = true;
		};
	}, [] );

	return (
		<>
			{ ! estimate && ! error && (
				<p className="sc:flex sc:items-center sc:gap-2 sc:text-muted-foreground">
					<Loader2
						className="sc:size-4 sc:animate-spin"
						aria-hidden="true"
					/>
					{ __( 'Counting what your site received…', 'sortcapy' ) }
				</p>
			) }
			{ error && (
				<Alert variant="destructive">
					<CircleAlert aria-hidden="true" />
					<AlertDescription>{ error }</AlertDescription>
				</Alert>
			) }
			{ estimate && <EstimateView estimate={ estimate } /> }
			<div className="sc:flex sc:flex-wrap sc:items-center sc:gap-3">
				<Button
					type="button"
					onClick={ onNext }
					data-testid="sortcapy-setup-next"
				>
					{ __( 'Finish', 'sortcapy' ) }
				</Button>
				<Button type="button" variant="ghost" onClick={ onBack }>
					{ __( 'Back', 'sortcapy' ) }
				</Button>
			</div>
		</>
	);
}

function EstimateView( { estimate }: { estimate: MonthlyEstimate } ) {
	return (
		<div className="sc:flex sc:flex-col sc:gap-4">
			<p
				className="sc:text-2xl sc:font-semibold"
				data-testid="sortcapy-setup-cost"
			>
				{ sprintf(
					/* translators: 1: lowest monthly cost, 2: highest monthly cost. */
					__( '%1$s to %2$s per month', 'sortcapy' ),
					formatCost( estimate.low_nanos ),
					formatCost( estimate.high_nanos )
				) }
			</p>
			<p className="sc:text-muted-foreground">
				{ sprintf(
					/* translators: 1: number of items, 2: number of days. */
					__(
						'Based on the %1$s items your site received over the last %2$d days.',
						'sortcapy'
					),
					formatNumber( estimate.total ),
					estimate.days
				) }
			</p>
			<Table>
				<TableHeader>
					<TableRow>
						<TableHead>{ __( 'Source', 'sortcapy' ) }</TableHead>
						<TableHead className="sc:text-right">
							{ sprintf(
								/* translators: %d: number of days. */
								__( 'Items in %d days', 'sortcapy' ),
								estimate.days
							) }
						</TableHead>
					</TableRow>
				</TableHeader>
				<TableBody>
					{ estimate.sources.map( ( source ) => (
						<TableRow key={ source.id }>
							<TableCell>{ source.label }</TableCell>
							<TableCell className="sc:text-right">
								{ source.count === null
									? __( 'Not counted', 'sortcapy' )
									: formatNumber( source.count ) }
							</TableCell>
						</TableRow>
					) ) }
				</TableBody>
			</Table>
			<ul className="sc:flex sc:list-disc sc:flex-col sc:gap-1 sc:pl-5 sc:text-sm sc:text-muted-foreground">
				<li>
					{ sprintf(
						/* translators: 1: model identifier, 2: provider name, 3: price in dollars per million tokens. */
						__(
							'Model %1$s at %2$s, $%3$s per million input tokens (output is free).',
							'sortcapy'
						),
						estimate.model,
						estimate.provider,
						String( estimate.price )
					) }
				</li>
				<li>
					{ estimate.tokens_measured
						? sprintf(
								/* translators: %d: number of tokens. */
								__(
									'About %d input tokens per item, measured on your past decisions.',
									'sortcapy'
								),
								estimate.tokens
							)
						: sprintf(
								/* translators: %d: number of tokens. */
								__(
									'About %d input tokens per item, a typical value until your first decisions.',
									'sortcapy'
								),
								estimate.tokens
							) }
				</li>
				<li>
					{ __(
						'The estimate assumes one item per request, as when items arrive one by one. Bulk jobs group 5 items per request and cost less.',
						'sortcapy'
					) }
				</li>
				<li>
					{ __(
						'Sources that keep no history (such as Contact Form 7 without Flamingo) are not counted.',
						'sortcapy'
					) }
				</li>
			</ul>
		</div>
	);
}
