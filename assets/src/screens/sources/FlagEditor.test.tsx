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
import type { SourceField } from '@/api/sources';
import { FlagEditor, newFlag, type DraftFlag } from './FlagEditor';

const ACTIONS = [
	{ id: 'note', label: 'Add a private note' },
	{ id: 'email', label: 'Send an e-mail' },
	{ id: 'webhook', label: 'Call the webhook' },
	{ id: 'hold', label: 'Put the order on hold' },
];

const FIELDS: SourceField[] = [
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
];

const EXAMPLES = [
	{
		label: 'Gift',
		description: 'The customer says the order is a gift.',
	},
	{
		label: 'Urgent',
		description: 'The customer asks for fast delivery.',
	},
];

function Harness( {
	initial = [],
	max = 10,
	actions = ACTIONS,
}: {
	initial?: DraftFlag[];
	max?: number;
	actions?: typeof ACTIONS;
} ) {
	const [ flags, setFlags ] = useState< DraftFlag[] >( initial );
	return (
		<FlagEditor
			flags={ flags }
			actions={ actions }
			fields={ FIELDS }
			examples={ EXAMPLES }
			max={ max }
			onChange={ setFlags }
		/>
	);
}

describe( 'FlagEditor', () => {
	it( 'adds an example in one click, with its sentence and a note', async () => {
		render( <Harness /> );

		await userEvent.click( screen.getByRole( 'button', { name: 'Gift' } ) );

		const flag = screen.getByTestId( 'sortcapy-flag' );
		expect( within( flag ).getByLabelText( 'Name' ) ).toHaveValue( 'Gift' );
		expect(
			within( flag ).getByLabelText( 'Sentence the model reads' )
		).toHaveValue( 'The customer says the order is a gift.' );
		expect( within( flag ).getByText( 'Identifier: gift' ) ).toBeVisible();
		expect( within( flag ).getByLabelText( 'Threshold (%)' ) ).toHaveValue(
			85
		);
		expect(
			within( flag ).getByRole( 'checkbox', {
				name: 'Add a private note',
			} )
		).toBeChecked();
		// The same example is not offered twice.
		expect( screen.getByRole( 'button', { name: 'Gift' } ) ).toBeDisabled();
		expect( screen.getByTestId( 'sortcapy-flags-cost' ) ).toHaveTextContent(
			'1 label of 10. Each label is one more yes/no question for every item checked'
		);
	} );

	it( 'starts a form label without any action, as forms take no note', async () => {
		render(
			<Harness
				actions={ [
					{
						id: 'email',
						label: 'Also send the notification to its addresses',
					},
					{ id: 'webhook', label: 'Call the webhook' },
				] }
			/>
		);

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Urgent' } )
		);

		const flag = screen.getByTestId( 'sortcapy-flag' );
		for ( const box of within( flag ).getAllByRole( 'checkbox' ) ) {
			expect( box ).not.toBeChecked();
		}
	} );

	it( 'shows the address field once the e-mail action is checked', async () => {
		render( <Harness /> );
		await userEvent.click(
			screen.getByRole( 'button', { name: 'Urgent' } )
		);
		expect( screen.queryByLabelText( 'Send to' ) ).not.toBeInTheDocument();

		await userEvent.click(
			screen.getByRole( 'checkbox', { name: 'Send an e-mail' } )
		);

		expect( screen.getByLabelText( 'Send to' ) ).toBeVisible();
	} );

	it( 'stops at the most labels', () => {
		const flags: DraftFlag[] = [];
		for ( let i = 0; i < 2; i++ ) {
			flags.push( {
				...newFlag( flags ),
				key: `k${ i }`,
				id: `l${ i }`,
			} );
		}
		render( <Harness initial={ flags } max={ 2 } /> );

		expect(
			screen.getByRole( 'button', { name: 'Add a label' } )
		).toBeDisabled();
		expect(
			screen.getByRole( 'button', { name: 'Urgent' } )
		).toBeDisabled();
		expect( screen.getByTestId( 'sortcapy-flags-cost' ) ).toHaveTextContent(
			'2 labels of 2.'
		);
	} );
} );
