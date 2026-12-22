import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import apiFetch from '@wordpress/api-fetch';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import { App } from '@/App';
import { exportUrl, thresholdUpdate } from '@/api/quality';
import {
	demoCalibration,
	demoModelVersions,
	demoPreview,
} from '@/api/demo/qualityFixtures';
import {
	nothingSuggested,
	suggestionReason,
	thresholdRows,
} from '@/screens/quality/CalibrationCard';

vi.mock( '@wordpress/api-fetch', () => ( { default: vi.fn() } ) );

const mockedApiFetch = vi.mocked( apiFetch );

type Options = { path?: string; method?: string; data?: unknown };

function routes( overrides: Record< string, unknown > = {} ) {
	mockedApiFetch.mockImplementation( ( async ( options: Options ) => {
		const path = options.path ?? '';
		for ( const [ prefix, value ] of Object.entries( overrides ) ) {
			if ( path.startsWith( prefix ) ) {
				return value;
			}
		}
		if ( path.startsWith( '/sortcapy/v1/calibration/' ) ) {
			return demoPreview( 'comments', 90 );
		}
		if ( path.startsWith( '/sortcapy/v1/calibration' ) ) {
			return demoCalibration( 'comments', 90 );
		}
		if ( path.startsWith( '/sortcapy/v1/model-versions' ) ) {
			return demoModelVersions( 'comments', 90 );
		}
		if ( path.startsWith( '/sortcapy/v1/sources/' ) ) {
			return {};
		}
		throw new Error( `Unexpected ${ path }` );
	} ) as unknown as typeof apiFetch );
}

describe( 'Accuracy screen', () => {
	beforeEach( () => {
		mockedApiFetch.mockReset();
	} );

	it( 'shows the calibration, the suggestion and why', async () => {
		routes();
		render( <App screen="quality" exportUrl="admin-post.php?x=1" /> );

		const card = await screen.findByTestId( 'sortcapy-calibration' );
		const spam = within( card ).getByRole( 'row', { name: /^Spam/ } );
		expect( spam ).toHaveTextContent( '70%' );
		expect( spam ).toHaveTextContent(
			'58 of 58 checked answers right at or above it'
		);
		expect(
			within( card ).getByRole( 'row', { name: /^Aggressive/ } )
		).toHaveTextContent( '12 more checked answers needed' );
		expect(
			within( card ).getByRole( 'button', {
				name: 'Apply the suggestion…',
			} )
		).toBeEnabled();
		expect(
			await screen.findByTestId( 'sortcapy-model-change' )
		).toHaveTextContent( 'typesafe/jev-1.13 → typesafe/jev-1.14' );
		expect( screen.getByTestId( 'sortcapy-export' ) ).toBeInTheDocument();
	} );

	it( 'previews, warns of a big drop, then applies every category threshold', async () => {
		routes();
		const user = userEvent.setup();
		render( <App screen="quality" exportUrl="admin-post.php?x=1" /> );

		await user.click(
			await screen.findByRole( 'button', {
				name: 'Apply the suggestion…',
			} )
		);
		const dialog = await screen.findByTestId( 'sortcapy-apply-thresholds' );
		expect(
			await within( dialog ).findByTestId( 'sortcapy-big-drop' )
		).toHaveTextContent(
			'Automatic threshold of “Spam”: from 85% to 70%.'
		);
		expect(
			within( dialog ).getByTestId( 'sortcapy-threshold-preview' )
		).toHaveTextContent( '1 wrong out of 135 checked' );

		await user.click(
			within( dialog ).getByRole( 'button', {
				name: 'Apply these thresholds',
			} )
		);
		await waitFor( () =>
			expect( mockedApiFetch ).toHaveBeenCalledWith(
				expect.objectContaining( {
					path: '/sortcapy/v1/sources/comments',
					method: 'POST',
					data: {
						auto_threshold: 0.8,
						review_floor: 0.55,
						category_thresholds: {
							genuine: null,
							spam: 0.7,
							aggressive: null,
						},
					},
				} )
			)
		);
	} );

	it( 'applies nothing in demo mode and hides the export', async () => {
		routes();
		render( <App screen="quality" demo exportUrl="admin-post.php?x=1" /> );

		expect(
			await screen.findByRole( 'button', {
				name: 'Apply the suggestion…',
			} )
		).toBeDisabled();
		expect(
			screen.getByText( /Demo mode: these are sample figures/ )
		).toBeInTheDocument();
		expect( screen.queryByTestId( 'sortcapy-export' ) ).toBeNull();
	} );

	it( 'reviewers see the figures but cannot apply nor export', async () => {
		routes();
		render(
			<App
				screen="quality"
				canManage={ false }
				exportUrl="admin-post.php?x=1"
			/>
		);
		await screen.findByTestId( 'sortcapy-calibration' );
		expect(
			screen.queryByRole( 'button', { name: 'Apply the suggestion…' } )
		).toBeNull();
		expect( screen.queryByTestId( 'sortcapy-export' ) ).toBeNull();
	} );

	it( 'warns when the provider changed the version', async () => {
		const models = demoModelVersions( 'comments', 90 );
		models.drift = {
			detected: true,
			since: '2026-10-09',
			versions: [
				{
					model: 'typesafe/jev-1.14-20261014',
					first_seen: '2026-10-10',
					last_seen: '2026-11-01',
					decisions: 300,
				},
				{
					model: 'typesafe/jev-1.14-20261101',
					first_seen: '2026-11-02',
					last_seen: '2026-11-07',
					decisions: 80,
				},
			],
		};
		routes( { '/sortcapy/v1/model-versions': models } );
		render( <App screen="quality" /> );
		expect(
			await screen.findByTestId( 'sortcapy-model-drift' )
		).toHaveTextContent( 'typesafe/jev-1.14-20261101' );
	} );
} );

