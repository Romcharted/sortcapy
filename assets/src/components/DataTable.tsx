/**
 * External dependencies
 */
import { useMemo, useState } from 'react';
import {
	flexRender,
	getCoreRowModel,
	getFilteredRowModel,
	getPaginationRowModel,
	getSortedRowModel,
	useReactTable,
	type Column,
	type ColumnDef,
	type OnChangeFn,
	type PaginationState,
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
	/** Shows the pager under the table (off for a few fixed rows). */
	showPagination?: boolean;
	className?: string;
}

function resolve< T >( updater: Updater< T >, previous: T ): T {
	return typeof updater === 'function'
		? ( updater as ( old: T ) => T )( previous )
		: updater;
}

/**
 * Generic table built on TanStack Table, following shadcn/ui's "data table"
 * pattern: sorting, pagination, global filter and row selection. Sorting and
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
 * @param root0.showPagination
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
	showPagination = true,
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

			<div className="sc:overflow-hidden sc:rounded-md sc:border">
				<Table aria-label={ label }>
					<TableHeader>
						{ table.getHeaderGroups().map( ( headerGroup ) => (
							<TableRow key={ headerGroup.id }>
								{ headerGroup.headers.map( ( header ) => {
									const sorted = header.column.getIsSorted();
									let ariaSort:
										| 'ascending'
										| 'descending'
										| 'none'
										| undefined;
									if ( header.column.getCanSort() ) {
										ariaSort = 'none';
										if ( sorted === 'asc' ) {
											ariaSort = 'ascending';
										} else if ( sorted === 'desc' ) {
											ariaSort = 'descending';
										}
									}
									return (
										<TableHead
											key={ header.id }
											aria-sort={ ariaSort }
										>
											{ header.isPlaceholder
												? null
												: flexRender(
														header.column.columnDef
															.header,
														header.getContext()
													) }
										</TableHead>
									);
								} ) }
							</TableRow>
						) ) }
					</TableHeader>
					<TableBody>
						{ rows.length > 0 ? (
							rows.map( ( row ) => (
								<TableRow
									key={ row.id }
									data-state={
										row.getIsSelected()
											? 'selected'
											: undefined
									}
								>
									{ row.getVisibleCells().map( ( cell ) => (
										<TableCell key={ cell.id }>
											{ flexRender(
												cell.column.columnDef.cell,
												cell.getContext()
											) }
										</TableCell>
									) ) }
								</TableRow>
							) )
						) : (
							<TableRow>
								<TableCell
									colSpan={ allColumns.length }
									className="sc:h-24 sc:text-center"
								>
									{ emptyMessage ??
										__( 'No results.', 'sortcapy' ) }
								</TableCell>
							</TableRow>
						) }
					</TableBody>
				</Table>
			</div>

			{ showPagination && (
				<div className="sc:flex sc:items-center sc:justify-between sc:gap-2 sc:text-muted-foreground">
					<div className="sc:text-sm">
						{ enableRowSelection &&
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
							variant="outline"
							size="sm"
							onClick={ () => table.previousPage() }
							disabled={ ! table.getCanPreviousPage() }
						>
							{ __( 'Previous', 'sortcapy' ) }
						</Button>
						<Button
							variant="outline"
							size="sm"
							onClick={ () => table.nextPage() }
							disabled={ ! table.getCanNextPage() }
						>
							{ __( 'Next', 'sortcapy' ) }
						</Button>
					</div>
				</div>
			) }
		</div>
	);
}

/**
 * Sortable column header: a button that cycles ascending → descending → none.
 * @param root0
 * @param root0.column
 * @param root0.title
 */
export function DataTableColumnHeader< TData, TValue >( {
	column,
	title,
}: {
	column: Column< TData, TValue >;
	title: string;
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
			variant="ghost"
			size="sm"
			className="sc:-ml-3 sc:h-8"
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
