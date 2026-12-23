/**
 * External dependencies
 */
import { useCallback, useEffect, useId, useState } from 'react';
import { CircleAlert, Loader2 } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	fetchSiteEstimate,
	finishOnboarding,
	type FoundSource,
	type SiteEstimate,
} from '@/api/onboarding';
import { LoadError, Loading } from '@/components/Page';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import { useBilledBy } from '@/lib/billing';
import { errorMessage } from '@/lib/errors';
import { formatNumber } from '@/lib/format';
import { centsAbove } from './cost';
import { StepCard } from './StepCard';

/** Items of the example shown when the site received nothing yet. */
const EXAMPLE_ITEMS = 1000;

/**
 * What brings spam: shown first and on by default.
 * @param source
 */
function isMain( source: FoundSource ): boolean {
	return source.group === 'forms' || source.group === 'comments';
}

/**
 * The switches as they open: what is already on, or the forms and the
 * comments on a site where nothing is on yet.
 *
 * @param sources Integrations found.
 */
function initialChoice( sources: FoundSource[] ): string[] {
	const on = sources.filter( ( source ) => source.enabled );
	return ( on.length > 0 ? on : sources.filter( isMain ) ).map(
		( source ) => source.id
	);
}

function costSentence( estimate: SiteEstimate, chosen: string[] ): string {
	const items = estimate.sources
		.filter( ( source ) => chosen.includes( source.id ) )
		.reduce( ( sum, source ) => sum + ( source.count ?? 0 ), 0 );
	if ( items === 0 ) {
		return sprintf(
			/* translators: 1: number of messages, 2: amount in dollars. */
			__( 'Example: %1$s messages cost less than %2$s.', 'sortcapy' ),
			formatNumber( EXAMPLE_ITEMS ),
			centsAbove( EXAMPLE_ITEMS * estimate.item_nanos )
		);
	}
	return sprintf(
		/* translators: 1: amount in dollars, 2: number of days. */
		__(
			'Less than %1$s a month, based on your last %2$d days.',
			'sortcapy'
		),
		centsAbove( items * estimate.item_nanos ),
		estimate.days
	);
}

/**
 * What to sort: one switch per integration found on the site. The button
 * really turns them on.
 *
 * @param root0
 * @param root0.onBack
 * @param root0.onDone Called with what is on and the most an item costs.
 */
