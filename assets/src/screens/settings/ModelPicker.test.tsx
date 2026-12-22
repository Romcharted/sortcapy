import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';

import type { ModelInfo, ProviderInfo } from '@/api/settings';
import { ModelPicker } from './ModelPicker';

function model(
	id: string,
	label: string,
	overrides: Partial< ModelInfo > = {}
): ModelInfo {
	return {
		id,
		label,
		family: 'jev',
		context_tokens: 32000,
		list_price: 0.042,
		output_price: 0,
		price: 0.042,
		text_limit: 30000,
		inputs: [ 'text', 'image' ],
		zero_data_retention: true,
		...overrides,
	};
}

function provider( id: ProviderInfo[ 'id' ] = 'openrouter' ): ProviderInfo {
	return {
		id,
		label: id === 'openrouter' ? 'OpenRouter' : 'TypeSafe',
		models: [
			model( 'typesafe/jev-1.14', 'Jev 1.14' ),
			model( 'typesafe/jev-1.13', 'Jev 1.13' ),
			model( 'google/gemini-decision-1', 'Gemini Decision 1', {
				family: 'gemini_decision',
				context_tokens: 262144,
				list_price: 0.1,
				price: 0.1,
				text_limit: 200000,
				inputs: [ 'text', 'image', 'audio', 'video', 'pdf' ],
				zero_data_retention: false,
			} ),
		],
		default_model: 'typesafe/jev-1.14',
		model: 'typesafe/jev-1.14',
		key_url: 'https://openrouter.ai/settings/keys',
		privacy_url:
			'https://openrouter.ai/docs/guides/privacy/data-collection',
		key: {
			has_key: false,
			source: 'none',
			constant_name: 'SORTCAPY_OPENROUTER_API_KEY',
			constant_defined: false,
			fingerprint: null,
			status: 'missing',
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

describe( 'ModelPicker', () => {
	it( 'moves the choice with the arrow keys, as a radio group', async () => {
		const user = userEvent.setup();
		const onChange = vi.fn();
		render(
			<ModelPicker
				provider={ provider() }
				value="typesafe/jev-1.14"
				onChange={ onChange }
			/>
		);

		await user.click( screen.getByRole( 'radio', { name: /^Jev 1\.14/ } ) );
		// Held down, as a person presses it: Radix checks the radio that
		// receives the focus while an arrow key is down.
		await user.keyboard( '{ArrowDown>}' );
		await waitFor( () =>
			expect( onChange ).toHaveBeenLastCalledWith( 'typesafe/jev-1.13' )
		);
		await user.keyboard( '{/ArrowDown}' );
	} );

	it( 'says which versions the default thresholds were tuned on', () => {
		const versions = provider();
		versions.models = [
			model( 'typesafe/jev-1.16', 'Jev 1.16' ),
			model( 'typesafe/jev-1.14', 'Jev 1.14' ),
			model( 'google/gemini-decision-2', 'Gemini Decision 2', {
				family: 'gemini_decision',
			} ),
			model( 'google/gemini-decision-1', 'Gemini Decision 1', {
				family: 'gemini_decision',
			} ),
		];
		const picker = ( value: string ) => (
			<ModelPicker
				provider={ versions }
				value={ value }
				onChange={ vi.fn() }
			/>
		);

		const { rerender } = render( picker( 'typesafe/jev-1.16' ) );
		expect(
			screen.getByText( /thresholds were tuned on Jev 1\.14/ )
		).toBeInTheDocument();

		rerender( picker( 'typesafe/jev-1.14' ) );
		expect(
			screen.queryByText( /thresholds were tuned/ )
		).not.toBeInTheDocument();

		// Only Gemini Decision 1 keeps its probabilities within bounds.
		rerender( picker( 'google/gemini-decision-1' ) );
		expect(
			screen.getByText( /between 0\.01 and 0\.99/ )
		).toBeInTheDocument();
		rerender( picker( 'google/gemini-decision-2' ) );
		expect(
			screen.queryByText( /between 0\.01 and 0\.99/ )
		).not.toBeInTheDocument();
		expect(
			screen.getByText( /from Gemini Decision 1 too/ )
		).toBeInTheDocument();
	} );

	it( 'flags a model outside the zero data retention routing on gateways only', () => {
		const { rerender } = render(
			<ModelPicker
				provider={ provider() }
				value="typesafe/jev-1.14"
				onChange={ vi.fn() }
			/>
		);
		const table = screen.getByRole( 'table', {
			name: 'Models available on OpenRouter',
		} );
		expect(
			within( table ).getAllByText(
				'Not served with zero data retention.'
			)
		).toHaveLength( 1 );

		rerender(
			<ModelPicker
				provider={ provider( 'typesafe' ) }
				value="typesafe/jev-1.14"
				onChange={ vi.fn() }
			/>
		);
		expect(
			screen.queryByText( 'Not served with zero data retention.' )
		).toBeNull();
	} );

	it( 'sorts the models by input price, highest first', async () => {
		const user = userEvent.setup();
		render(
			<ModelPicker
				provider={ provider() }
				value="typesafe/jev-1.14"
				onChange={ vi.fn() }
			/>
		);

		// Numbers sort from the highest first (TanStack Table's default).
		await user.click(
			screen.getByRole( 'button', { name: /Input, per 1M tokens/ } )
		);
		const rows = screen.getAllByRole( 'row' ).slice( 1 );
		expect( within( rows[ 0 ]! ).getByText( '$0.10' ) ).toBeInTheDocument();
	} );
} );
