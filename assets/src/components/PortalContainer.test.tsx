import { render } from '@testing-library/react';
import { Component, type ReactNode } from 'react';
import { describe, expect, it, vi } from 'vitest';

import { PortalContainer, usePortalContainer } from './PortalContainer';

function Probe( {
	onContainer,
}: {
	onContainer: ( el: HTMLElement | null ) => void;
} ) {
	onContainer( usePortalContainer() );
	return null;
}

class CatchError extends Component<
	{ children: ReactNode; onError: ( error: Error ) => void },
	{ failed: boolean }
> {
	override state = { failed: false };
	static getDerivedStateFromError() {
		return { failed: true };
	}
	override componentDidCatch( error: Error ) {
		this.props.onError( error );
	}
	override render() {
		return this.state.failed ? null : this.props.children;
	}
}

describe( 'PortalContainer', () => {
	it( 'provides an element rendered inside the app', () => {
		const onContainer = vi.fn();
		const { container } = render(
			<PortalContainer>
				<Probe onContainer={ onContainer } />
			</PortalContainer>
		);

		const element = onContainer.mock.lastCall?.[ 0 ];
		expect( element ).toBeInstanceOf( HTMLElement );
		expect( container ).toContainElement( element );
	} );

	it( 'throws when an overlay is rendered without the provider', () => {
		// React logs caught render errors; keep the test output clean.
		vi.spyOn( console, 'error' ).mockImplementation( () => {} );
		const onError = vi.fn();
		const preventUncaught = ( event: ErrorEvent ) => event.preventDefault();
		window.addEventListener( 'error', preventUncaught );

		render(
			<CatchError onError={ onError }>
				<Probe onContainer={ () => {} } />
			</CatchError>
		);

		window.removeEventListener( 'error', preventUncaught );
		expect( onError ).toHaveBeenCalledWith(
			expect.objectContaining( {
				message: expect.stringMatching( /inside <PortalContainer>/ ),
			} )
		);
	} );
} );