export function ProtectStep( {
	onBack,
	onDone,
}: {
	onBack: () => void;
	onDone: ( sources: FoundSource[], itemNanos: number ) => void;
} ) {
	const id = useId();
	const billedBy = useBilledBy();
	const [ estimate, setEstimate ] = useState< SiteEstimate | null >( null );
	const [ loadError, setLoadError ] = useState< string | null >( null );
	const [ chosen, setChosen ] = useState< string[] >( [] );
	const [ all, setAll ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState< string | null >( null );

	const load = useCallback( () => {
		setLoadError( null );
		fetchSiteEstimate()
			.then( ( value ) => {
				setEstimate( value );
				setChosen( initialChoice( value.sources ) );
			} )
			.catch( ( caught: unknown ) =>
				setLoadError(
					errorMessage(
						caught,
						__( 'Your site could not be read.', 'sortcapy' )
					)
				)
			);
	}, [] );
	useEffect( load, [ load ] );

	const turnOn = async ( { sources, item_nanos: nanos }: SiteEstimate ) => {
		setBusy( true );
		setError( null );
		try {
			await finishOnboarding( 'done', chosen );
			onDone(
				sources.filter( ( source ) => chosen.includes( source.id ) ),
				nanos
			);
		} catch ( caught ) {
			setError(
				errorMessage(
					caught,
					__( 'Sorting could not be turned on.', 'sortcapy' )
				)
			);
			setBusy( false );
		}
	};

	const sources = estimate?.sources ?? [];
	// Forms and comments first, and whatever is already on.
	const main = sources.filter(
		( source ) => isMain( source ) || source.enabled
	);
	const others = sources.filter( ( source ) => ! main.includes( source ) );
	const shown = all || main.length === 0 ? [ ...main, ...others ] : main;

	return (
		<StepCard
			title={ __( 'What should be sorted?', 'sortcapy' ) }
			description={ __(
				'Found on your site. You can change everything later.',
				'sortcapy'
			) }
		>
			{ ! estimate && ! loadError && (
				<Loading
					label={ __( 'Looking at your site…', 'sortcapy' ) }
					rows={ 3 }
					className="sc:h-12"
				/>
			) }
			{ loadError && (
				<LoadError
					title={ __( 'Your site could not be read', 'sortcapy' ) }
					message={ loadError }
					onRetry={ load }
				/>
			) }
			{ estimate && (
				<>
					<ul className="sc:m-0 sc:flex sc:flex-col sc:divide-y sc:rounded-lg sc:border">
						{ shown.map( ( source ) => (
							<li key={ source.id } className="sc:m-0">
								<Label
									htmlFor={ `${ id }-${ source.id }` }
									className="sc:flex sc:min-h-12 sc:cursor-pointer sc:items-center sc:gap-3 sc:px-4 sc:py-2"
								>
									<span className="sc:grow">
										{ source.label }
									</span>
									{ source.count !== null && (
										<span className="sc:text-sm sc:font-normal sc:text-muted-foreground">
											{ sprintf(
												/* translators: 1: number of items, 2: number of days. */
												_n(
													'%1$s in %2$d days',
													'%1$s in %2$d days',
													source.count,
													'sortcapy'
												),
												formatNumber( source.count ),
												estimate.days
											) }
										</span>
									) }
									<Switch
										id={ `${ id }-${ source.id }` }
										checked={ chosen.includes( source.id ) }
										disabled={ busy }
										onCheckedChange={ ( on ) =>
											setChosen( ( current ) =>
												on
													? [ ...current, source.id ]
													: current.filter(
															( item ) =>
																item !==
																source.id
														)
											)
										}
									/>
								</Label>
							</li>
						) ) }
					</ul>
					{ shown.length < sources.length && (
						<Button
							type="button"
							variant="link"
							className="sc:self-start sc:px-0"
							onClick={ () => setAll( true ) }
							data-testid="sortcapy-setup-more"
						>
							{ sprintf(
								/* translators: %d: number of integrations. */
								_n(
									'Show %d more integration',
									'Show %d more integrations',
									sources.length - shown.length,
									'sortcapy'
								),
								sources.length - shown.length
							) }
						</Button>
					) }
				</>
			) }
			{ error && (
				<Alert variant="destructive">
					<CircleAlert aria-hidden="true" />
					<AlertDescription>{ error }</AlertDescription>
				</Alert>
			) }
			<div className="sc:flex sc:flex-wrap sc:items-center sc:gap-3">
				{ estimate && (
					<Button
						type="button"
						disabled={ busy }
						onClick={ () => void turnOn( estimate ) }
						data-testid="sortcapy-setup-next"
					>
						{ busy && (
							<Loader2
								className="sc:animate-spin"
								aria-hidden="true"
							/>
						) }
						{ chosen.length > 0
							? __( 'Turn on sorting', 'sortcapy' )
							: __( 'Continue without sorting', 'sortcapy' ) }
					</Button>
				) }
				<Button
					type="button"
					variant="ghost"
					disabled={ busy }
					onClick={ onBack }
				>
					{ __( 'Back', 'sortcapy' ) }
				</Button>
				{ estimate && chosen.length > 0 && (
					<p
						className="sc:text-sm sc:text-muted-foreground"
						data-testid="sortcapy-setup-cost"
					>
						{ billedBy !== '' && estimate.item_nanos === 0
							? sprintf(
									/* translators: %s: connector name, such as OpenAI. */
									__( 'Billed by %s', 'sortcapy' ),
									billedBy
								)
							: costSentence( estimate, chosen ) }
					</p>
				) }
			</div>
		</StepCard>
	);
}
