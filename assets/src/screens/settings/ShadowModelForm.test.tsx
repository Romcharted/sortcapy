import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import apiFetch from '@wordpress/api-fetch';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import type { ModelInfo, ProviderInfo, Settings } from '@/api/settings';
import {
	parseCap,
	parseRate,
	ShadowModelForm,
	shadowForm,
	shadowSummary,
} from '@/screens/settings/ShadowModelForm';
import { renderInPage } from '@/test/page';
import { shadowInfo } from '@/test/shadow';

vi.mock( '@wordpress/api-fetch', () => ( { default: vi.fn() } ) );

const mockedApiFetch = vi.mocked( apiFetch );

function model(
	id: string,
	label: string,
	price: number,
	zdr = true
): ModelInfo {
	return {
		id,
		label,
		family: id.includes( 'gemini' ) ? 'gemini_decision' : 'jev',
		context_tokens: 32000,
		list_price: price,
		output_price: 0,
		price,
		text_limit: 30000,
		inputs: [ 'text' ],
		zero_data_retention: zdr,
	};
}

function provider(
	id: ProviderInfo[ 'id' ],
	label: string,
	models: ModelInfo[],
	hasKey: boolean
): ProviderInfo {
	return {
		id,
		label,
		models,
		default_model: models[ 0 ]?.id ?? '',
		model: models[ 0 ]?.id ?? '',
		key_url: `https://${ id }.example/keys`,
		privacy_url: '',
		key: {
			has_key: hasKey,
			source: hasKey ? 'database' : 'none',
			constant_name: 'X',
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

function settings( overrides: Partial< Settings > = {} ): Settings {
	return {
		provider: 'openrouter',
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
		key: provider( 'openrouter', 'OpenRouter', [], true ).key,
		providers: [
			provider(
				'openrouter',
				'OpenRouter',
				[
					model( 'typesafe/jev-1.14', 'Jev 1.14', 0.042 ),
					model( 'typesafe/jev-1.13', 'Jev 1.13', 0.042 ),
					model(
						'google/gemini-decision-1',
						'Gemini Decision 1',
						0.1,
						false
					),
				],
				true
			),
			provider(
				'google',
				'Google AI Studio',
				[ model( 'gemini-decision-1', 'Gemini Decision 1', 0.1 ) ],
				false
			),
		],
		retention: { raw_days: 15, decision_days: 90, feedback_days: 0 },
		demo: false,
		demo_available: false,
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
			supported: false,
			available: false,
			in_use: false,
			providers: [],
			acts_alone: false,
			settings_url: '',
		},
		...overrides,
	};
}

/**
 * Renders the form next to an active model.
 *
 * @param saved   Saved settings.
 * @param onSaved Called with the settings returned by a save.
 * @param active  Active model on screen, the saved one by default.
 */
function renderForm(
	saved: Settings,
	onSaved: ( settings: Settings ) => void = vi.fn(),
	active: Partial< Pick< Settings, 'model' | 'privacy' > > = {}
) {
	return renderInPage(
		<ShadowModelForm
			settings={ saved }
			active={ {
				provider: saved.provider,
				model: active.model ?? saved.model,
				privacy: active.privacy ?? saved.privacy,
			} }
			onSaved={ onSaved }
		/>
	);
}

async function choose( label: string, option: RegExp ) {
	await userEvent.click( screen.getByRole( 'combobox', { name: label } ) );
	await userEvent.click( screen.getByRole( 'option', { name: option } ) );
}

const save = () => screen.getByRole( 'button', { name: 'Save' } );

describe( 'ShadowModelForm', () => {
	beforeEach( () => {
		mockedApiFetch.mockReset();
	} );

	it( 'reads the share and the cap', () => {
		expect( parseRate( '10' ) ).toBe( 10 );
		expect( parseRate( '0' ) ).toBeNull();
		expect( parseRate( '12.5' ) ).toBeNull();
		expect( parseCap( '2,5' ) ).toBe( 2.5 );
		expect( parseCap( '0' ) ).toBeNull();
		expect( parseCap( '101' ) ).toBeNull();
	} );

	it( 'starts from another model than the active one, off, 10 % and $1', () => {
		const form = shadowForm( settings() );

		expect( form.enabled ).toBe( false );
		expect( form.provider ).toBe( 'openrouter' );
		expect( form.model ).toBe( 'typesafe/jev-1.13' );
		expect( form.rate ).toBe( '10' );
		expect( form.cap ).toBe( '1' );
	} );

	it( 'shows both prices and greys out the active model', async () => {
		renderForm( settings() );

		expect(
			screen.getByTestId( 'sortcapy-shadow-prices' )
		).toHaveTextContent(
			/Active model: Jev 1\.14, \$0\.042 per million input tokens\. Shadow model: Jev 1\.13, \$0\.042/
		);
		await userEvent.click(
			screen.getByRole( 'combobox', { name: 'Model to compare' } )
		);
		expect(
			screen.getByRole( 'option', {
				name: /Jev 1\.14 \(the active model\)/,
			} )
		).toHaveAttribute( 'aria-disabled', 'true' );
	} );

	it( 'refuses Gemini at OpenRouter while zero data retention is on, without turning it off', async () => {
		renderForm( settings() );

		await userEvent.click(
			screen.getByRole( 'switch', {
				name: 'Compare with a shadow model',
			} )
		);
		await choose( 'Model to compare', /Gemini Decision 1/ );

		expect( screen.getByTestId( 'sortcapy-shadow-zdr' ) ).toHaveTextContent(
			'it also applies to the active model'
		);
		expect( save() ).toBeDisabled();
		expect( screen.getByTestId( 'sortcapy-save-bar' ) ).toHaveTextContent(
			'Shadow model: this model does not fit your privacy options.'
		);
	} );

	it( 'follows the active model and the options on screen, saved before it', async () => {
		renderForm( settings(), vi.fn(), {
			model: 'typesafe/jev-1.13',
			privacy: { ...settings().privacy, openrouter_zdr: false },
		} );

		await userEvent.click(
			screen.getByRole( 'switch', {
				name: 'Compare with a shadow model',
			} )
		);
		// Jev 1.13 is about to become the active model.
		expect( save() ).toBeDisabled();
		await choose( 'Model to compare', /Gemini Decision 1/ );
		expect(
			screen.queryByTestId( 'sortcapy-shadow-zdr' )
		).not.toBeInTheDocument();
		expect( save() ).toBeEnabled();
	} );

	it( 'saves a shadow model at another provider with its own key', async () => {
		const onSaved = vi.fn();
		mockedApiFetch.mockResolvedValue( settings() );
		renderForm( settings(), onSaved );

		await userEvent.click(
			screen.getByRole( 'switch', {
				name: 'Compare with a shadow model',
			} )
		);
		await choose( 'Provider of the shadow model', /Google AI Studio/ );
		await userEvent.type(
			screen.getByLabelText( 'API key for Google AI Studio' ),
			'fake-google-key'
		);
		const rate = screen.getByLabelText( 'Share of the traffic (%)' );
		await userEvent.clear( rate );
		await userEvent.type( rate, '25' );
		await userEvent.click( save() );

		expect( mockedApiFetch ).toHaveBeenCalledWith( {
			path: '/sortcapy/v1/settings',
			method: 'POST',
			data: {
				shadow: {
					enabled: true,
					provider: 'google',
					model: 'gemini-decision-1',
					sample_rate: 25,
					monthly_cap: 1,
				},
				api_key: 'fake-google-key',
				key_provider: 'google',
			},
		} );
		await waitFor( () => expect( onSaved ).toHaveBeenCalled() );
	} );

	it( 'says when the cap is reached, and what was spent', () => {
		const shadow = shadowInfo( {
			enabled: true,
			provider: 'google',
			model: 'gemini-decision-1',
			provider_label: 'Google AI Studio',
			state: 'cap_reached',
			spent_nanos: 1_000_000_000,
		} );
		renderForm( settings( { shadow } ) );

		expect(
			screen.getByTestId( 'sortcapy-shadow-state' )
		).toHaveTextContent( 'Monthly cap reached' );
		expect(
			screen.getByTestId( 'sortcapy-shadow-spend' )
		).toHaveTextContent( 'Spent this month: $1.00 of $1.00.' );
	} );

	it( 'sums itself up for the closed row', () => {
		expect( shadowSummary( shadowInfo() ) ).toBe( 'Off' );
		expect(
			shadowSummary(
				shadowInfo( {
					enabled: true,
					state: 'active',
					model_label: 'Jev 1.13',
					sample_rate: 10,
				} )
			)
		).toBe( 'Jev 1.13, 10% of the traffic' );
	} );
} );
