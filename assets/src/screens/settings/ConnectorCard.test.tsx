import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import apiFetch from '@wordpress/api-fetch';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import type { ConnectorInfo, ProviderInfo, Settings } from '@/api/settings';
import { costOrBilledBy } from '@/lib/billing';
import { ConnectorCard } from '@/screens/settings/ConnectorCard';
import { shadowInfo } from '@/test/shadow';

vi.mock( '@wordpress/api-fetch', () => ( { default: vi.fn() } ) );

const mockedApiFetch = vi.mocked( apiFetch );

function openrouter( hasKey = false ): ProviderInfo {
	return {
		id: 'openrouter',
		label: 'OpenRouter',
		models: [],
		default_model: 'typesafe/jev-1.14',
		model: 'typesafe/jev-1.14',
		key_url: '',
		privacy_url: '',
		key: {
			has_key: hasKey,
			source: hasKey ? 'database' : 'none',
			constant_name: 'SORTCAPY_OPENROUTER_API_KEY',
			constant_defined: false,
			fingerprint: null,
			status: hasKey ? 'ok' : 'missing',
			updated_at: null,
		},
		account: {
			required: false,
			account_id: null,
			source: 'none',
			constant_name: null,
			constant_defined: false,
		},
	};
}

function settings(
	connector: Partial< ConnectorInfo > = {},
	hasKey = false
): Settings {
	return {
		provider: connector.in_use ? 'wp_ai_client' : 'openrouter',
		model: 'typesafe/jev-1.14',
		privacy: {
			openrouter_zdr: true,
			openrouter_deny_data_collection: true,
			vercel_disallow_prompt_training: true,
			vercel_zero_data_retention: false,
			cloudflare_skip_payload_logs: true,
		},
		price: 0.042,
		text_limit: 30000,
		key: openrouter( hasKey ).key,
		providers: [ openrouter( hasKey ) ],
		retention: { raw_days: 30, decision_days: 365, feedback_days: 730 },
		demo: false,
		demo_available: ! hasKey,
		follows_network: false,
		erase_on_uninstall: true,
		breaker: {
			open: false,
			until: null,
			reason: null,
			provider: null,
			key_refused: false,
		},
		shadow: shadowInfo(),
		connector: {
			supported: true,
			available: true,
			in_use: false,
			providers: [ 'OpenAI' ],
			acts_alone: false,
			settings_url: '/wp-admin/options-connectors.php',
			...connector,
		},
	};
}

describe( 'ConnectorCard', () => {
	beforeEach( () => {
		mockedApiFetch.mockReset();
	} );

	it( 'offers the connector without a key, and says what changes', () => {
		render( <ConnectorCard settings={ settings() } onSaved={ vi.fn() } /> );

		const card = screen.getByTestId( 'sortcapy-connector' );
		expect(
			within( card ).getByText(
				'Billed by OpenAI on your account. SortCapy counts the tokens but cannot show a price.'
			)
		).toBeInTheDocument();
		expect(
			within( card ).getByText(
				/Each item SortCapy sorts goes to OpenAI/
			)
		).toBeInTheDocument();
		expect(
			within( card ).getByText( /stay suggestions for the review queue/ )
		).toBeInTheDocument();
		expect(
			within( card ).queryByRole( 'checkbox' )
		).not.toBeInTheDocument();
	} );

	it( 'turns the connector on with a click only', async () => {
		const onSaved = vi.fn();
		mockedApiFetch.mockResolvedValue( settings( { in_use: true } ) );
		render( <ConnectorCard settings={ settings() } onSaved={ onSaved } /> );

		await userEvent.click(
			screen.getByRole( 'button', {
				name: 'Use the WordPress AI connector',
			} )
		);

		expect( mockedApiFetch ).toHaveBeenCalledWith( {
			path: '/sortcapy/v1/settings',
			method: 'POST',
			data: { provider: 'wp_ai_client' },
		} );
		expect( onSaved ).toHaveBeenCalled();
	} );

	it( 'keeps suggestions only until the owner lets it act alone', async () => {
		mockedApiFetch.mockResolvedValue(
			settings( { in_use: true, acts_alone: true } )
		);
		render(
			<ConnectorCard
				settings={ settings( { in_use: true } ) }
				onSaved={ vi.fn() }
			/>
		);

		const box = screen.getByRole( 'checkbox', {
			name: 'Let the connector act on its own',
		} );
		expect( box ).not.toBeChecked();
		await userEvent.click( box );

		expect( mockedApiFetch ).toHaveBeenCalledWith( {
			path: '/sortcapy/v1/settings',
			method: 'POST',
			data: { connector_acts_alone: true },
		} );
	} );

	it( 'goes back to a provider with a key when stopped', async () => {
		mockedApiFetch.mockResolvedValue( settings() );
		render(
			<ConnectorCard
				settings={ settings( { in_use: true } ) }
				onSaved={ vi.fn() }
			/>
		);

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Stop using the connector' } )
		);

		expect( mockedApiFetch ).toHaveBeenCalledWith( {
			path: '/sortcapy/v1/settings',
			method: 'POST',
			data: { provider: 'openrouter' },
		} );
	} );

	it( 'is not offered once a SortCapy key exists, nor before WordPress 7', () => {
		const { container, rerender } = render(
			<ConnectorCard
				settings={ settings( {}, true ) }
				onSaved={ vi.fn() }
			/>
		);
		expect( container ).toBeEmptyDOMElement();

		rerender(
			<ConnectorCard
				settings={ settings( { supported: false } ) }
				onSaved={ vi.fn() }
			/>
		);
		expect( container ).toBeEmptyDOMElement();
	} );

	it( 'points to Settings > Connectors when none can generate text', () => {
		render(
			<ConnectorCard
				settings={ settings( { available: false, providers: [] } ) }
				onSaved={ vi.fn() }
			/>
		);

		expect(
			screen.getByRole( 'link', { name: /Open Settings > Connectors/ } )
		).toHaveAttribute( 'href', '/wp-admin/options-connectors.php' );
		expect(
			screen.queryByRole( 'button', {
				name: 'Use the WordPress AI connector',
			} )
		).not.toBeInTheDocument();
	} );
} );

describe( 'costOrBilledBy', () => {
	it( 'names who bills what SortCapy could not price', () => {
		expect( costOrBilledBy( 0, 'OpenAI' ) ).toBe( 'Billed by OpenAI' );
		expect( costOrBilledBy( 0, '' ) ).toBe( '$0.00' );
		expect( costOrBilledBy( 4200000, 'OpenAI' ) ).not.toContain( 'Billed' );
	} );
} );
