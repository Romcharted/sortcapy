/**
 * External dependencies
 */
import { useState } from 'react';
import { CircleAlert, Loader2 } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { deleteCustomSource, type SourceInfo } from '@/api/sources';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
	Dialog,
	DialogContent,
	DialogDescription,
	DialogFooter,
	DialogHeader,
	DialogTitle,
} from '@/components/ui/dialog';
import { errorMessage } from '@/lib/errors';

/**
 * Confirms the deletion of a custom Source.
 *
 * @param props           Props.
 * @param props.source    Custom Source.
 * @param props.onClose   Called when the dialog closes without deleting.
 * @param props.onDeleted Called once the Source is deleted.
 */
export function DeleteCustomSourceDialog( {
	source,
	onClose,
	onDeleted,
}: {
	source: SourceInfo;
	onClose: () => void;
	onDeleted: ( id: string ) => void;
} ) {
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState< string | null >( null );

	const remove = async () => {
		setBusy( true );
		setError( null );
		try {
			await deleteCustomSource( source.id );
			onDeleted( source.id );
		} catch ( failure ) {
			setError(
				errorMessage(
					failure,
					__( 'The integration could not be deleted.', 'sortcapy' )
				)
			);
			setBusy( false );
		}
	};

	return (
		<Dialog
			open
			onOpenChange={ ( open ) => {
				if ( ! open && ! busy ) {
					onClose();
				}
			} }
		>
			<DialogContent
				className="sc:sm:max-w-lg"
				data-testid="sortcapy-delete-custom-source-dialog"
			>
				<DialogHeader>
					<DialogTitle>
						{ sprintf(
							/* translators: %s: name of an integration. */
							__( 'Delete %s?', 'sortcapy' ),
							source.label
						) }
					</DialogTitle>
					<DialogDescription>
						{ sprintf(
							/* translators: %s: identifier of an integration. */
							__(
								'Its settings and the items it received are deleted, and code or automations that still send items to %s get an error. Its decisions stay in the statistics until the end of the retention period. This cannot be undone.',
								'sortcapy'
							),
							source.id
						) }
					</DialogDescription>
				</DialogHeader>

				{ error && (
					<Alert variant="destructive">
						<CircleAlert aria-hidden="true" />
						<AlertDescription>{ error }</AlertDescription>
					</Alert>
				) }

				<DialogFooter>
					<Button
						type="button"
						variant="outline"
						disabled={ busy }
						onClick={ onClose }
					>
						{ __( 'Cancel', 'sortcapy' ) }
					</Button>
					<Button
						type="button"
						variant="destructive"
						disabled={ busy }
						onClick={ () => void remove() }
					>
						{ busy && (
							<Loader2
								className="sc:animate-spin"
								aria-hidden="true"
							/>
						) }
						{ __( 'Delete the integration', 'sortcapy' ) }
					</Button>
				</DialogFooter>
			</DialogContent>
		</Dialog>
	);
}
