/**
 * External dependencies
 */
import { useMemo, useRef, useState } from 'react';
import type { ColumnDef } from '@tanstack/react-table';
import { Plus } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { Category, SourceInfo } from '@/api/sources';
import { DataTable } from '@/components/DataTable';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { CategoryPanel } from './CategoryPanel';
import {
	MAX_CATEGORIES,
	itemProblem,
	newCategory,
	type Draft,
	type DraftCategory,
} from './draft';
import { fieldsOf } from './fieldTabs';
import { CLICKABLE_ROW, EditHint, RowButton } from './RowButton';
import { SourceFields } from './SourceFields';

/** A category being edited, or a term, which has no key. */
type Row = Category & { key?: string };

/** Actions that stop an item. */
const STOPS = [ 'spam', 'trash', 'block', 'reject' ];

/** Actions that leave the last word to a person. */
const WAITS = [ 'hold', 'review', 'flag', 'no_role', 'suggest' ];

function ActionBadge( { id, label }: { id: string; label: string } ) {
	if ( STOPS.includes( id ) ) {
		return (
			<Badge className="sc:shrink sc:bg-warning sc:whitespace-normal sc:text-warning-foreground">
				{ label }
			</Badge>
		);
	}
	return (
		<Badge
			variant={ WAITS.includes( id ) ? 'outline' : 'secondary' }
			className="sc:shrink sc:whitespace-normal"
		>
			{ label }
		</Badge>
	);
}

/**
 * Who receives the items of a category.
 *
 * @param category Category.
 * @param field    Its address field.
 */
function recipient( category: Category, field: string ): string {
	const address = category.options?.[ field ] ?? '';
	if ( address !== '' && ! STOPS.includes( category.action ) ) {
		return address;
	}
	return field === 'route_to' && ! STOPS.includes( category.action )
		? __( 'Address of the form', 'sortcapy' )
		: '—';
}

/**
 * What to do with each category: a table, one row each. A row opens the
 * category on the side.
 *
 * Categories that are the terms of a taxonomy are listed as they are, under
 * the settings that choose them.
 *
 * @param props          Props.
 * @param props.source   Integration.
 * @param props.draft    Draft.
 * @param props.onChange Called with what changed.
 */
export function CategoriesTab( {
	source,
	draft,
	onChange,
}: {
	source: SourceInfo;
	draft: Draft;
	onChange: ( changes: Partial< Draft > ) => void;
} ) {
	const [ opened, setOpened ] = useState< string | null >( null );
	const addButton = useRef< HTMLButtonElement >( null );
	const removed = useRef( false );
	const editable = source.categories_editable;
	const { categories } = draft;
	const { outcomes, category_fields: categoryFields } = source;

	const columns = useMemo< ColumnDef< Row >[] >( () => {
		const address = categoryFields.find(
			( field ) => field.type === 'email'
		);
		return [
			{
				id: 'category',
				meta: { label: '' },
				header: __( 'Category', 'sortcapy' ),
				cell: ( { row } ) =>
					editable ? (
						<RowButton
							name={ row.original.label }
							problem={ itemProblem( row.original, categories ) }
							onClick={ () =>
								setOpened( row.original.key ?? null )
							}
						/>
					) : (
						<span className="sc:font-semibold sc:whitespace-normal">
							{ row.original.label }
						</span>
					),
			},
			{
				id: 'action',
				header: __( 'What to do', 'sortcapy' ),
				cell: ( { row } ) => (
					<ActionBadge
						id={ row.original.action }
						label={
							outcomes.find(
								( item ) => item.id === row.original.action
							)?.label ?? row.original.action
						}
					/>
				),
			},
			...( address
				? [
						{
							id: 'recipient',
							header: address.label,
							cell: ( { row } ) => (
								<span className="sc:break-all sc:whitespace-normal sc:text-muted-foreground">
									{ recipient( row.original, address.id ) }
								</span>
							),
						} satisfies ColumnDef< Row >,
					]
				: [] ),
			...( editable
				? [
						{
							id: 'edit',
							meta: { align: 'right' as const, label: '' },
							header: () => (
								<span className="sc:sr-only">
									{ __( 'Edit', 'sortcapy' ) }
								</span>
							),
							cell: () => <EditHint />,
						} satisfies ColumnDef< Row >,
					]
				: [] ),
		];
	}, [ categories, categoryFields, editable, outcomes ] );

	const add = () => {
		const category = newCategory( categories, outcomes );
		onChange( { categories: [ ...categories, category ] } );
		setOpened( category.key );
	};
	const close = ( category: DraftCategory ) => {
		// Opened by mistake: nothing typed, nothing to keep.
		if ( category.isNew && ! category.label && ! category.description ) {
			remove( category );
		}
		setOpened( null );
	};
	const remove = ( category: DraftCategory ) => {
		removed.current = true;
		onChange( {
			categories: categories.filter(
				( item ) => item.key !== category.key
			),
		} );
		setOpened( null );
	};
	const rows: Row[] = editable ? categories : source.settings.categories;
	const current = categories.find( ( item ) => item.key === opened );
	const choosing = fieldsOf( source, 'categories' );

	return (
		<div className="sc:flex sc:flex-col sc:gap-4">
			{ choosing.length > 0 && (
				<div className="sc:rounded-xl sc:border sc:bg-card sc:p-5 sc:shadow-sm sc:max-sm:p-4">
					<div className="sc:max-w-2xl">
						<SourceFields
							fields={ choosing }
							all={ source.fields }
							options={ draft.options }
							onChange={ ( options ) => onChange( { options } ) }
						/>
					</div>
				</div>
			) }
			<p className="sc:m-0 sc:max-w-3xl sc:text-sm sc:text-muted-foreground">
				{ editable
					? __(
							'SortCapy puts each item in one of these categories. Open a row to change it.',
							'sortcapy'
						)
					: __(
							'SortCapy chooses among these terms, edited in WordPress. After a change above, save to refresh the list.',
							'sortcapy'
						) }
			</p>
			<DataTable
				label={ __( 'Categories', 'sortcapy' ) }
				columns={ columns }
				data={ rows }
				getRowId={ ( row ) => row.key ?? row.id }
				rowClassName={ editable ? CLICKABLE_ROW : undefined }
				initialPageSize={ 20 }
			/>
			{ editable && (
				<div>
					<Button
						ref={ addButton }
						type="button"
						variant="outline"
						className="sc:max-sm:h-11"
						disabled={ categories.length >= MAX_CATEGORIES }
						onClick={ add }
					>
						<Plus aria-hidden="true" />
						{ __( 'Add a category', 'sortcapy' ) }
					</Button>
				</div>
			) }
			{ current && (
				<CategoryPanel
					category={ current }
					categories={ categories }
					outcomes={ outcomes }
					fields={ categoryFields }
					onChange={ ( changes ) =>
						onChange( {
							categories: categories.map( ( item ) =>
								item.key === current.key
									? { ...item, ...changes }
									: item
							),
						} )
					}
					onRemove={ () => remove( current ) }
					onClose={ () => close( current ) }
					onFocusAfter={ ( event ) => {
						if ( removed.current ) {
							// Its row is gone.
							removed.current = false;
							event.preventDefault();
							addButton.current?.focus();
						}
					} }
				/>
			) }
		</div>
	);
}
