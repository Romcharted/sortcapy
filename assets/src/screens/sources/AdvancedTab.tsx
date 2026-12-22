/**
 * External dependencies
 */
import { useState } from 'react';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { SourceInfo } from '@/api/sources';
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
import { Button } from '@/components/ui/button';
import type { Draft } from './draft';
import { fieldsOf } from './fieldTabs';
import { SourceFields } from './SourceFields';

/**
 * The integration's own settings, then the way back to the defaults.
 *
 * @param props          Props.
 * @param props.source   Integration.
 * @param props.draft    Draft.
 * @param props.busy     Whether a request runs.
 * @param props.onChange Called with what changed.
 * @param props.onReset  Restores the defaults.
 */
export function AdvancedTab( {
	source,
	draft,
	busy,
	onChange,
	onReset,
}: {
	source: SourceInfo;
	draft: Draft;
	busy: boolean;
	onChange: ( changes: Partial< Draft > ) => void;
	onReset: () => void;
} ) {
	const [ asking, setAsking ] = useState( false );
	const fields = fieldsOf( source, 'advanced' );
	return (
		<div className="sc:flex sc:flex-col sc:gap-4">
			{ fields.length > 0 && (
				<div className="sc:rounded-xl sc:border sc:bg-card sc:p-5 sc:shadow-sm sc:max-sm:p-4">
					<div className="sc:max-w-2xl">
						<SourceFields
							fields={ fields }
							all={ source.fields }
							options={ draft.options }
							onChange={ ( options ) => onChange( { options } ) }
						/>
					</div>
				</div>
			) }
			<div className="sc:flex sc:flex-wrap sc:items-center sc:justify-between sc:gap-3 sc:rounded-xl sc:border sc:bg-card sc:p-5 sc:shadow-sm sc:max-sm:p-4">
				<div className="sc:min-w-0">
					<h2 className="sc:m-0 sc:text-sm sc:font-semibold sc:text-foreground">
						{ __( 'Start over', 'sortcapy' ) }
					</h2>
					<p className="sc:m-0 sc:text-sm sc:text-muted-foreground">
						{ __(
							'Categories, sensitivity, labels and settings go back to what they were at first.',
							'sortcapy'
						) }
					</p>
				</div>
				<Button
					type="button"
					variant="outline"
					className="sc:max-sm:h-11"
					disabled={ busy }
					onClick={ () => setAsking( true ) }
				>
					{ __( 'Restore the defaults', 'sortcapy' ) }
				</Button>
			</div>
			<AlertDialog open={ asking } onOpenChange={ setAsking }>
				<AlertDialogContent data-testid="sortcapy-reset">
					<AlertDialogHeader>
						<AlertDialogTitle>
							{ sprintf(
								/* translators: %s: name of an integration. */
								__( 'Restore the defaults of %s?', 'sortcapy' ),
								source.label
							) }
						</AlertDialogTitle>
						<AlertDialogDescription>
							{ __(
								'Your categories, addresses, labels and settings for this integration are lost, at once. It stays on or off as it is.',
								'sortcapy'
							) }
						</AlertDialogDescription>
					</AlertDialogHeader>
					<AlertDialogFooter>
						<AlertDialogCancel>
							{ __( 'Cancel', 'sortcapy' ) }
						</AlertDialogCancel>
						<AlertDialogAction onClick={ onReset }>
							{ __( 'Restore the defaults', 'sortcapy' ) }
						</AlertDialogAction>
					</AlertDialogFooter>
				</AlertDialogContent>
			</AlertDialog>
		</div>
	);
}
