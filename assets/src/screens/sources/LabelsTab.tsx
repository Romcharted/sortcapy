/**
 * External dependencies
 */
import { useMemo, useRef, useState } from 'react';
import type { ColumnDef } from '@tanstack/react-table';
import { Plus } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { FlagExample, SourceInfo } from '@/api/sources';
import { WithIllustration } from '@/components/brand/Illustration';
import { DataTable } from '@/components/DataTable';
import { Button } from '@/components/ui/button';
import { formatPercent } from '@/lib/format';
import { newFlag, type Draft, type DraftFlag } from './draft';
import { LabelPanel, labelProblem } from './LabelPanel';
import { CLICKABLE_ROW, EditHint, RowButton } from './RowButton';
import { slugify } from './slugify';

/**
 * Labels the owner defines (Source API 1.8): each one is a yes/no question
 * asked about every item, whatever its category. Examples are added in one
 * click.
 *
 * @param props          Props.
 * @param props.source   Integration.
 * @param props.draft    Draft.
 * @param props.onChange Called with what changed.
 */
export function LabelsTab( {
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
	const { flags } = draft;
	const actions = useMemo(
		() => source.flag_actions ?? [],
		[ source.flag_actions ]
	);
	const max = source.max_flags ?? 0;
	const full = flags.length >= max;
	const taken = new Set( flags.map( ( flag ) => flag.id ) );
	const examples = ( source.flag_examples ?? [] ).filter(
		( example ) => ! taken.has( slugify( example.label ) )
	);

	const columns = useMemo< ColumnDef< DraftFlag >[] >(
		() => [
			{
				id: 'label',
				meta: { label: '' },
				header: __( 'Label', 'sortcapy' ),
				cell: ( { row } ) => (
					<RowButton
						name={ row.original.label }
						problem={ labelProblem( row.original, flags ) }
						onClick={ () => setOpened( row.original.key ) }
					/>
				),
			},
			{
				id: 'actions',
				header: __( 'When it is set', 'sortcapy' ),
				cell: ( { row } ) => (
					<span className="sc:whitespace-normal sc:text-muted-foreground">
						{ actions
							.filter( ( action ) =>
								row.original.actions.includes( action.id )
							)
							.map( ( action ) => action.label )
							.join( ', ' ) || __( 'Only shown', 'sortcapy' ) }
					</span>
				),
			},
			{
				id: 'threshold',
				meta: { align: 'right' },
				header: __( 'From', 'sortcapy' ),
				cell: ( { row } ) =>
					formatPercent( Number( row.original.threshold ) / 100 ),
			},
			{
				id: 'edit',
				meta: { align: 'right', label: '' },
				header: () => (
					<span className="sc:sr-only">
						{ __( 'Edit', 'sortcapy' ) }
					</span>
				),
				cell: () => <EditHint />,
			},
		],
		[ actions, flags ]
	);

	const add = ( example?: FlagExample ) => {
		const flag = newFlag( flags, example, actions );
		onChange( { flags: [ ...flags, flag ] } );
		setOpened( flag.key );
	};
	const remove = ( flag: DraftFlag ) => {
		removed.current = true;
		onChange( {
			flags: flags.filter( ( item ) => item.key !== flag.key ),
		} );
		setOpened( null );
	};
	const close = ( flag: DraftFlag ) => {
		// Opened by mistake: nothing typed, nothing to keep.
		if ( flag.isNew && ! flag.label && ! flag.description ) {
			remove( flag );
		}
		setOpened( null );
	};
	const current = flags.find( ( flag ) => flag.key === opened );

	const buttons = (
		<div className="sc:flex sc:flex-wrap sc:gap-2">
			{ examples.map( ( example, index ) => (
				<Button
					key={ example.label }
					type="button"
					variant={
						flags.length === 0 && index === 0
							? 'default'
							: 'outline'
					}
					className="sc:max-sm:h-11"
					disabled={ full }
					onClick={ () => add( example ) }
				>
					<Plus aria-hidden="true" />
					{ example.label }
				</Button>
			) ) }
			<Button
				ref={ addButton }
				type="button"
				variant="outline"
				className="sc:max-sm:h-11"
				disabled={ full }
				onClick={ () => add() }
			>
				<Plus aria-hidden="true" />
				{ __( 'Another label', 'sortcapy' ) }
			</Button>
		</div>
	);

	return (
		<div
			className="sc:flex sc:flex-col sc:gap-4"
			data-testid="sortcapy-labels"
		>
			{ flags.length === 0 ? (
				<div className="sc:rounded-xl sc:border sc:bg-card sc:p-5 sc:shadow-sm">
					<WithIllustration name="review-empty">
						<div className="sc:flex sc:flex-col sc:gap-3">
							<div>
								<h2 className="sc:m-0 sc:text-base sc:font-semibold sc:text-foreground">
									{ __( 'No label', 'sortcapy' ) }
								</h2>
								<p className="sc:m-0 sc:text-sm sc:text-muted-foreground">
									{ __(
										'A label is added to the category, for example "Urgent" on a quote request. An item can have several.',
										'sortcapy'
									) }
								</p>
							</div>
							{ buttons }
						</div>
					</WithIllustration>
				</div>
			) : (
				<>
					<p className="sc:m-0 sc:max-w-3xl sc:text-sm sc:text-muted-foreground">
						{ __(
							'Each label is a yes/no question asked about every item, whatever its category. An item can have several.',
							'sortcapy'
						) }
					</p>
					<DataTable
						label={ __( 'Labels', 'sortcapy' ) }
						columns={ columns }
						data={ flags }
						getRowId={ ( row ) => row.key }
						rowClassName={ CLICKABLE_ROW }
						initialPageSize={ max || 10 }
					/>
					{ buttons }
				</>
			) }
			<p
				className="sc:m-0 sc:text-xs sc:text-muted-foreground"
				data-testid="sortcapy-labels-cost"
			>
				{ sprintf(
					/* translators: 1: number of labels, 2: most labels. */
					_n(
						'%1$d label of %2$d.',
						'%1$d labels of %2$d.',
						flags.length,
						'sortcapy'
					),
					flags.length,
					max
				) }{ ' ' }
				{ __(
					'Each one adds about 30 input tokens to every item checked. Cost estimates include them.',
					'sortcapy'
				) }
			</p>
			{ current && (
				<LabelPanel
					flag={ current }
					flags={ flags }
					actions={ actions }
					fields={ source.flag_fields ?? [] }
					onChange={ ( changes ) =>
						onChange( {
							flags: flags.map( ( item ) =>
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
