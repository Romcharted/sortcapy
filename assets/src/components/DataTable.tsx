/**
 * External dependencies
 */
import { useMemo, useState, type ReactNode } from 'react';
import {
	flexRender,
	getCoreRowModel,
	getFilteredRowModel,
	getPaginationRowModel,
	getSortedRowModel,
	useReactTable,
	type Column,
	type ColumnDef,
	type Header,
	type OnChangeFn,
	type PaginationState,
	type RowData,
	type RowSelectionState,
	type SortingState,
	type Updater,
} from '@tanstack/react-table';
import { ArrowDown, ArrowUp, ArrowUpDown } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import {
	Table,
	TableBody,
	TableCell,
	TableHead,
	TableHeader,
	TableRow,
} from '@/components/ui/table';
import { cn } from '@/lib/utils';

declare module '@tanstack/react-table' {
	// eslint-disable-next-line @typescript-eslint/no-unused-vars -- The interface being extended declares both parameters.
	interface ColumnMeta< TData extends RowData, TValue > {
		/** Numbers go to the right, with digits of equal width. */
		align?: 'right';
		/**
		 * Name of the column on a narrow screen, where each row is a card.
		 * Defaults to the header when it is text; '' shows none.
		 */
		label?: string;
	}
}

export interface DataTableProps< TData > {
	/** Column definitions (TanStack Table). */
	columns: ColumnDef< TData, any >[];
	/** Rows of the current page (server mode) or of the whole set (client mode). */
	data: TData[];
	/** Accessible name of the table. */
	label: string;
	/** Stable row id; defaults to the row index. */
	getRowId?: ( row: TData, index: number ) => string;
	/** Shows a search box filtering every column. */
	enableFilter?: boolean;
	filterPlaceholder?: string;
	/** Adds a checkbox column to select rows. */
	enableRowSelection?: boolean;
	onRowSelectionChange?: ( rows: TData[] ) => void;

	/** Controlled sorting: pass both to manage sorting from the outside. */
	sorting?: SortingState;
	onSortingChange?: OnChangeFn< SortingState >;
	/** Controlled pagination: pass both to manage pages from the outside. */
	pagination?: PaginationState;
	onPaginationChange?: OnChangeFn< PaginationState >;
	/** Server mode: the parent sorts and paginates, `data` is one page. */
	manualSorting?: boolean;
	manualPagination?: boolean;
	/** Total number of rows in server mode. */
	rowCount?: number;

	pageSizeOptions?: number[];
	initialPageSize?: number;
	emptyMessage?: string;
	className?: string;
}

function resolve< T >( updater: Updater< T >, previous: T ): T {
	return typeof updater === 'function'
		? ( updater as ( old: T ) => T )( previous )
		: updater;
}

/**
 * Generic table built on TanStack Table, following shadcn/ui's "data table"
 * pattern: sorting, pagination, global filter and row selection. A column
 * with a value and a text header sorts by itself; the pager appears from two
 * pages on. Below 640 px each row becomes a card, so no button hides behind
 * a horizontal scroll. The roles are written out: browsers drop those of a
 * table whose cells are laid out as blocks. Sorting and
 * pagination work uncontrolled by default and can be controlled (with
 * `manualSorting` / `manualPagination`) for server-side data later.
 * @param root0
 * @param root0.columns
 * @param root0.data
 * @param root0.label
 * @param root0.getRowId
 * @param root0.enableFilter
 * @param root0.filterPlaceholder
 * @param root0.enableRowSelection
 * @param root0.onRowSelectionChange
 * @param root0.sorting
 * @param root0.onSortingChange
 * @param root0.pagination
 * @param root0.onPaginationChange
 * @param root0.manualSorting
 * @param root0.manualPagination
 * @param root0.rowCount
 * @param root0.initialPageSize
 * @param root0.emptyMessage
 * @param root0.className
 */
