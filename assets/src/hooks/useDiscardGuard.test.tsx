import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { describe, expect, it, vi } from 'vitest';

import { PortalContainer } from '@/components/PortalContainer';
import {
	Dialog,
	DialogContent,
	DialogDescription,
	DialogTitle,
} from '@/components/ui/dialog';
import { useDiscardGuard } from './useDiscardGuard';

function Editor( { onClose }: { onClose: () => void } ) {
	const [ text, setText ] = useState( '' );
	const { close, question } = useDiscardGuard( text !== '', onClose );
	return (
		<Dialog open onOpenChange={ ( open ) => ! open && close() }>
			<DialogContent>
				<DialogTitle>Editor</DialogTitle>
				<DialogDescription>Type here.</DialogDescription>
				<input
					aria-label="Text"
					value={ text }
					onChange={ ( event ) => setText( event.target.value ) }
				/>
				{ question }
			</DialogContent>
		</Dialog>
	);
}

function openEditor() {
	const onClose = vi.fn();
	render(
		<PortalContainer>
			<Editor onClose={ onClose } />
		</PortalContainer>
	);
	return onClose;
}

describe( 'useDiscardGuard', () => {
	it( 'closes at once when nothing was typed', async () => {
		const onClose = openEditor();
		await userEvent.keyboard( '{Escape}' );
		expect( onClose ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'asks first, keeps the text, then lets go of it', async () => {
		const onClose = openEditor();
		await userEvent.type( screen.getByLabelText( 'Text' ), 'Hello' );
		await userEvent.keyboard( '{Escape}' );

		expect(
			await screen.findByRole( 'alertdialog', {
				name: 'Discard your changes?',
			} )
		).toBeVisible();
		expect( onClose ).not.toHaveBeenCalled();
		await userEvent.click(
			screen.getByRole( 'button', { name: 'Keep editing' } )
		);
		expect( screen.getByLabelText( 'Text' ) ).toHaveValue( 'Hello' );

		await userEvent.keyboard( '{Escape}' );
		await userEvent.click(
			await screen.findByRole( 'button', { name: 'Discard changes' } )
		);
		expect( onClose ).toHaveBeenCalledTimes( 1 );
	} );
} );