describe( 'Quality helpers', () => {
	const report = demoCalibration( 'comments', 90 ).calibration!;

	it( 'lists the source thresholds, then each category', () => {
		const rows = thresholdRows( report );
		expect( rows.map( ( row ) => row.key ) ).toEqual( [
			'auto',
			'floor',
			'category:genuine',
			'category:spam',
			'category:aggressive',
		] );
		expect( rows[ 1 ]?.review ).toBe( true );
	} );

	it( 'explains each kind of suggestion', () => {
		expect(
			suggestionReason(
				report.suggestion.review_floor,
				report.rules,
				true
			)
		).toContain( 'between it and the automatic threshold' );
		expect(
			suggestionReason(
				{
					threshold: null,
					basis: 40,
					correct: 30,
					precision: 0.75,
					reason: 'not_precise',
					missing: 0,
				},
				report.rules,
				false
			)
		).toBe(
			'Never 95% right on at least 30 checked answers: keep the current threshold.'
		);
		expect( nothingSuggested( report ) ).toBe( false );
		expect(
			nothingSuggested( demoCalibration( 'cf7', 90 ).calibration! )
		).toBe( true );
	} );

	it( 'sends null for the categories that follow the source', () => {
		expect(
			thresholdUpdate( report.proposed, [ 'genuine', 'spam' ] )
		).toEqual( {
			auto_threshold: 0.8,
			review_floor: 0.55,
			category_thresholds: { genuine: null, spam: 0.7 },
		} );
	} );

	it( 'builds the download link with only the filters given', () => {
		const url = new URL(
			exportUrl(
				'http://example.test/wp-admin/admin-post.php?action=sortcapy_export&_wpnonce=abc',
				{
					format: 'json',
					source: 'comments',
					since: '2026-10-01',
					until: '',
					all_feedback: true,
				}
			)
		);
		expect( url.searchParams.get( '_wpnonce' ) ).toBe( 'abc' );
		expect( url.searchParams.get( 'format' ) ).toBe( 'json' );
		expect( url.searchParams.get( 'source' ) ).toBe( 'comments' );
		expect( url.searchParams.get( 'since' ) ).toBe( '2026-10-01' );
		expect( url.searchParams.has( 'until' ) ).toBe( false );
		expect( url.searchParams.get( 'all_feedback' ) ).toBe( '1' );
	} );
} );
