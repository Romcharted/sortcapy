import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';

import type { ConnectorInfo, Settings } from '@/api/settings';
import { costOrBilledBy } from '@/lib/billing';
import {
	ConnectorDetails,
	ConnectorMissing,
	offersConnector,
} from '@/screens/settings/ConnectorDetails';
import { provider, savedKey, settings as baseSettings } from '@/test/settings';

vi.mock( '@wordpress/api-fetch', () => ( { default: vi.fn() } ) );

function settings(
	connector: Partial< ConnectorInfo > = {},
	hasKey = false
): Settings {
	const base = baseSettings(
		hasKey ? [ provider( 'openrouter', { key: savedKey } ) ] : []
	);
	return {
		...base,
		connector: {
			...base.connector,
			supported: true,
			available: true,
			providers: [ 'OpenAI' ],
			...connector,
		},
	};
}

describe( 'ConnectorDetails', () => {
	it( 'says what changes with the connector', () => {
		render(
			<ConnectorDetails
				settings={ settings() }
				actsAlone={ false }
				onChange={ vi.fn() }
			/>
		);

		const card = within( screen.getByTestId( 'sortcapy-connector' ) );
		expect(
			card.getByText(
				'Billed by OpenAI on your account. SortCapy counts the tokens but cannot show a price.'
			)
		).toBeInTheDocument();
		expect(
			card.getByText( /Each item SortCapy sorts goes to OpenAI/ )
		).toBeInTheDocument();
		expect(
			card.getByText( /stay suggestions for the review queue/ )
		).toBeInTheDocument();
	} );

	it( 'keeps suggestions only until the owner lets it act alone', async () => {
		const onChange = vi.fn();
		render(
			<ConnectorDetails
				settings={ settings( { in_use: true } ) }
				actsAlone={ false }
				onChange={ onChange }
			/>
		);

		const box = screen.getByRole( 'checkbox', {
			name: 'Let the connector act on its own',
		} );
		expect( box ).not.toBeChecked();
		await userEvent.click( box );
		expect( onChange ).toHaveBeenCalledWith( true );
	} );

	it( 'is not offered once a SortCapy key exists, nor before WordPress 7', () => {
		expect( offersConnector( settings() ) ).toBe( true );
		expect( offersConnector( settings( {}, true ) ) ).toBe( false );
		expect( offersConnector( settings( { supported: false } ) ) ).toBe(
			false
		);
		// In use, it stays a choice, to be left.
		expect( offersConnector( settings( { in_use: true }, true ) ) ).toBe(
			true
		);
	} );

	it( 'points to Settings > Connectors when none can generate text', () => {
		render( <ConnectorMissing url="/wp-admin/options-connectors.php" /> );

		expect(
			screen.getByRole( 'link', { name: /Open Settings > Connectors/ } )
		).toHaveAttribute( 'href', '/wp-admin/options-connectors.php' );
	} );
} );

describe( 'costOrBilledBy', () => {
	it( 'names who bills what SortCapy could not price', () => {
		expect( costOrBilledBy( 0, 'OpenAI' ) ).toBe( 'Billed by OpenAI' );
		expect( costOrBilledBy( 0, '' ) ).toBe( '$0.00' );
		expect( costOrBilledBy( 4200000, 'OpenAI' ) ).not.toContain( 'Billed' );
	} );
} );
