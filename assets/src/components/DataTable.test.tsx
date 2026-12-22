import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import type { ColumnDef, PaginationState } from '@tanstack/react-table';
import { describe, expect, it, vi } from 'vitest';

import { DataTable, DataTableColumnHeader } from './DataTable';
import { PortalContainer } from './PortalContainer';

interface Fruit {
	id: string;
	name: string;
	stock: number;
}

const columns: ColumnDef< Fruit, any >[] = [
	{
		accessorKey: 'name',
		header: ( { column } ) => (
			<DataTableColumnHeader column={ column } title="Name" />
		),
	},
	{
		accessorKey: 'stock',
		header: ( { column } ) => (
			<DataTableColumnHeader column={ column } title="Stock" />
		),
	},
];

const fruits: Fruit[] = [
	{ id: 'b', name: 'Banana', stock: 3 },
	{ id: 'a', name: 'Apple', stock: 12 },
	{ id: 'c', name: 'Cherry', stock: 7 },
];

function manyFruits( count: number ): Fruit[] {
	return Array.from( { length: count }, ( _, i ) => ( {
		id: `f${ i + 1 }`,
		name: `Fruit ${ String( i + 1 ).padStart( 2, '0' ) }`,
		stock: i,
	} ) );
}

function bodyRows() {
	const [ , body ] = screen.getAllByRole( 'rowgroup' );
	return within( body! ).getAllByRole( 'row' );
}

function firstCellTexts() {
	return bodyRows().map(
		( row ) => within( row ).getAllByRole( 'cell' )[ 0 ]!.textContent
	);
}

function renderTable(
	props: Partial< Parameters< typeof DataTable< Fruit > >[ 0 ] > = {}
) {
	return render(
		<PortalContainer>
			<DataTable< Fruit >
				label="Fruits"
				columns={ columns }
				data={ fruits }
				getRowId={ ( row ) => row.id }
				{ ...props }
			/>
		</PortalContainer>
	);
}

