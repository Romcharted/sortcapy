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
import { Input } from '@/components/ui/input';
import {
	Select,
	SelectContent,
	SelectItem,
	SelectTrigger,
	SelectValue,
} from '@/components/ui/select';
import {
	Sheet,
	SheetContent,
	SheetDescription,
	SheetHeader,
	SheetTitle,
} from '@/components/ui/sheet';
import { Textarea } from '@/components/ui/textarea';
import { MIN_CATEGORIES, itemProblem, type DraftCategory } from './draft';
import { slugify } from './slugify';
import { AddressField, Row } from './AddressField';

/**
 * One category, on the side of the list. What is typed goes to the draft of
 * the page at once: closing the panel loses nothing.
 *
 * @param props              Props.
 * @param props.category     Category.
 * @param props.categories   All of them.
 * @param props.outcomes     Actions a category can take.
 * @param props.fields       Category fields, e-mail or URL.
 * @param props.onChange     Called with what changed.
 * @param props.onRemove     Called to remove the category.
 * @param props.onClose      Called when the panel closes.
 * @param props.onFocusAfter Called once it is closed; prevents the default to move the focus elsewhere.
 */
export function CategoryPanel( {
	category,
	categories,
	outcomes,
	fields,
	onChange,
	onRemove,
	onClose,
	onFocusAfter,
}: {
	category: DraftCategory;
	categories: DraftCategory[];
	outcomes: Array< { id: string; label: string } >;
	fields: SourceField[];
	onChange: ( changes: Partial< DraftCategory > ) => void;
	onRemove: () => void;
	onClose: () => void;
	onFocusAfter: ( event: Event ) => void;
} ) {
	const id = 'sortcapy-category';
	const problem = itemProblem( category, categories );
	return (
		<Sheet open onOpenChange={ ( open ) => ! open && onClose() }>
			<SheetContent
				data-testid="sortcapy-category-panel"
				onCloseAutoFocus={ onFocusAfter }
			>
				<SheetHeader>
					<SheetTitle>
						{ category.label || __( 'New category', 'sortcapy' ) }
					</SheetTitle>
					<SheetDescription>
						{ __(
							'Nothing changes on your site until you save the page.',
							'sortcapy'
						) }
					</SheetDescription>
				</SheetHeader>
				<Row
					id={ `${ id }-label` }
					label={ __( 'Name', 'sortcapy' ) }
					help={ sprintf(
						/* translators: %s: category identifier, e.g. spam. */
						__( 'Identifier: %s', 'sortcapy' ),
						category.id || '—'
					) }
				>
					<Input
						id={ `${ id }-label` }
						value={ category.label }
						maxLength={ 60 }
						className="sc:max-sm:h-11"
						aria-describedby={ `${ id }-label-help` }
						onChange={ ( event ) =>
							onChange( {
								label: event.target.value,
								...( category.isNew
									? { id: slugify( event.target.value ) }
									: {} ),
							} )
						}
					/>
				</Row>
				<Row
					id={ `${ id }-action` }
					label={ __( 'What to do', 'sortcapy' ) }
				>
					<Select
						value={ category.action }
						onValueChange={ ( action ) => onChange( { action } ) }
					>
						<SelectTrigger
							id={ `${ id }-action` }
							className="sc:w-full sc:max-sm:data-[size=default]:h-11"
						>
							<SelectValue />
						</SelectTrigger>
						<SelectContent>
							{ outcomes.map( ( outcome ) => (
								<SelectItem
									key={ outcome.id }
									value={ outcome.id }
								>
									{ outcome.label }
								</SelectItem>
							) ) }
						</SelectContent>
					</Select>
				</Row>
				{ fields.map( ( field ) => (
					<AddressField
						key={ field.id }
						id={ `${ id }-${ field.id }` }
						field={ field }
						placeholder="sales@example.com"
						value={ category.options?.[ field.id ] ?? '' }
						onChange={ ( value ) =>
							onChange( {
								options: {
									...category.options,
									[ field.id ]: value,
								},
							} )
						}
					/>
				) ) }
				<section
					className="sc:flex sc:flex-col sc:gap-3 sc:border-t sc:pt-5"
					aria-labelledby={ `${ id }-model` }
				>
					<h3
						id={ `${ id }-model` }
						className="sc:m-0 sc:text-sm sc:font-semibold"
					>
						{ __( 'Help the model', 'sortcapy' ) }
					</h3>
					<Row
						id={ `${ id }-description` }
						label={ __( 'What belongs in it', 'sortcapy' ) }
						help={ __(
							'The model chooses from this sentence. Best in English, the language of the rest of its instructions.',
							'sortcapy'
						) }
					>
						<Textarea
							id={ `${ id }-description` }
							value={ category.description }
							maxLength={ 500 }
							rows={ 4 }
							aria-describedby={ `${ id }-description-help` }
							onChange={ ( event ) =>
								onChange( { description: event.target.value } )
							}
						/>
					</Row>
				</section>
				<div className="sc:mt-auto sc:flex sc:flex-wrap sc:items-center sc:justify-between sc:gap-2 sc:border-t sc:pt-4">
					<Button
						type="button"
						variant="ghost"
						className="sc:text-destructive sc:max-sm:h-11"
						disabled={ categories.length <= MIN_CATEGORIES }
						title={
							categories.length <= MIN_CATEGORIES
								? __(
										'An integration keeps at least two categories.',
										'sortcapy'
									)
								: undefined
						}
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
