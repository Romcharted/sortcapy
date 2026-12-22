/**
 * External dependencies
 */
import { useState } from 'react';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { ModelInfo, ProviderInfo } from '@/api/settings';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';
import { formatPricePerMillion } from '@/lib/format';
import { cn } from '@/lib/utils';
import { familyNote, ModelPicker } from './ModelPicker';

/**
 * The models worth a line: the recommended one, the saved one, the selected
 * one, and one that reads images when none of them does. In the order of the
 * provider.
 *
 * @param provider Provider.
 * @param value    Selected model.
 */
export function shortList(
	provider: ProviderInfo,
	value: string
): ModelInfo[] {
	const kept = new Set( [ provider.default_model, provider.model, value ] );
	const reads = ( model: ModelInfo ) => model.images?.sent === true;
	if (
		! provider.models.some(
			( item ) => kept.has( item.id ) && reads( item )
		)
	) {
		const images = provider.models.find( reads );
		if ( images ) {
			kept.add( images.id );
		}
	}
	return provider.models.filter( ( item ) => kept.has( item.id ) );
}

/**
 * Price and inputs of a model. What SortCapy sends it counts, not what it
 * could read.
 *
 * @param model Model.
 */
function modelFacts( model: ModelInfo ): string {
	const price = formatPricePerMillion( model.list_price );
	return model.images?.sent
		? sprintf(
				/* translators: %s: price in USD. */
				__(
					'%s per million tokens, reads text and images',
					'sortcapy'
				),
				price
			)
		: sprintf(
				/* translators: %s: price in USD. */
				__( '%s per million tokens, reads text', 'sortcapy' ),
				price
			);
}

/**
 * The model in a few lines: most people compare two or three. The full table
 * takes their place on demand.
 *
 * @param root0
 * @param root0.provider
 * @param root0.value    Selected model.
 * @param root0.inUse    Model that sorts now, if it is this provider's.
 * @param root0.onChange
 */
export function ModelChoice( {
	provider,
	value,
	inUse,
	onChange,
}: {
	provider: ProviderInfo;
	value: string;
	inUse: string | null;
	onChange: ( model: string ) => void;
} ) {
	const [ all, setAll ] = useState( false );
	const selected = provider.models.find( ( item ) => item.id === value );

	return (
		<div className="sc:flex sc:flex-col sc:gap-4">
			{ all ? (
				<ModelPicker
					provider={ provider }
					value={ value }
					onChange={ onChange }
					label={ __( 'All models', 'sortcapy' ) }
				/>
			) : (
				<RadioGroup
					value={ value }
					onValueChange={ onChange }
					aria-label={ __( 'Model', 'sortcapy' ) }
					className="sc:gap-2"
					data-testid="sortcapy-model-choice"
				>
					{ shortList( provider, value ).map( ( model ) => {
						const id = `sortcapy-model-${ model.id.replace( /[^a-z0-9]+/gi, '-' ) }`;
						return (
							<Label
								key={ model.id }
								htmlFor={ id }
								className={ cn(
									'sc:flex sc:min-h-11 sc:cursor-pointer sc:items-center sc:gap-3 sc:rounded-lg sc:border sc:px-4 sc:py-2.5 sc:leading-normal sc:font-normal sc:transition-colors sc:hover:bg-accent/50',
									model.id === value &&
										'sc:border-primary sc:bg-accent/40'
								) }
							>
								<RadioGroupItem id={ id } value={ model.id } />
								<span className="sc:flex sc:min-w-0 sc:flex-col">
									<span className="sc:flex sc:flex-wrap sc:items-center sc:gap-2 sc:font-semibold">
										{ model.label }
										{ model.id ===
											provider.default_model && (
											<Badge variant="secondary">
												{ __(
													'Recommended',
													'sortcapy'
												) }
											</Badge>
										) }
										{ model.id === inUse && (
											<Badge variant="outline">
												{ __( 'In use', 'sortcapy' ) }
											</Badge>
										) }
									</span>
									<span className="sc:text-sm sc:text-muted-foreground">
										{ modelFacts( model ) }
									</span>
								</span>
							</Label>
						);
					} ) }
				</RadioGroup>
			) }
			{ ! all && selected && value !== inUse && (
				<p
					className="sc:text-sm sc:text-muted-foreground"
					data-testid="sortcapy-model-note"
				>
					{ familyNote( selected ) }
				</p>
			) }
			<Button
				type="button"
				variant="outline"
				size="sm"
				className="sc:w-fit sc:max-sm:h-11"
				aria-expanded={ all }
				onClick={ () => setAll( ! all ) }
			>
				{ all
					? __( 'Back to the short list', 'sortcapy' )
					: __( 'Compare all models', 'sortcapy' ) }
			</Button>
		</div>
	);
}
