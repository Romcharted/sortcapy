import { describe, expect, it } from 'vitest';

import type { ModelInfo } from '@/api/settings';
import {
	connectionChanges,
	connectionForm,
	connectionUpdate,
	parsePrice,
	priceKey,
	withModel,
} from '@/screens/settings/connectionForm';
import { shortList } from '@/screens/settings/ModelChoice';
import { gemini, provider, settings } from '@/test/settings';

const GEMINI = 'google/gemini-decision-1';

describe( 'connectionForm', () => {
	it( 'counts what a save would change, and nothing else', () => {
		const saved = settings();
		const form = connectionForm( saved );
		expect( connectionChanges( form, saved ) ).toBe( 0 );
		// The price of a model that is not chosen is not sent.
		form.prices[ priceKey( 'openrouter', GEMINI ) ] = '0.5';
		expect( connectionChanges( form, saved ) ).toBe( 0 );
		// Another provider looked at, then left.
		form.models.vercel = 'other';
		expect( connectionChanges( form, saved ) ).toBe( 0 );
		expect(
			connectionChanges( { ...form, provider: 'typesafe' }, saved )
		).toBe( 1 );
		expect(
			connectionChanges( { ...form, apiKey: ' fake ' }, saved )
		).toBe( 1 );
	} );

	it( 'turns zero data retention off with a model served without it', () => {
		const saved = settings();
		const form = withModel(
			connectionForm( saved ),
			saved.providers[ 0 ]!,
			GEMINI
		);
		expect( form.privacy.openrouter_zdr ).toBe( false );
		expect( connectionUpdate( form, saved ) ).toMatchObject( {
			model: GEMINI,
			privacy: { openrouter_zdr: false },
		} );
	} );

	it( 'sends nothing of a provider with the connector', () => {
		const saved = settings();
		expect(
			connectionUpdate(
				{
					...connectionForm( saved ),
					provider: 'wp_ai_client',
					apiKey: 'fake',
				},
				saved
			)
		).toEqual( { provider: 'wp_ai_client', connector_acts_alone: false } );
	} );

	it( 'reads a price', () => {
		expect( parsePrice( '0,05' ) ).toBe( 0.05 );
		expect( parsePrice( '0' ) ).toBe( 0 );
		expect( parsePrice( '' ) ).toBeNull();
		expect( parsePrice( '101' ) ).toBeNull();
	} );
} );

describe( 'shortList', () => {
	const ids = ( models: ModelInfo[] ) => models.map( ( item ) => item.id );

	it( 'keeps the recommended, saved and selected models', () => {
		const openrouter = provider( 'openrouter' );
		expect( ids( shortList( openrouter, openrouter.model ) ) ).toEqual( [
			'typesafe/jev-1.14',
		] );
		expect( ids( shortList( openrouter, 'typesafe/jev-1.13' ) ) ).toEqual( [
			'typesafe/jev-1.14',
			'typesafe/jev-1.13',
		] );
	} );

	it( 'adds a model that reads images when none of them does', () => {
		const openrouter = provider( 'openrouter' );
		const reader = {
			...gemini( GEMINI, [ 'text', 'image' ] ),
			images: { sent: true },
		} as ModelInfo;
		openrouter.models = [ ...openrouter.models.slice( 0, 2 ), reader ];
		expect( ids( shortList( openrouter, openrouter.model ) ) ).toEqual( [
			'typesafe/jev-1.14',
			GEMINI,
		] );
	} );
} );