export function DataTable< TData >( {
	columns,
	data,
	label,
	getRowId,
	enableFilter = false,
	filterPlaceholder,
	enableRowSelection = false,
	onRowSelectionChange,
	sorting: controlledSorting,
	onSortingChange,
	pagination: controlledPagination,
	onPaginationChange,
	manualSorting = false,
	manualPagination = false,
	rowCount,
	initialPageSize = 10,
	emptyMessage,
	className,
}: DataTableProps< TData > ) {
	const [ localSorting, setLocalSorting ] = useState< SortingState >( [] );
	const [ localPagination, setLocalPagination ] = useState< PaginationState >(
		{ pageIndex: 0, pageSize: initialPageSize }
	);
	const [ globalFilter, setGlobalFilter ] = useState( '' );
	const [ rowSelection, setRowSelection ] = useState< RowSelectionState >(
		{}
	);

	const sorting = controlledSorting ?? localSorting;
	const pagination = controlledPagination ?? localPagination;

	const allColumns = useMemo< ColumnDef< TData, any >[] >(
		() =>
			enableRowSelection
				? [ selectionColumn< TData >(), ...columns ]
				: columns,
		[ columns, enableRowSelection ]
	);

	const table = useReactTable( {
		data,
		columns: allColumns,
		getRowId,
		state: { sorting, pagination, globalFilter, rowSelection },
		onSortingChange: ( updater ) => {
			if ( onSortingChange ) {
				onSortingChange( updater );
			}
			if ( controlledSorting === undefined ) {
				setLocalSorting( ( old ) => resolve( updater, old ) );
			}
		},
		onPaginationChange: ( updater ) => {
			if ( onPaginationChange ) {
				onPaginationChange( updater );
			}
			if ( controlledPagination === undefined ) {
				setLocalPagination( ( old ) => resolve( updater, old ) );
			}
		},
		onGlobalFilterChange: setGlobalFilter,
		onRowSelectionChange: ( updater ) => {
			setRowSelection( ( old ) => {
				const next = resolve( updater, old );
				if ( onRowSelectionChange ) {
					const ids = Object.keys( next ).filter(
						( id ) => next[ id ]
					);
					onRowSelectionChange(
						ids
							.map( ( id ) => table.getRow( id, true )?.original )
							.filter(
								( row ): row is TData => row !== undefined
							)
					);
				}
				return next;
			} );
		},
		enableRowSelection,
		manualSorting,
		manualPagination,
		rowCount,
		autoResetPageIndex: false,
		getCoreRowModel: getCoreRowModel(),
		getSortedRowModel: manualSorting ? undefined : getSortedRowModel(),
		getFilteredRowModel: getFilteredRowModel(),
		getPaginationRowModel: manualPagination
			? undefined
			: getPaginationRowModel(),
	} );

	const rows = table.getRowModel().rows;
	const pageCount = Math.max( table.getPageCount(), 1 );
	const selectedCount = table.getFilteredSelectedRowModel().rows.length;
	const totalCount = table.getFilteredRowModel().rows.length;

	return (
		<div className={ cn( 'sc:flex sc:flex-col sc:gap-3', className ) }>
			{ enableFilter && (
				<Input
					type="search"
					value={ globalFilter }
					onChange={ ( event ) => {
						setGlobalFilter( event.target.value );
						table.setPageIndex( 0 );
					} }
					placeholder={
						filterPlaceholder ?? __( 'Filter…', 'sortcapy' )
					}
					aria-label={
						filterPlaceholder ?? __( 'Filter rows', 'sortcapy' )
					}
					className="sc:max-w-xs"
				/>
			) }

			<Table role="table" aria-label={ label }>
				<TableHeader role="rowgroup" className="sc:max-sm:sr-only">
					{ table.getHeaderGroups().map( ( headerGroup ) => (
						<TableRow key={ headerGroup.id } role="row">
							{ headerGroup.headers.map( ( header ) => (
								<TableHead
									key={ header.id }
									role="columnheader"
									aria-sort={ ariaSort( header.column ) }
									className={ cn(
										header.column.columnDef.meta?.align ===
											'right' && 'sc:text-right'
									) }
								>
									{ headerContent( header ) }
								</TableHead>
							) ) }
						</TableRow>
					) ) }
				</TableHeader>
				<TableBody role="rowgroup" className="sc:max-sm:block">
					{ rows.length > 0 ? (
						rows.map( ( row ) => (
							<TableRow
								key={ row.id }
								role="row"
								className="sc:max-sm:block sc:max-sm:py-2"
								data-state={
									row.getIsSelected() ? 'selected' : undefined
								}
							>
								{ row.getVisibleCells().map( ( cell ) => (
									<TableCell
										key={ cell.id }
										role="cell"
										data-label={ columnLabel(
											cell.column
										) }
										className={ cn(
											'sc:max-sm:flex sc:max-sm:h-auto sc:max-sm:flex-wrap sc:max-sm:items-center sc:max-sm:justify-between sc:max-sm:gap-x-3 sc:max-sm:py-1.5 sc:max-sm:whitespace-normal sc:max-sm:before:text-xs sc:max-sm:before:text-muted-foreground sc:max-sm:before:content-[attr(data-label)] sc:max-sm:data-[label=""]:before:hidden',
											cell.column.columnDef.meta
												?.align === 'right' &&
												'sc:text-right sc:tabular-nums'
										) }
									>
										{ flexRender(
											cell.column.columnDef.cell,
											cell.getContext()
										) }
									</TableCell>
								) ) }
							</TableRow>
						) )
					) : (
						<TableRow role="row" className="sc:max-sm:block">
							<TableCell
								role="cell"
								colSpan={ allColumns.length }
								className="sc:h-24 sc:text-center sc:whitespace-normal sc:text-muted-foreground sc:max-sm:block sc:max-sm:h-auto sc:max-sm:py-6"
							>
								{ emptyMessage ??
									__( 'No results.', 'sortcapy' ) }
							</TableCell>
						</TableRow>
					) }
				</TableBody>
			</Table>

			{ ( pageCount > 1 || selectedCount > 0 ) && (
				<div className="sc:flex sc:flex-wrap sc:items-center sc:justify-between sc:gap-2 sc:text-muted-foreground">
					<div className="sc:text-sm">
						{ selectedCount > 0 &&
							sprintf(
								/* translators: 1: number of selected rows, 2: number of rows. */
								__(
									'%1$d of %2$d row(s) selected.',
									'sortcapy'
								),
								selectedCount,
								totalCount
							) }
					</div>
					{ pageCount > 1 && (
						<div className="sc:flex sc:items-center sc:gap-2">
							<span className="sc:text-sm" aria-live="polite">
								{ sprintf(
									/* translators: 1: current page, 2: number of pages. */
									__( 'Page %1$d of %2$d', 'sortcapy' ),
									pagination.pageIndex + 1,
									pageCount
								) }
							</span>
							<Button
								type="button"
								variant="outline"
								size="sm"
								onClick={ () => table.previousPage() }
								disabled={ ! table.getCanPreviousPage() }
							>
								{ __( 'Previous', 'sortcapy' ) }
							</Button>
							<Button
								type="button"
								variant="outline"
								size="sm"
								onClick={ () => table.nextPage() }
								disabled={ ! table.getCanNextPage() }
							>
								{ __( 'Next', 'sortcapy' ) }
							</Button>
						</div>
					) }
				</div>
			) }
		</div>
	);
}

