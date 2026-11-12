import { render as renderBare, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import apiFetch from '@wordpress/api-fetch';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import { demoShadowComparison } from '@/api/demo/qualityFixtures';
import type { ShadowComparisonReport } from '@/api/quality';
import {
	ShadowComparisonCard,
	skipLabel,
} from '@/screens/quality/ShadowComparisonCard';

import { PortalContainer } from '@/components/PortalContainer';

/**
 * Renders inside the portal root, as the admin page does.
 *
 * @param ui Element.
 */
function render( ui: React.ReactElement ) {
	return renderBare( <PortalContainer>{ ui }</PortalContainer> );
}

vi.mock( '@wordpress/api-fetch', () => ( { default: vi.fn() } ) );

const mockedApiFetch = vi.mocked( apiFetch );

function answer( report: ShadowComparisonReport ) {
	mockedApiFetch.mockImplementation( ( ( options: { path?: string } ) =>
		Promise.resolve(
			options.path?.includes( 'switch-model' ) ? {} : report
		) ) as unknown as typeof apiFetch );
}

describe( 'ShadowComparisonCard', () => {
	beforeEach( () => {
		mockedApiFetch.mockReset();
	} );

	it( 'names every reason an item has no shadow answer', () => {
		expect( skipLabel( 'too_long' ) ).toBe( 'text too long for the model' );
		expect( skipLabel( 'timeout' ) ).toBe( 'error (timeout)' );
	} );

	it( 'compares both models on the same items', async () => {
		answer( demoShadowComparison( 'comments', 90 ) );
		render(
			<ShadowComparisonCard
				source="comments"
				days={ 90 }
				canManage
				demo={ false }
			/>
		);

		const section = await screen.findByTestId(
			'sortcapy-shadow-comparison'
		);
		expect(
			within( section ).getByTestId( 'sortcapy-agreement' )
		).toHaveTextContent( 'Both models put 91.9% of 124 items' );
		const accuracy = within( section )
			.getByText( 'Accuracy on checked items' )
			.closest( 'tr' );
		expect( accuracy ).toHaveTextContent( '92.7% on 41' );
		expect( accuracy ).toHaveTextContent( '95.1% on 41' );
		expect(
			within( section ).getByTestId( 'sortcapy-shadow-skipped' )
		).toHaveTextContent( '2 edited since' );
		expect(
			within( section ).getByTestId( 'sortcapy-switch-cost' )
		).toHaveTextContent( 'about $0.0960 in 30 days' );
	} );

	it( 'switches after a confirmation that shows both prices', async () => {
		answer( demoShadowComparison( 'comments', 90 ) );
		render(
			<ShadowComparisonCard
				source="comments"
				days={ 90 }
				canManage
				demo={ false }
			/>
		);

		await userEvent.click(
			await screen.findByRole( 'button', {
				name: 'Switch to this model',
			} )
		);
		const dialog = screen.getByTestId( 'sortcapy-switch-model' );
		expect( dialog ).toHaveTextContent(
			'Jev 1.14 $0.042, Gemini Decision 1 $0.10'
		);
		expect( dialog ).toHaveTextContent( 'The thresholds stay as they are' );

		await userEvent.click(
			within( dialog ).getByRole( 'button', {
				name: 'Switch to this model',
			} )
		);

		expect( mockedApiFetch ).toHaveBeenCalledWith( {
			path: '/sortcapy/v1/settings/switch-model',
			method: 'POST',
		} );
		expect(
			await screen.findByTestId( 'sortcapy-switched' )
		).toBeInTheDocument();
	} );

	it( 'offers no switch in the demo or without manage_sortcapy', async () => {
		answer( demoShadowComparison( 'comments', 90 ) );
		render(
			<ShadowComparisonCard
				source="comments"
				days={ 90 }
				canManage={ false }
				demo={ false }
			/>
		);

		await screen.findByTestId( 'sortcapy-shadow-comparison' );
		expect(
			screen.queryByRole( 'button', { name: 'Switch to this model' } )
		).not.toBeInTheDocument();
	} );

	it( 'explains where to set a shadow model when there is none', async () => {
		const report = demoShadowComparison( 'comments', 90 );
		answer( {
			...report,
			shadow: { ...report.shadow, enabled: false, state: 'off' },
			comparisons: [],
		} );
		render(
			<ShadowComparisonCard
				source="comments"
				days={ 90 }
				canManage
				demo={ false }
			/>
		);

		expect(
			await screen.findByTestId( 'sortcapy-shadow-empty' )
		).toHaveTextContent( 'No shadow model is set' );
	} );
} );
