/**
 * External dependencies
 */
import { useMemo } from 'react';
import type { ColumnDef } from '@tanstack/react-table';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { InputType, ModelInfo, ProviderInfo } from '@/api/settings';
import { DataTable, DataTableColumnHeader } from '@/components/DataTable';
import { Badge } from '@/components/ui/badge';
import { Label } from '@/components/ui/label';
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';
import { formatNumber, formatPricePerMillion } from '@/lib/format';

/**
 * Name of a kind of input.
 *
 * @param type Kind of input.
 */
export function inputLabel( type: InputType ): string {
	switch ( type ) {
		case 'text':
			return __( 'Text', 'sortcapy' );
		case 'image':
			return __( 'Images', 'sortcapy' );
		case 'audio':
			return __( 'Audio', 'sortcapy' );
		case 'video':
			return __( 'Video', 'sortcapy' );
		case 'pdf':
			return __( 'PDF', 'sortcapy' );
	}
}

/**
 * Whether the provider routes requests to zero data retention endpoints only
 * when asked (OpenRouter, Vercel): there, a model outside that routing says so.
 *
 * @param provider Provider.
 */
function hasZeroDataRetentionRouting( provider: ProviderInfo ): boolean {
	return provider.id === 'openrouter' || provider.id === 'vercel';
}

/**
 * What the owner should know about the selected model's family.
 *
 * @param model Selected model.
 */
function familyNote( model: ModelInfo ): string {
	switch ( model.family ) {
		case 'clef':
			return __(
				'Cloudflare publishes Clef without a version number, so it may change without notice: the model that answered is recorded with every decision. Clef was not calibrated like Jev: check the review queue after switching.',
				'sortcapy'
			);
		case 'gemini_decision':
			if ( ! model.id.endsWith( 'gemini-decision-1' ) ) {
				return __(
					'Google calibrated Gemini Decision on its own data; SortCapy’s default thresholds were tuned on Jev, so check the review queue after switching, from Gemini Decision 1 too. The model that answered is recorded with every decision.',
					'sortcapy'
				);
			}
			return __(
				'Google calibrated Gemini Decision 1 on its own data; SortCapy’s default thresholds were tuned on Jev, so check the review queue after switching. Its yes/no probabilities stay between 0.01 and 0.99. The model that answered is recorded with every decision.',
				'sortcapy'
			);
		default:
			if ( model.family === 'jev' && ! /jev-1\.1[34]/.test( model.id ) ) {
				return __(
					'Versions are pinned: answers do not change behind your back when a new Jev release ships. SortCapy’s default thresholds were tuned on Jev 1.14: check the review queue, or compare both versions with the shadow model.',
					'sortcapy'
				);
			}
			return __(
				'Versions are pinned: answers do not change behind your back when a new Jev release ships.',
				'sortcapy'
			);
	}
}

/**
 * The pinned models of a provider side by side: prices per million input
 * and output tokens, context and the inputs each accepts, so the owner
 * chooses knowing the price.
 *
 * @param root0
 * @param root0.provider
 * @param root0.value
 * @param root0.onChange
 * @param root0.idPrefix   Prefix of the element ids (two pickers on one screen).
 * @param root0.label      Label of the group.
 * @param root0.tableLabel Accessible name of the table.
 * @param root0.disabled   Model that cannot be chosen (the active one, for the shadow model).
 * @param root0.showNotes  Whether to show what SortCapy sends and the family note.
 */
