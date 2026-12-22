import { useState } from 'react';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { PeriodField, periodText, type Period } from './PeriodField';
import { PortalContainer } from './PortalContainer';
import { fromDay, toDay } from '@/lib/dates';

function Field( {
	initial = { after: '', before: '' },
	onChange,
}: {
	initial?: Period;
	onChange: ( period: Period ) => void;
} ) {
	const [ value, setValue ] = useState( initial );
	return (
		<PortalContainer>
			<PeriodField
				value={ value }
				onChange={ ( next ) => {
					setValue( next );
					onChange( next );
				} }
			/>
		</PortalContainer>
	);
}

describe( 'PeriodField', () => {
	beforeEach( () => {
		vi.useFakeTimers( { toFake: [ 'Date' ] } );
		vi.setSystemTime( new Date( 2026, 10, 24, 12 ) );
	} );
	afterEach( () => {
		vi.useRealTimers();
	} );

	it( 'takes a first and a last day, in any order, then closes', async () => {
		const onChange = vi.fn();
		render( <Field onChange={ onChange } /> );

		await userEvent.click(
			screen.getByRole( 'button', { name: /Period/ } )
		);
		await userEvent.click(
			await screen.findByRole( 'button', { name: /November 19, 2026/ } )
		);
		expect( onChange ).not.toHaveBeenCalled();
		expect( screen.getByText( /now choose the last day/ ) ).toBeVisible();
		await userEvent.click(
			screen.getByRole( 'button', { name: /November 5, 2026/ } )
		);

		expect( onChange ).toHaveBeenCalledExactlyOnceWith( {
			after: '2026-11-05',
			before: '2026-11-19',
		} );
		await waitFor( () =>
			expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument()
		);
		expect(
			screen.getByRole( 'button', { name: /Nov 5, 2026 – Nov 19, 2026/ } )
		).toBeInTheDocument();
	} );

	it( 'starts a new period over a complete one', async () => {
		const onChange = vi.fn();
		render(
			<Field
				initial={ { after: '2026-11-02', before: '2026-11-20' } }
				onChange={ onChange }
			/>
		);
		await userEvent.click(
			screen.getByRole( 'button', { name: /Period/ } )
		);
		const tenth = await screen.findByRole( 'button', {
			name: /November 10, 2026/,
		} );
		await userEvent.click( tenth );
		await userEvent.click(
			screen.getByRole( 'button', { name: /November 10, 2026/ } )
		);

		expect( onChange ).toHaveBeenCalledExactlyOnceWith( {
			after: '2026-11-10',
			before: '2026-11-10',
		} );
	} );

	it( 'offers the usual periods and refuses the future', async () => {
		const onChange = vi.fn();
		render( <Field onChange={ onChange } /> );
		await userEvent.click(
			screen.getByRole( 'button', { name: /Period/ } )
		);
		expect(
			await screen.findByRole( 'button', { name: /November 25, 2026/ } )
		).toBeDisabled();

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Last 12 months' } )
		);
		expect( onChange ).toHaveBeenLastCalledWith( {
			after: '2025-11-24',
			before: '',
		} );
	} );

	it( 'reads and writes calendar days without any time zone', () => {
		expect( toDay( new Date( 2026, 0, 3, 23, 59 ) ) ).toBe( '2026-01-03' );
		expect( fromDay( '2026-02-31' ) ).toBeUndefined();
		expect( fromDay( '' ) ).toBeUndefined();
		expect( toDay( fromDay( '2026-02-28' )! ) ).toBe( '2026-02-28' );
		expect( periodText( { after: '', before: '2026-01-03' } ) ).toBe(
			'Until Jan 3, 2026'
		);
	} );
} );
