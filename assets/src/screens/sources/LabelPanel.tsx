/**
 * External dependencies
 */
import { Trash2 } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, _x, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { SourceField } from '@/api/sources';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
	Sheet,
	SheetContent,
	SheetDescription,
	SheetHeader,
	SheetTitle,
} from '@/components/ui/sheet';
import { Textarea } from '@/components/ui/textarea';
import { AddressField, Row } from './AddressField';
import {
	MAX_FLAG_THRESHOLD,
	MIN_FLAG_THRESHOLD,
	flagThresholdValid,
	itemProblem,
	type DraftFlag,
} from './draft';
import { slugify } from './slugify';

/** The action a label field belongs to: its input shows when it is checked. */
const FIELD_ACTION: Record< string, string > = {
	notify_to: 'email',
	webhook: 'webhook',
};

/**
 * What a label misses, null when nothing.
 *
 * @param flag  Label.
 * @param flags All of them.
 */
export function labelProblem(
	flag: DraftFlag,
	flags: DraftFlag[]
): string | null {
	const problem = itemProblem( flag, flags );
	if ( problem || flagThresholdValid( flag.threshold ) ) {
		return problem;
	}
	return sprintf(
		/* translators: 1: smallest threshold, 2: largest threshold, in percent. */
		__( 'Its threshold goes from %1$d to %2$d.', 'sortcapy' ),
		MIN_FLAG_THRESHOLD,
		MAX_FLAG_THRESHOLD
	);
}

/**
 * One label, on the side of the list. What is typed goes to the draft of the
 * page at once: closing the panel loses nothing.
 *
 * @param props              Props.
 * @param props.flag         Label.
 * @param props.flags        All of them.
 * @param props.actions      Actions a label can take.
 * @param props.fields       Label fields, e-mail or URL.
 * @param props.onChange     Called with what changed.
 * @param props.onRemove     Called to remove the label.
 * @param props.onClose      Called when the panel closes.
 * @param props.onFocusAfter Called once it is closed; prevents the default to move the focus elsewhere.
 */