/**
 * Value of aria-sort, only on the columns that sort.
 *
 * @param column Column.
 */
function ariaSort< TData >(
	column: Column< TData, unknown >
): 'ascending' | 'descending' | 'none' | undefined {
	if ( ! column.getCanSort() ) {
		return undefined;
	}
	const sorted = column.getIsSorted();
	if ( sorted === false ) {
		return 'none';
	}
	return sorted === 'asc' ? 'ascending' : 'descending';
}

/**
 * Header of a column: a text header sorts when its column can.
 *
 * @param header Header.
 */
function headerContent< TData >( header: Header< TData, unknown > ): ReactNode {
	if ( header.isPlaceholder ) {
		return null;
	}
	const { header: content, meta } = header.column.columnDef;
	if ( typeof content === 'string' && header.column.getCanSort() ) {
		return (
			<DataTableColumnHeader
				column={ header.column }
				title={ content }
				className={ cn(
					meta?.align === 'right' &&
						'sc:-mr-2.5 sc:ml-0 sc:flex-row-reverse'
				) }
			/>
		);
	}
	return flexRender( content, header.getContext() );
}

/**
 * Name of a column on a narrow screen.
 *
 * @param column Column.
 */
function columnLabel< TData >( column: Column< TData, unknown > ): string {
	const { meta, header } = column.columnDef;
	return meta?.label ?? ( typeof header === 'string' ? header : '' );
}

/**
 * Sortable column header: a button that cycles ascending → descending → none.
 * @param root0
 * @param root0.column
 * @param root0.title
 * @param root0.className
 */
export function DataTableColumnHeader< TData, TValue >( {
	column,
	title,
	className,
}: {
	column: Column< TData, TValue >;
	title: string;
	className?: string;
} ) {
	if ( ! column.getCanSort() ) {
		return <span>{ title }</span>;
	}
	const sorted = column.getIsSorted();
	let Icon = ArrowUpDown;
	if ( sorted === 'asc' ) {
		Icon = ArrowUp;
	} else if ( sorted === 'desc' ) {
		Icon = ArrowDown;
	}
	return (
		<Button
			type="button"
			variant="ghost"
			size="sm"
			className={ cn( 'sc:-ml-2.5 sc:h-8 sc:text-xs', className ) }
			onClick={ column.getToggleSortingHandler() }
		>
			{ title }
			<Icon aria-hidden="true" />
		</Button>
	);
}

function selectionColumn< TData >(): ColumnDef< TData > {
	return {
		id: 'select',
		enableSorting: false,
		enableGlobalFilter: false,
		meta: { label: '' },
		header: ( { table } ) => (
			<Checkbox
				checked={
					table.getIsAllPageRowsSelected() ||
					( table.getIsSomePageRowsSelected() && 'indeterminate' )
				}
				onCheckedChange={ ( value ) =>
					table.toggleAllPageRowsSelected( value === true )
				}
				aria-label={ __( 'Select all rows on this page', 'sortcapy' ) }
			/>
		),
		cell: ( { row } ) => (
			<Checkbox
				checked={ row.getIsSelected() }
				onCheckedChange={ ( value ) =>
					row.toggleSelected( value === true )
				}
				aria-label={ __( 'Select row', 'sortcapy' ) }
			/>
		),
	};
}
