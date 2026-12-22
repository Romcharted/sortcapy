/**
 * External dependencies
 */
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
 * something changed, and stays in view while the page scrolls.
 *
 * @param props           Props.
 * @param props.changes   Number of changes.
 * @param props.problem   What prevents saving, null when nothing.
 * @param props.onFix     Opens the tab of the problem, when it is another one.
 * @param props.error     Message of the server, null when none.
 * @param props.busy      Whether the request runs.
 * @param props.onDiscard Gives up the changes.
 * @param props.onSave
 */
export function SaveBar( {
	changes,
	problem,
	onFix,
	error,
	busy,
	onDiscard,
	onSave,
}: {
	changes: number;
	problem: string | null;
	onFix?: () => void;
	error: string | null;
	busy: boolean;
	onDiscard: () => void;
	onSave: () => void;
} ) {
	return (
		<section
			className="sc:sticky sc:bottom-3 sc:z-10 sc:flex sc:flex-wrap sc:items-center sc:gap-x-4 sc:gap-y-2 sc:rounded-xl sc:border sc:border-input sc:bg-card sc:px-4 sc:py-3 sc:shadow-lg"
			aria-label={ __( 'Unsaved changes', 'sortcapy' ) }
			aria-busy={ busy }
			data-testid="sortcapy-save-bar"
		>
			<p
				className="sc:m-0 sc:min-w-0 sc:flex-1 sc:text-sm sc:font-semibold"
				role="status"
			>
				{ sprintf(
					/* translators: %d: number of changes. */
					_n(
						'%d unsaved change',
						'%d unsaved changes',
						changes,
						'sortcapy'
					),
					changes
				) }
			</p>
			<div className="sc:ml-auto sc:flex sc:gap-2">
				<Button
					type="button"
					variant="outline"
					className="sc:max-sm:h-11"
					disabled={ busy }
					onClick={ onDiscard }
				>
					{ __( 'Discard', 'sortcapy' ) }
				</Button>
				<Button
					type="button"
					className="sc:max-sm:h-11"
					disabled={ busy || problem !== null }
					onClick={ onSave }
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
			{ problem && (
				<p className="sc:m-0 sc:flex sc:w-full sc:flex-wrap sc:items-center sc:gap-x-2 sc:text-sm sc:text-muted-foreground">
					{ problem }
					{ onFix && (
						<Button
							type="button"
							variant="link"
							size="sm"
							className="sc:h-6 sc:cursor-pointer sc:px-0 sc:max-sm:h-11"
							onClick={ onFix }
						>
							{ __( 'Show it', 'sortcapy' ) }
						</Button>
					) }
				</p>
			) }
			{ error && (
				<p
					role="alert"
					className="sc:m-0 sc:w-full sc:text-sm sc:text-destructive"
				>
					{ error }
				</p>
			) }
		</section>
	);
}
