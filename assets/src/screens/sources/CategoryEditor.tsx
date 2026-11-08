/**
 * External dependencies
 */
import { Plus, Trash2 } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { Category, SourceField } from '@/api/sources';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
	Select,
	SelectContent,
	SelectItem,
	SelectTrigger,
	SelectValue,
} from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';

export const MIN_CATEGORIES = 2;
export const MAX_CATEGORIES = 20;

/** A category being edited; `isNew` ones may still change their identifier. */
export type DraftCategory = Category & { key: string; isNew: boolean };

/**
 * Identifier derived from a name: lowercase letters, digits and underscores,
 * at most 32 characters (the rule the server enforces).
 *
 * @param label Category name.
 */
export function slugify( label: string ): string {
	return label
		.normalize( 'NFD' )
		.replace( /[̀-ͯ]/g, '' )
		.toLowerCase()
		.replace( /[^a-z0-9]+/g, '_' )
		.replace( /^_+|_+$/g, '' )
		.slice( 0, 32 );
}

/**
 * Editable categories: name, action, description and, for Sources that
 * declare them (Source API 1.4), one optional e-mail or URL field each
 * (the form Sources' routing address and webhook).
 *
 * @param props            Props.
 * @param props.categories Categories being edited.
 * @param props.outcomes   Actions a category can trigger.
 * @param props.fields     Category fields, e-mail or URL.
 * @param props.onChange   Called with the new list.
 */
export function CategoryEditor( {
	categories,
	outcomes,
	fields = [],
	onChange,
}: {
	categories: DraftCategory[];
	outcomes: Array< { id: string; label: string } >;
	fields?: SourceField[];
	onChange: ( categories: DraftCategory[] ) => void;
} ) {
	const update = ( key: string, changes: Partial< DraftCategory > ) =>
		onChange(
			categories.map( ( category ) =>
				category.key === key ? { ...category, ...changes } : category
			)
		);

	const add = () =>
		onChange( [
			...categories,
			{
				key: `new-${ Date.now() }-${ categories.length }`,
				isNew: true,
				id: '',
				label: '',
				description: '',
				// Hold when the Source has it (the cautious choice), else its
				// first action (form Sources: deliver).
				action: outcomes.some( ( outcome ) => 'hold' === outcome.id )
					? 'hold'
					: ( outcomes[ 0 ]?.id ?? 'hold' ),
				options: {},
			},
		] );

	return (
		<fieldset className="sc:flex sc:flex-col sc:gap-3">
			<legend className="sc:mb-1 sc:text-sm sc:font-medium">
				{ __( 'Categories', 'sortcapy' ) }
			</legend>
			<p className="sc:text-sm sc:text-muted-foreground">
				{ __(
					'The model picks one category per item. The description is what it reads: say what belongs in the category, in plain English.',
					'sortcapy'
				) }
			</p>

			{ categories.map( ( category, index ) => {
				const prefix = `sortcapy-category-${ category.key }`;
				return (
					<div
						key={ category.key }
						className="sc:grid sc:gap-3 sc:rounded-md sc:border sc:p-3 sc:sm:grid-cols-[1fr_12rem]"
						data-testid="sortcapy-category"
					>
						<div className="sc:flex sc:flex-col sc:gap-1.5">
							<Label htmlFor={ `${ prefix }-label` }>
								{ __( 'Name', 'sortcapy' ) }
							</Label>
							<Input
								id={ `${ prefix }-label` }
								value={ category.label }
								maxLength={ 60 }
								onChange={ ( event ) =>
									update( category.key, {
										label: event.target.value,
										...( category.isNew
											? {
													id: slugify(
														event.target.value
													),
												}
											: {} ),
									} )
								}
							/>
							<span className="sc:text-xs sc:text-muted-foreground">
								{ sprintf(
									/* translators: %s: category identifier, e.g. spam. */
									__( 'Identifier: %s', 'sortcapy' ),
									category.id || '—'
								) }
							</span>
						</div>
						<div className="sc:flex sc:flex-col sc:gap-1.5">
							<Label htmlFor={ `${ prefix }-action` }>
								{ __( 'Action', 'sortcapy' ) }
							</Label>
							<Select
								value={ category.action }
								onValueChange={ ( action ) =>
									update( category.key, { action } )
								}
							>
								<SelectTrigger
									id={ `${ prefix }-action` }
									className="sc:w-full"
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
						</div>
						<div className="sc:flex sc:flex-col sc:gap-1.5 sc:sm:col-span-2">
							<Label htmlFor={ `${ prefix }-description` }>
								{ __(
									'Description sent to the model',
									'sortcapy'
								) }
							</Label>
							<Textarea
								id={ `${ prefix }-description` }
								value={ category.description }
								maxLength={ 500 }
								rows={ 2 }
								onChange={ ( event ) =>
									update( category.key, {
										description: event.target.value,
									} )
								}
							/>
						</div>
						{ fields.map( ( field ) => {
							const id = `${ prefix }-${ field.id }`;
							return (
								<div
									key={ field.id }
									className="sc:flex sc:flex-col sc:gap-1.5 sc:sm:col-span-2"
								>
									<Label htmlFor={ id }>
										{ field.label }
									</Label>
									<Input
										id={ id }
										type={
											'email' === field.type
												? 'text'
												: 'url'
										}
										inputMode={
											'email' === field.type
												? 'email'
												: 'url'
										}
										autoComplete="off"
										spellCheck={ false }
										placeholder={
											'email' === field.type
												? 'sales@example.com'
												: 'https://'
										}
										value={
											category.options?.[ field.id ] ?? ''
										}
										aria-describedby={ `${ id }-help` }
										onChange={ ( event ) =>
											update( category.key, {
												options: {
													...category.options,
													[ field.id ]:
														event.target.value,
												},
											} )
										}
									/>
									<span
										id={ `${ id }-help` }
										className="sc:text-xs sc:text-muted-foreground"
									>
										{ field.description }
									</span>
								</div>
							);
						} ) }
						<div className="sc:sm:col-span-2">
							<Button
								type="button"
								variant="ghost"
								size="sm"
								disabled={ categories.length <= MIN_CATEGORIES }
								onClick={ () =>
									onChange(
										categories.filter(
											( item ) =>
												item.key !== category.key
										)
									)
								}
							>
								<Trash2 aria-hidden="true" />
								{ sprintf(
									/* translators: %s: category name or number. */
									__( 'Remove %s', 'sortcapy' ),
									category.label || String( index + 1 )
								) }
							</Button>
						</div>
					</div>
				);
			} ) }

			<div>
				<Button
					type="button"
					variant="outline"
					size="sm"
					disabled={ categories.length >= MAX_CATEGORIES }
					onClick={ add }
				>
					<Plus aria-hidden="true" />
					{ __( 'Add a category', 'sortcapy' ) }
				</Button>
			</div>
		</fieldset>
	);
}
