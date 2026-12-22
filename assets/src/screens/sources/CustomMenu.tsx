/**
 * External dependencies
 */
import { useState } from 'react';
import { Code2, Ellipsis, Pencil, Trash2 } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { SourceInfo } from '@/api/sources';
import { Button } from '@/components/ui/button';
import {
	DropdownMenu,
	DropdownMenuContent,
	DropdownMenuItem,
	DropdownMenuSeparator,
	DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { CustomSourceDialog } from './CustomSourceDialog';
import { DeleteCustomSourceDialog } from './DeleteCustomSourceDialog';
import { SendItemsDialog } from './SendItemsDialog';

/**
 * The "⋯" menu of a custom integration: how to send it items, its name and
 * instructions, and its deletion.
 *
 * @param props           Props.
 * @param props.source    Custom integration.
 * @param props.onChange  Called with the integration once renamed.
 * @param props.onDeleted Called once it is deleted.
 */
export function CustomMenu( {
	source,
	onChange,
	onDeleted,
}: {
	source: SourceInfo;
	onChange: ( source: SourceInfo ) => void;
	onDeleted: ( id: string ) => void;
} ) {
	const [ dialog, setDialog ] = useState< 'send' | 'edit' | 'delete' | null >(
		null
	);
	const close = () => setDialog( null );

	return (
		<>
			<DropdownMenu>
				<DropdownMenuTrigger asChild>
					<Button
						type="button"
						variant="ghost"
						size="icon-sm"
						className="sc:max-sm:size-11"
						aria-label={ sprintf(
							/* translators: %s: name of an integration. */
							__( 'More actions: %s', 'sortcapy' ),
							source.label
						) }
					>
						<Ellipsis aria-hidden="true" />
					</Button>
				</DropdownMenuTrigger>
				<DropdownMenuContent align="end">
					<DropdownMenuItem onSelect={ () => setDialog( 'send' ) }>
						<Code2 aria-hidden="true" />
						{ __( 'How to send items', 'sortcapy' ) }
					</DropdownMenuItem>
					<DropdownMenuItem onSelect={ () => setDialog( 'edit' ) }>
						<Pencil aria-hidden="true" />
						{ __( 'Edit the name and instructions', 'sortcapy' ) }
					</DropdownMenuItem>
					<DropdownMenuSeparator />
					<DropdownMenuItem
						className="sc:text-destructive"
						onSelect={ () => setDialog( 'delete' ) }
					>
						<Trash2
							className="sc:text-destructive"
							aria-hidden="true"
						/>
						{ __( 'Delete', 'sortcapy' ) }
					</DropdownMenuItem>
				</DropdownMenuContent>
			</DropdownMenu>
			{ dialog === 'send' && (
				<SendItemsDialog source={ source } onClose={ close } />
			) }
			{ dialog === 'edit' && (
				<CustomSourceDialog
					source={ source }
					onClose={ close }
					onSaved={ ( saved ) => {
						onChange( saved );
						close();
					} }
				/>
			) }
			{ dialog === 'delete' && (
				<DeleteCustomSourceDialog
					source={ source }
					onClose={ close }
					onDeleted={ ( id ) => {
						close();
						onDeleted( id );
					} }
				/>
			) }
		</>
	);
}
