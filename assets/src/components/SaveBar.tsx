/**
 * External dependencies
 */
import type { ReactNode } from 'react';
import { Loader2 } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { Button } from '@/components/ui/button';

/**
 * What waits to be saved, at the bottom of the screen: it only shows once
 * something changed, and stays in view while the page scrolls. Render it all
 * the time: the count is announced from an element that is already there.
 *
 * @param props           Props.
 * @param props.changes   Number of changes; no bar when there is none.
 * @param props.detail    What the changes are about.
 * @param props.problem   What prevents saving, null when nothing.
 * @param props.onFix     Goes to the problem, when it is not in view.
 * @param props.error     What went wrong in the last save.
 * @param props.busy      Whether the request runs.
 * @param props.onDiscard Gives up the changes.
 * @param props.onSave    Saves; without it, the button submits the form.
 */
export function SaveBar( {
	changes,
	detail,
	problem,
	onFix,
	error,
	busy,
	onDiscard,
	onSave,
}: {
	changes: number;
	detail?: string;
	problem: string | null;
	onFix?: () => void;
	error?: ReactNode;
	busy: boolean;
	onDiscard: () => void;
	onSave?: () => void;
} ) {
	const count = sprintf(
		/* translators: %d: number of changes. */
		_n( '%d unsaved change', '%d unsaved changes', changes, 'sortcapy' ),
		changes
	);

	return (
		<>
			<span role="status" className="sc:sr-only">
				{ changes > 0 && count }
			</span>
			{ changes > 0 && (
				<div
					role="group"
					aria-label={ __( 'Unsaved changes', 'sortcapy' ) }
					aria-busy={ busy }
					className="sc:sticky sc:bottom-3 sc:z-10 sc:flex sc:flex-col sc:gap-3 sc:rounded-xl sc:border sc:border-input sc:bg-card sc:px-4 sc:py-3 sc:shadow-lg"
					data-testid="sortcapy-save-bar"
				>
					{ error }
					<div className="sc:flex sc:flex-wrap sc:items-center sc:gap-x-4 sc:gap-y-2">
						<div className="sc:flex sc:min-w-0 sc:flex-1 sc:basis-52 sc:flex-col sc:gap-0.5 sc:text-sm">
							<span className="sc:font-semibold">{ count }</span>
							{ problem ? (
								<span className="sc:text-destructive">
									{ problem }{ ' ' }
									{ onFix && (
										<button
											type="button"
											className="sc:min-h-6 sc:cursor-pointer sc:border-0 sc:bg-transparent sc:p-0 sc:text-sm sc:text-primary sc:underline sc:underline-offset-4 sc:max-sm:min-h-11"
											onClick={ onFix }
										>
											{ __( 'Show it', 'sortcapy' ) }
										</button>
									) }
								</span>
							) : (
								detail && (
									<span className="sc:text-muted-foreground">
										{ detail }
									</span>
								)
							) }
						</div>
						<div className="sc:ml-auto sc:flex sc:gap-2">
							<Button
								type="button"
								variant="ghost"
								className="sc:max-sm:h-11"
								disabled={ busy }
								onClick={ onDiscard }
							>
								{ __( 'Discard', 'sortcapy' ) }
							</Button>
							<Button
								type={ onSave ? 'button' : 'submit' }
								className="sc:max-sm:h-11"
								// Not disabled while saving: it keeps the focus.
								aria-disabled={ busy }
								disabled={ problem !== null }
								onClick={
									onSave && ! busy ? onSave : undefined
								}
							>
								{ busy && (
									<Loader2
										className="sc:animate-spin"
										aria-hidden="true"
									/>
								) }
								{ __( 'Save', 'sortcapy' ) }
							</Button>
						</div>
					</div>
				</div>
			) }
		</>
	);
}