export function LabelPanel( {
	flag,
	flags,
	actions,
	fields,
	onChange,
	onRemove,
	onClose,
	onFocusAfter,
}: {
	flag: DraftFlag;
	flags: DraftFlag[];
	actions: Array< { id: string; label: string } >;
	fields: SourceField[];
	onChange: ( changes: Partial< DraftFlag > ) => void;
	onRemove: () => void;
	onClose: () => void;
	onFocusAfter: ( event: Event ) => void;
} ) {
	const id = 'sortcapy-label';
	const problem = labelProblem( flag, flags );
	return (
		<Sheet open onOpenChange={ ( open ) => ! open && onClose() }>
			<SheetContent
				data-testid="sortcapy-label-panel"
				onCloseAutoFocus={ onFocusAfter }
			>
				<SheetHeader>
					<SheetTitle>
						{ flag.label || __( 'New label', 'sortcapy' ) }
					</SheetTitle>
					<SheetDescription>
						{ __(
							'Nothing changes on your site until you save the page.',
							'sortcapy'
						) }
					</SheetDescription>
				</SheetHeader>
				<Row
					id={ `${ id }-name` }
					label={ __( 'Name', 'sortcapy' ) }
					help={ sprintf(
						/* translators: %s: label identifier, e.g. gift. */
						__( 'Identifier: %s', 'sortcapy' ),
						flag.id || '—'
					) }
				>
					<Input
						id={ `${ id }-name` }
						value={ flag.label }
						maxLength={ 60 }
						className="sc:max-sm:h-11"
						aria-describedby={ `${ id }-name-help` }
						onChange={ ( event ) =>
							onChange( {
								label: event.target.value,
								...( flag.isNew
									? { id: slugify( event.target.value ) }
									: {} ),
							} )
						}
					/>
				</Row>
				<Row
					id={ `${ id }-description` }
					label={ __( 'Sentence the model reads', 'sortcapy' ) }
					help={ __(
						'The label is set when the model says yes to it. Best in English, the language of the rest of its instructions.',
						'sortcapy'
					) }
				>
					<Textarea
						id={ `${ id }-description` }
						value={ flag.description }
						maxLength={ 300 }
						rows={ 3 }
						placeholder="The customer says the order is a gift."
						aria-describedby={ `${ id }-description-help` }
						onChange={ ( event ) =>
							onChange( { description: event.target.value } )
						}
					/>
				</Row>
				<Row
					id={ `${ id }-threshold` }
					label={ __( 'Set from this confidence (%)', 'sortcapy' ) }
					help={ __( 'Below it, nothing happens.', 'sortcapy' ) }
				>
					<Input
						id={ `${ id }-threshold` }
						type="number"
						inputMode="numeric"
						min={ MIN_FLAG_THRESHOLD }
						max={ MAX_FLAG_THRESHOLD }
						value={ flag.threshold }
						aria-invalid={ ! flagThresholdValid( flag.threshold ) }
						aria-describedby={ `${ id }-threshold-help` }
						className="sc:w-24 sc:max-sm:h-11"
						onChange={ ( event ) =>
							onChange( { threshold: event.target.value } )
						}
					/>
				</Row>
				{ actions.length > 0 && (
					<fieldset className="sc:flex sc:flex-col sc:gap-2">
						<legend className="sc:mb-1 sc:p-0 sc:text-sm sc:font-medium">
							{ __( 'When it is set', 'sortcapy' ) }
						</legend>
						{ actions.map( ( action ) => {
							const actionId = `${ id }-action-${ action.id }`;
							return (
								<div
									key={ action.id }
									className="sc:flex sc:min-h-6 sc:items-center sc:gap-2"
								>
									<Checkbox
										id={ actionId }
										checked={ flag.actions.includes(
											action.id
										) }
										onCheckedChange={ ( value ) =>
											onChange( {
												actions:
													value === true
														? [
																...flag.actions,
																action.id,
															]
														: flag.actions.filter(
																( item ) =>
																	item !==
																	action.id
															),
											} )
										}
									/>
									<Label
										htmlFor={ actionId }
										className="sc:leading-snug sc:font-normal"
									>
										{ action.label }
									</Label>
								</div>
							);
						} ) }
					</fieldset>
				) }
				{ fields
					.filter( ( field ) =>
						flag.actions.includes(
							FIELD_ACTION[ field.id ] ?? field.id
						)
					)
					.map( ( field ) => (
						<AddressField
							key={ field.id }
							id={ `${ id }-${ field.id }` }
							field={ field }
							placeholder="shop@example.com"
							value={ flag.options?.[ field.id ] ?? '' }
							onChange={ ( value ) =>
								onChange( {
									options: {
										...flag.options,
										[ field.id ]: value,
									},
								} )
							}
						/>
					) ) }
				<div className="sc:mt-auto sc:flex sc:flex-wrap sc:items-center sc:justify-between sc:gap-2 sc:border-t sc:pt-4">
					<Button
						type="button"
						variant="ghost"
						className="sc:text-destructive sc:max-sm:h-11"
						onClick={ onRemove }
					>
						<Trash2 aria-hidden="true" />
						{ __( 'Remove', 'sortcapy' ) }
					</Button>
					<div className="sc:flex sc:items-center sc:gap-3">
						{ problem && (
							<span
								className="sc:text-xs sc:text-muted-foreground"
								aria-live="polite"
							>
								{ problem }
							</span>
						) }
						<Button
							type="button"
							className="sc:max-sm:h-11"
							onClick={ onClose }
						>
							{ _x( 'Done', 'closes a panel', 'sortcapy' ) }
						</Button>
					</div>
				</div>
			</SheetContent>
		</Sheet>
	);
}