describe( 'DataTable', () => {
	it( 'renders a labelled table with one row per item', () => {
		renderTable();

		expect(
			screen.getByRole( 'table', { name: 'Fruits' } )
		).toBeInTheDocument();
		expect( firstCellTexts() ).toEqual( [ 'Banana', 'Apple', 'Cherry' ] );
	} );

	it( 'shows no pager for one page and no count while nothing is selected', () => {
		renderTable( { enableRowSelection: true } );
		expect( screen.queryByRole( 'button', { name: 'Next' } ) ).toBeNull();
		expect( screen.queryByText( /selected/ ) ).toBeNull();
	} );

	it( 'sorts on a text header, and names each cell for narrow screens', async () => {
		renderTable( {
			columns: [
				{ accessorKey: 'name', header: 'Name', meta: { label: '' } },
				{
					accessorKey: 'stock',
					header: 'Stock',
					meta: { align: 'right' },
				},
			],
		} );
		const [ name, stock ] = within( bodyRows()[ 0 ]! ).getAllByRole(
			'cell'
		);
		expect( name ).toHaveAttribute( 'data-label', '' );
		expect( stock ).toHaveAttribute( 'data-label', 'Stock' );

		await userEvent.click( screen.getByRole( 'button', { name: /Name/ } ) );
		expect( firstCellTexts() ).toEqual( [ 'Apple', 'Banana', 'Cherry' ] );
	} );

	it( 'sorts ascending, then descending, then back to the original order', async () => {
		const user = userEvent.setup();
		renderTable();
		const header = screen.getByRole( 'columnheader', { name: /Name/ } );
		const button = within( header ).getByRole( 'button', { name: /Name/ } );

		expect( header ).toHaveAttribute( 'aria-sort', 'none' );

		await user.click( button );
		expect( firstCellTexts() ).toEqual( [ 'Apple', 'Banana', 'Cherry' ] );
		expect( header ).toHaveAttribute( 'aria-sort', 'ascending' );

		await user.click( button );
		expect( firstCellTexts() ).toEqual( [ 'Cherry', 'Banana', 'Apple' ] );
		expect( header ).toHaveAttribute( 'aria-sort', 'descending' );

		await user.click( button );
		expect( firstCellTexts() ).toEqual( [ 'Banana', 'Apple', 'Cherry' ] );
	} );

	it( 'sorts numbers numerically, highest first (TanStack default)', async () => {
		const user = userEvent.setup();
		renderTable();

		await user.click( screen.getByRole( 'button', { name: /Stock/ } ) );
		expect( firstCellTexts() ).toEqual( [ 'Apple', 'Cherry', 'Banana' ] );

		await user.click( screen.getByRole( 'button', { name: /Stock/ } ) );
		expect( firstCellTexts() ).toEqual( [ 'Banana', 'Cherry', 'Apple' ] );
	} );

	it( 'paginates and moves between pages', async () => {
		const user = userEvent.setup();
		renderTable( { data: manyFruits( 25 ), initialPageSize: 10 } );

		expect( screen.getByText( 'Page 1 of 3' ) ).toBeInTheDocument();
		expect( bodyRows() ).toHaveLength( 10 );
		expect(
			screen.getByRole( 'button', { name: 'Previous' } )
		).toBeDisabled();

		await user.click( screen.getByRole( 'button', { name: 'Next' } ) );
		expect( screen.getByText( 'Page 2 of 3' ) ).toBeInTheDocument();
		expect( firstCellTexts()[ 0 ] ).toBe( 'Fruit 11' );

		await user.click( screen.getByRole( 'button', { name: 'Next' } ) );
		expect( bodyRows() ).toHaveLength( 5 );
		expect( screen.getByRole( 'button', { name: 'Next' } ) ).toBeDisabled();

		await user.click( screen.getByRole( 'button', { name: 'Previous' } ) );
		expect( screen.getByText( 'Page 2 of 3' ) ).toBeInTheDocument();
	} );

	it( 'keeps the sort across pages', async () => {
		const user = userEvent.setup();
		renderTable( { data: manyFruits( 15 ), initialPageSize: 10 } );

		await user.click( screen.getByRole( 'button', { name: /Name/ } ) );
		await user.click( screen.getByRole( 'button', { name: /Name/ } ) );
		expect( firstCellTexts()[ 0 ] ).toBe( 'Fruit 15' );

		await user.click( screen.getByRole( 'button', { name: 'Next' } ) );
		expect( firstCellTexts() ).toEqual( [
			'Fruit 05',
			'Fruit 04',
			'Fruit 03',
			'Fruit 02',
			'Fruit 01',
		] );
	} );

	it( 'filters rows with the search box', async () => {
		const user = userEvent.setup();
		renderTable( { enableFilter: true } );

		await user.type( screen.getByRole( 'searchbox' ), 'err' );

		expect( firstCellTexts() ).toEqual( [ 'Cherry' ] );
	} );

	it( 'shows the empty message when nothing matches', async () => {
		const user = userEvent.setup();
		renderTable( { enableFilter: true, emptyMessage: 'Nothing here' } );

		await user.type( screen.getByRole( 'searchbox' ), 'zzz' );

		expect( screen.getByText( 'Nothing here' ) ).toBeInTheDocument();
	} );

	it( 'selects rows and reports the selection', async () => {
		const user = userEvent.setup();
		const onRowSelectionChange = vi.fn();
		renderTable( { enableRowSelection: true, onRowSelectionChange } );

		const [ first ] = screen.getAllByRole( 'checkbox', {
			name: 'Select row',
		} );
		await user.click( first! );

		expect(
			screen.getByText( '1 of 3 row(s) selected.' )
		).toBeInTheDocument();
		expect( onRowSelectionChange ).toHaveBeenLastCalledWith( [
			fruits[ 0 ],
		] );

		await user.click(
			screen.getByRole( 'checkbox', {
				name: 'Select all rows on this page',
			} )
		);
		expect(
			screen.getByText( '3 of 3 row(s) selected.' )
		).toBeInTheDocument();
	} );

	it( 'supports controlled, server-side pagination', async () => {
		const user = userEvent.setup();
		const onPaginationChange = vi.fn();

		function ServerTable() {
			const [ pagination, setPagination ] = useState< PaginationState >( {
				pageIndex: 0,
				pageSize: 2,
			} );
			const page = manyFruits( 6 ).slice(
				pagination.pageIndex * pagination.pageSize,
				( pagination.pageIndex + 1 ) * pagination.pageSize
			);
			return (
				<DataTable< Fruit >
					label="Server fruits"
					columns={ columns }
					data={ page }
					manualPagination
					rowCount={ 6 }
					pagination={ pagination }
					onPaginationChange={ ( updater ) => {
						onPaginationChange( updater );
						setPagination( ( old ) =>
							typeof updater === 'function'
								? updater( old )
								: updater
						);
					} }
				/>
			);
		}

		render(
			<PortalContainer>
				<ServerTable />
			</PortalContainer>
		);

		expect( screen.getByText( 'Page 1 of 3' ) ).toBeInTheDocument();
		await user.click( screen.getByRole( 'button', { name: 'Next' } ) );

		expect( onPaginationChange ).toHaveBeenCalledTimes( 1 );
		expect( screen.getByText( 'Page 2 of 3' ) ).toBeInTheDocument();
		expect( firstCellTexts() ).toEqual( [ 'Fruit 03', 'Fruit 04' ] );
	} );
} );