export function ModelPicker( {
	provider,
	value,
	onChange,
	idPrefix = 'sortcapy-model',
	label,
	tableLabel,
	disabled,
	showNotes = true,
}: {
	provider: ProviderInfo;
	value: string;
	onChange: ( model: string ) => void;
	idPrefix?: string;
	label?: string;
	tableLabel?: string;
	disabled?: string;
	showNotes?: boolean;
} ) {
	const model =
		provider.models.find( ( item ) => item.id === value ) ??
		provider.models[ 0 ];
	const routing = hasZeroDataRetentionRouting( provider );

	const columns = useMemo< ColumnDef< ModelInfo >[] >(
		() => [
			{
				id: 'model',
				accessorKey: 'label',
				header: __( 'Model', 'sortcapy' ),
				cell: ( { row } ) => {
					const item = row.original;
					const id = `${ idPrefix }-${ item.id.replace( /[^a-z0-9]+/gi, '-' ) }`;
					return (
						<div className="sc:flex sc:items-start sc:gap-3">
							<RadioGroupItem
								id={ id }
								value={ item.id }
								disabled={ item.id === disabled }
								className="sc:mt-0.5"
							/>
							<div className="sc:flex sc:flex-col sc:gap-1">
								<Label
									htmlFor={ id }
									className="sc:flex sc:flex-wrap sc:items-center sc:gap-2"
								>
									{ item.label }
									{ item.id === provider.default_model && (
										<Badge variant="secondary">
											{ __( 'Recommended', 'sortcapy' ) }
										</Badge>
									) }
								</Label>
								<code className="sc:text-xs sc:text-muted-foreground">
									{ item.id }
								</code>
								{ item.id === disabled && (
									<span className="sc:text-xs sc:text-muted-foreground">
										{ __(
											'The active model.',
											'sortcapy'
										) }
									</span>
								) }
								{ routing && ! item.zero_data_retention && (
									<span className="sc:text-xs sc:text-muted-foreground">
										{ __(
											'Not served with zero data retention.',
											'sortcapy'
										) }
									</span>
								) }
							</div>
						</div>
					);
				},
			},
			{
				id: 'input',
				accessorKey: 'list_price',
				header: ( { column } ) => (
					<DataTableColumnHeader
						column={ column }
						title={ __( 'Input, per 1M tokens', 'sortcapy' ) }
					/>
				),
				cell: ( { row } ) => (
					<span className="sc:font-medium sc:tabular-nums">
						{ formatPricePerMillion( row.original.list_price ) }
					</span>
				),
			},
			{
				id: 'output',
				accessorKey: 'output_price',
				header: __( 'Output, per 1M tokens', 'sortcapy' ),
				cell: ( { row } ) => (
					<span className="sc:tabular-nums">
						{ formatPricePerMillion( row.original.output_price ) }
					</span>
				),
			},
			{
				id: 'context',
				accessorKey: 'context_tokens',
				header: ( { column } ) => (
					<DataTableColumnHeader
						column={ column }
						title={ __( 'Context', 'sortcapy' ) }
					/>
				),
				cell: ( { row } ) => (
					<span className="sc:tabular-nums">
						{ sprintf(
							/* translators: %s: number of tokens. */
							__( '%s tokens', 'sortcapy' ),
							formatNumber( row.original.context_tokens )
						) }
					</span>
				),
			},
			{
				id: 'inputs',
				accessorFn: ( item ) => item.inputs.join( ' ' ),
				header: __( 'Accepts', 'sortcapy' ),
				enableSorting: false,
				cell: ( { row } ) => (
					<ul
						className="sc:m-0 sc:flex sc:list-none sc:flex-wrap sc:gap-1 sc:p-0"
						aria-label={ __( 'Accepted inputs', 'sortcapy' ) }
					>
						{ row.original.inputs.map( ( type ) => (
							<li key={ type } className="sc:m-0">
								<Badge variant="outline">
									{ inputLabel( type ) }
								</Badge>
							</li>
						) ) }
						{ row.original.inputs.includes( 'image' ) &&
							row.original.images && (
								<li className="sc:m-0 sc:basis-full sc:text-xs sc:text-muted-foreground">
									{ row.original.images.sent
										? __(
												'SortCapy sends it images',
												'sortcapy'
											)
										: __(
												'SortCapy sends it text only',
												'sortcapy'
											) }
								</li>
							) }
					</ul>
				),
			},
		],
		[ provider.default_model, routing, idPrefix, disabled ]
	);

	return (
		<div className="sc:flex sc:flex-col sc:gap-2">
			<span
				id={ `${ idPrefix }-label` }
				className="sc:text-sm sc:leading-none sc:font-medium"
			>
				{ label ?? __( 'Model', 'sortcapy' ) }
			</span>
			<RadioGroup
				value={ model?.id }
				onValueChange={ onChange }
				aria-labelledby={ `${ idPrefix }-label` }
				data-testid={ idPrefix }
				className="sc:block"
			>
				<DataTable
					columns={ columns }
					data={ provider.models }
					label={
						tableLabel ??
						sprintf(
							/* translators: %s: provider name. */
							__( 'Models available on %s', 'sortcapy' ),
							provider.label
						)
					}
					getRowId={ ( item ) => item.id }
					showPagination={ false }
				/>
			</RadioGroup>
			{ model && showNotes && (
				<p
					className="sc:text-sm sc:text-muted-foreground"
					data-testid="sortcapy-model-facts"
				>
					{ sprintf(
						/* translators: 1: model name, 2: number of characters. */
						__(
							'SortCapy sends %1$s at most %2$s characters of text per object, and text only for now. Prices are the provider’s list prices; you can change the price used for estimates below.',
							'sortcapy'
						),
						model.label,
						formatNumber( model.text_limit )
					) }
				</p>
			) }
			{ model && showNotes && (
				<p className="sc:text-sm sc:text-muted-foreground">
					{ familyNote( model ) }
				</p>
			) }
		</div>
	);
}
