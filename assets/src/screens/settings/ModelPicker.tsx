/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { ModelInfo, ProviderInfo } from '@/api/settings';
import { Label } from '@/components/ui/label';
import {
	Select,
	SelectContent,
	SelectItem,
	SelectTrigger,
	SelectValue,
} from '@/components/ui/select';
import { formatNumber } from '@/lib/format';

/**
 * Name shown for a model in the list.
 *
 * @param model       Model.
 * @param recommended Whether it is the provider's recommended model.
 */
function modelName( model: ModelInfo, recommended: boolean ): string {
	const name = `${ model.label } · ${ model.id }`;
	return recommended
		? sprintf(
				/* translators: %s: model name. */
				__( '%s (recommended)', 'sortcapy' ),
				name
			)
		: name;
}

/**
 * The pinned models of a provider, with what each reads and costs.
 *
 * @param root0
 * @param root0.provider
 * @param root0.value
 * @param root0.onChange
 */
export function ModelPicker( {
	provider,
	value,
	onChange,
}: {
	provider: ProviderInfo;
	value: string;
	onChange: ( model: string ) => void;
} ) {
	const model =
		provider.models.find( ( item ) => item.id === value ) ??
		provider.models[ 0 ];

	return (
		<div className="sc:flex sc:flex-col sc:gap-2">
			<Label htmlFor="sortcapy-model">
				{ __( 'Model', 'sortcapy' ) }
			</Label>
			<Select value={ value } onValueChange={ onChange }>
				<SelectTrigger
					id="sortcapy-model"
					className="sc:w-full sc:max-w-md"
					data-testid="sortcapy-model"
				>
					<SelectValue />
				</SelectTrigger>
				<SelectContent>
					{ provider.models.map( ( item ) => (
						<SelectItem key={ item.id } value={ item.id }>
							{ modelName(
								item,
								item.id === provider.default_model
							) }
						</SelectItem>
					) ) }
				</SelectContent>
			</Select>
			{ model && (
				<p
					className="sc:text-sm sc:text-muted-foreground"
					data-testid="sortcapy-model-facts"
				>
					{ sprintf(
						/* translators: 1: number of tokens, 2: number of characters, 3: price in US dollars. */
						__(
							'Reads %1$s tokens; SortCapy sends at most %2$s characters of text per object. List price: $%3$s per million input tokens, output free.',
							'sortcapy'
						),
						formatNumber( model.context_tokens ),
						formatNumber( model.text_limit ),
						String( model.list_price )
					) }
				</p>
			) }
			<p className="sc:text-sm sc:text-muted-foreground">
				{ model?.family === 'clef'
					? __(
							'Cloudflare publishes Clef without a version number, so it may change without notice: the model that answered is recorded with every decision. Clef was not calibrated like Jev: check the review queue after switching.',
							'sortcapy'
						)
					: __(
							'Versions are pinned: answers do not change behind your back when a new Jev release ships.',
							'sortcapy'
						) }
			</p>
		</div>
	);
}
