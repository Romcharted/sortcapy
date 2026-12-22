/**
 * External dependencies
 */
import { describe, expect, it } from 'vitest';

/**
 * Internal dependencies
 */
import type { SourceInfo, SourceValues } from '@/api/sources';
import {
	countChanges,
	draftFrom,
	firstProblem,
	newCategory,
	updateFrom,
} from './draft';
import { slugify } from './slugify';

const settings: SourceValues = {
	auto_threshold: 0.855,
	review_floor: 0.6,
	categories: [
		{ id: 'spam', label: 'Spam', description: 'Ads.', action: 'spam' },
		{ id: 'ham', label: 'Genuine', description: 'Real.', action: 'hold' },
	],
	options: { text_max: 4000 },
	category_thresholds: { spam: 0.9 },
	flags: [],
};

const SOURCE: SourceInfo = {
	id: 'comments',
	label: 'Comments',
	description: '',
	available: true,
	missing: [],
	enabled: true,
	settings,
	defaults: settings,
	outcomes: [ { id: 'spam', label: 'Spam' } ],
	fields: [],
	category_fields: [],
	categories_editable: true,
};

describe( 'countChanges', () => {
	it( 'counts each setting once, and forgets what is put back', () => {
		const saved = draftFrom( settings );
		expect( countChanges( saved, draftFrom( settings ) ) ).toBe( 0 );

		const [ spam, ham ] = saved.categories;
		const draft = {
			...saved,
			auto: 95,
			floor: 70,
			own: { spam: '' },
			options: { text_max: 500 },
			categories: [
				{ ...spam!, label: 'Junk', action: 'hold' },
				newCategory( saved.categories, SOURCE.outcomes ),
			],
		};
		// Sensitivity, own threshold, option, edited, removed, added.
		expect( ham ).toBeDefined();
		expect( countChanges( saved, draft ) ).toBe( 6 );
		expect( countChanges( saved, { ...draft, ...saved } ) ).toBe( 0 );
		// An empty own threshold is the same as none.
		expect(
			countChanges( saved, { ...saved, own: { ...saved.own, ham: '' } } )
		).toBe( 0 );
	} );
} );

describe( 'updateFrom', () => {
	it( 'leaves a threshold the screen rounds as it was saved', () => {
		const draft = draftFrom( settings );
		expect( draft.auto ).toBe( 86 );
		expect( updateFrom( SOURCE, draft ).auto_threshold ).toBe( 0.855 );
		expect(
			updateFrom( SOURCE, { ...draft, auto: 90 } ).auto_threshold
		).toBe( 0.9 );
	} );

	it( 'clears an own threshold left empty', () => {
		expect(
			updateFrom( SOURCE, { ...draftFrom( settings ), own: {} } )
				.category_thresholds
		).toEqual( { spam: null, ham: null } );
	} );

	it( 'does not send what the integration does not have', () => {
		const update = updateFrom(
			{ ...SOURCE, categories_editable: false },
			draftFrom( settings )
		);
		expect( Object.keys( update ).sort() ).toEqual( [
			'auto_threshold',
			'category_thresholds',
			'review_floor',
		] );
	} );
} );

describe( 'firstProblem', () => {
	it( 'names the tab to open', () => {
		const draft = draftFrom( settings );
		expect( firstProblem( SOURCE, draft ) ).toBeNull();
		const [ spam, ham ] = draft.categories;
		expect(
			firstProblem( SOURCE, {
				...draft,
				categories: [ spam!, { ...ham!, id: 'spam' } ],
			} )?.tab
		).toBe( 'categories' );
		expect(
			firstProblem( SOURCE, { ...draft, own: { spam: '10' } } )?.tab
		).toBe( 'sensitivity' );
	} );

	it( 'stops a number out of its range, or left empty', () => {
		const source: SourceInfo = {
			...SOURCE,
			fields: [
				{
					id: 'text_max',
					type: 'number',
					label: 'Maximum text length',
					description: '',
					default: 4000,
					choices: [],
					depends_on: null,
					min: 200,
					max: 58000,
				},
			],
		};
		const draft = draftFrom( settings );
		const check = ( value: number | string ) =>
			firstProblem( source, { ...draft, options: { text_max: value } } );
		expect( check( 4000 ) ).toBeNull();
		expect( check( 50 ) ).toEqual( {
			tab: 'advanced',
			message: '"Maximum text length" goes from 200 to 58,000.',
		} );
		expect( check( '' )?.tab ).toBe( 'advanced' );
		expect( check( 60000 )?.tab ).toBe( 'advanced' );
	} );
} );

describe( 'slugify', () => {
	it( 'makes the identifiers the server accepts', () => {
		expect( slugify( 'Publicité déguisée !' ) ).toBe(
			'publicite_deguisee'
		);
		expect( slugify( 'x'.repeat( 40 ) ) ).toHaveLength( 32 );
		expect( slugify( '漢字' ) ).toBe( '' );
	} );
} );
