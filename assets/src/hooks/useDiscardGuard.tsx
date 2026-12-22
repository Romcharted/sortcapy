/**
 * External dependencies
 */
import { useState, type ReactNode } from 'react';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	AlertDialog,
	AlertDialogAction,
	AlertDialogCancel,
	AlertDialogContent,
	AlertDialogDescription,
	AlertDialogFooter,
	AlertDialogHeader,
	AlertDialogTitle,
} from '@/components/ui/alert-dialog';

/**
 * Asks before closing a dialog throws away what was typed in it. Escape, a
 * click outside, the cross and Cancel all go through close().
 *
 * @param dirty   Whether something was typed.
 * @param onClose Closes the dialog.
 */
export function useDiscardGuard(
	dirty: boolean,
	onClose: () => void
): { close: () => void; question: ReactNode } {
	const [ asking, setAsking ] = useState( false );
	return {
		close: () => {
			if ( dirty ) {
				setAsking( true );
			} else {
				onClose();
			}
		},
		question: (
			<AlertDialog open={ asking } onOpenChange={ setAsking }>
				<AlertDialogContent data-testid="sortcapy-discard">
					<AlertDialogHeader>
						<AlertDialogTitle>
							{ __( 'Discard your changes?', 'sortcapy' ) }
						</AlertDialogTitle>
						<AlertDialogDescription>
							{ __(
								'What you changed here is not saved yet.',
								'sortcapy'
							) }
						</AlertDialogDescription>
					</AlertDialogHeader>
					<AlertDialogFooter>
						<AlertDialogCancel>
							{ __( 'Keep editing', 'sortcapy' ) }
						</AlertDialogCancel>
						<AlertDialogAction onClick={ onClose }>
							{ __( 'Discard changes', 'sortcapy' ) }
						</AlertDialogAction>
					</AlertDialogFooter>
				</AlertDialogContent>
			</AlertDialog>
		),
	};
}
