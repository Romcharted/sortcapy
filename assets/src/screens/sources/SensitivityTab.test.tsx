/**
 * External dependencies
 */
import { useState } from 'react';
import { fireEvent, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it } from 'vitest';

/**
 * Internal dependencies
 */
import type { SourceInfo, SourceValues } from '@/api/sources';
import { handlePosition } from '@/components/ui/slider';
import { draftFrom } from './draft';
import { SensitivityTab } from './SensitivityTab';

const settings: SourceValues = {
	auto_threshold: 0.85,
	review_floor: 0.6,
	categories: [
		{ id: 'spam', label: 'Spam', description: 'Ads.', action: 'spam' },
		{ id: 'ham', label: 'Genuine', description: 'Real.', action: 'hold' },
	],
	options: {},
};

const COMMENTS: SourceInfo = {
	id: 'comments',
	label: 'Comments',
	description: '',
	available: true,
	missing: [],
	enabled: true,
	settings,
	defaults: settings,
	outcomes: [ { id: 'spam', label: 'Mark as spam' } ],
	fields: [],
	category_fields: [],
	categories_editable: true,
};

function Harness( { source = COMMENTS }: { source?: SourceInfo } ) {
	const [ draft, setDraft ] = useState( () => draftFrom( source.settings ) );
	return (
		<SensitivityTab
			source={ source }
			draft={ draft }
			onChange={ ( changes ) =>
				setDraft( ( before ) => ( { ...before, ...changes } ) )
			}
		/>
	);
}

const handles = () =>
	screen
		.getAllByRole( 'slider' )
		.map( ( handle ) => Number( handle.getAttribute( 'aria-valuenow' ) ) );

describe( 'SensitivityTab', () => {
	it( 'sets both handles with a level', async () => {
		const user = userEvent.setup();
		render( <Harness /> );
		expect(
			screen.getByRole( 'radio', { name: 'Balanced' } )
		).toBeChecked();
		expect( handles() ).toEqual( [ 60, 85 ] );

		await user.click( screen.getByRole( 'radio', { name: 'Careful' } ) );
		expect( handles() ).toEqual( [ 70, 95 ] );
		await user.click( screen.getByRole( 'radio', { name: 'Autonomous' } ) );
		expect( handles() ).toEqual( [ 50, 75 ] );
		// Pressed again, the level stays.
		await user.click( screen.getByRole( 'radio', { name: 'Autonomous' } ) );
		expect(
			screen.getByRole( 'radio', { name: 'Autonomous' } )
		).toBeChecked();
	} );

	it( 'moves with the keyboard, says what each range does, and never crosses', () => {
		render( <Harness /> );
		const floor = screen.getByRole( 'slider', {
			name: 'Cautious action from',
		} );
		expect( floor ).toHaveAttribute( 'aria-valuetext', '60%' );
		floor.focus();
		fireEvent.keyDown( floor, { key: 'ArrowRight' } );

		expect( handles() ).toEqual( [ 61, 85 ] );
		expect(
			screen.getByTestId( 'sortcapy-custom-level' )
		).toBeInTheDocument();
		const zones = screen.getByTestId( 'sortcapy-zones' );
		expect( zones ).toHaveTextContent( 'You check: below 61%' );
		expect( zones ).toHaveTextContent( 'Cautious action: from 61% to 85%' );
		expect( zones ).toHaveTextContent( 'On its own: from 85%' );

		fireEvent.keyDown( floor, { key: 'End' } );
		const [ low = 0, high = 0 ] = handles();
		expect( low ).toBeLessThanOrEqual( high );
	} );

	it( 'takes a threshold per category, not under the first handle', () => {
		render( <Harness /> );
		const own = screen.getByLabelText( 'Spam' );
		expect( own ).toHaveAttribute( 'placeholder', '85' );
		fireEvent.change( own, { target: { value: '40' } } );
		expect( screen.getByRole( 'alert' ) ).toHaveTextContent( 'from 60%' );
		fireEvent.change( own, { target: { value: '92' } } );
		expect( screen.queryByRole( 'alert' ) ).toBeNull();
	} );

	it( 'opens on the categories that already have one', () => {
		render(
			<Harness
				source={ {
					...COMMENTS,
					settings: {
						...settings,
						category_thresholds: { spam: 0.9 },
					},
				} }
			/>
		);
		expect(
			screen.getByTestId( 'sortcapy-category-thresholds' )
		).toHaveAttribute( 'open' );
		expect( screen.getByLabelText( 'Spam' ) ).toHaveValue( 90 );
	} );
} );

describe( 'handlePosition', () => {
	it( 'follows the handles, kept inside the track', () => {
		expect( handlePosition( 0 ) ).toBe( 'calc(0% + 12px)' );
		expect( handlePosition( 50 ) ).toBe( 'calc(50% + 0px)' );
		expect( handlePosition( 100 ) ).toBe( 'calc(100% + -12px)' );
	} );
} );
