/**
 * External dependencies
 */
import { useState } from 'react';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it } from 'vitest';

/**
 * Internal dependencies
 */
import type { SourceInfo, SourceValues } from '@/api/sources';
import { PortalContainer } from '@/components/PortalContainer';
import { draftFrom } from './draft';
import { LabelsTab } from './LabelsTab';

const settings: SourceValues = {
	auto_threshold: 0.85,
	review_floor: 0.6,
	categories: [],
	options: {},
	flags: [],
};

const ORDERS: SourceInfo = {
	id: 'orders',
	label: 'Orders',
	description: '',
	available: true,
	missing: [],
	enabled: true,
	settings,
	defaults: settings,
	outcomes: [],
	fields: [],
	category_fields: [],
	categories_editable: true,
	max_flags: 10,
	flag_actions: [
		{ id: 'note', label: 'Add a private note' },
		{ id: 'email', label: 'Send an e-mail' },
	],
	flag_fields: [
		{
			id: 'notify_to',
			type: 'email',
			label: 'Send to',
			description: 'Addresses of this label.',
			default: '',
			choices: [],
			depends_on: null,
			min: null,
			max: null,
		},
	],
	flag_examples: [
		{ label: 'Gift', description: 'The customer says it is a gift.' },
		{ label: 'Urgent', description: 'The customer asks to be fast.' },
	],
};

function Harness( { source = ORDERS }: { source?: SourceInfo } ) {
	const [ draft, setDraft ] = useState( () => draftFrom( source.settings ) );
	return (
		<PortalContainer>
			<LabelsTab
				source={ source }
				draft={ draft }
				onChange={ ( changes ) =>
					setDraft( ( before ) => ( { ...before, ...changes } ) )
				}
			/>
		</PortalContainer>
	);
}

describe( 'LabelsTab', () => {
	it( 'adds an example in one click, with its sentence and a note', async () => {
		const user = userEvent.setup();
		render( <Harness /> );
		expect( screen.getByText( 'No label' ) ).toBeInTheDocument();
		await user.click( screen.getByRole( 'button', { name: 'Gift' } ) );

		const panel = await screen.findByTestId( 'sortcapy-label-panel' );
		expect( within( panel ).getByLabelText( 'Name' ) ).toHaveValue(
			'Gift'
		);
		expect(
			within( panel ).getByLabelText( 'Sentence the model reads' )
		).toHaveValue( 'The customer says it is a gift.' );
		expect( panel ).toHaveTextContent( 'Identifier: gift' );
		expect(
			within( panel ).getByLabelText( 'Set from this confidence (%)' )
		).toHaveValue( 85 );
		expect(
			within( panel ).getByRole( 'checkbox', {
				name: 'Add a private note',
			} )
		).toBeChecked();

		await user.click(
			within( panel ).getByRole( 'button', { name: 'Done' } )
		);
		expect(
			await screen.findByRole( 'button', { name: 'Edit Gift' } )
		).toBeInTheDocument();
		// The same example is not offered twice.
		expect( screen.queryByRole( 'button', { name: 'Gift' } ) ).toBeNull();
		expect(
			screen.getByTestId( 'sortcapy-labels-cost' )
		).toHaveTextContent( '1 label of 10.' );
	} );

	it( 'starts without any action when no note is offered', async () => {
		const user = userEvent.setup();
		render(
			<Harness
				source={ {
					...ORDERS,
					flag_actions: [ { id: 'email', label: 'Send an e-mail' } ],
				} }
			/>
		);
		await user.click( screen.getByRole( 'button', { name: 'Urgent' } ) );
		const box = await screen.findByRole( 'checkbox', {
			name: 'Send an e-mail',
		} );
		expect( box ).not.toBeChecked();

		// The address only shows with its action.
		expect( screen.queryByLabelText( 'Send to' ) ).toBeNull();
		await user.click( box );
		expect( screen.getByLabelText( 'Send to' ) ).toBeInTheDocument();
	} );

	it( 'says what a label misses, and removes it', async () => {
		const user = userEvent.setup();
		render( <Harness /> );
		await user.click( screen.getByRole( 'button', { name: 'Gift' } ) );
		const threshold = await screen.findByLabelText(
			'Set from this confidence (%)'
		);
		await user.clear( threshold );
		await user.type( threshold, '30' );
		expect(
			screen.getByTestId( 'sortcapy-label-panel' )
		).toHaveTextContent( 'Its threshold goes from 50 to 99.' );

		await user.click( screen.getByRole( 'button', { name: 'Remove' } ) );
		expect( await screen.findByText( 'No label' ) ).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'Another label' } )
		).toHaveFocus();
	} );

	it( 'stops at the most labels', () => {
		const flag = {
			id: 'a',
			label: 'A',
			description: 'A.',
			threshold: 0.85,
			actions: [],
			options: {},
		};
		render(
			<Harness
				source={ {
					...ORDERS,
					max_flags: 2,
					settings: {
						...settings,
						flags: [ flag, { ...flag, id: 'b', label: 'B' } ],
					},
				} }
			/>
		);
		expect(
			screen.getByRole( 'button', { name: 'Another label' } )
		).toBeDisabled();
		expect( screen.getByRole( 'button', { name: 'Gift' } ) ).toBeDisabled();
	} );
} );
