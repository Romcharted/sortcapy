/**
 * External dependencies
 */
import type { ReactNode } from 'react';
import { CircleAlert } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { WithIllustration } from '@/components/brand/Illustration';
import { ScreenTitle } from '@/components/brand/ScreenTitle';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { cn } from '@/lib/utils';

/**
 * A SortCapy page: its title, one sentence, its actions on the right, then
 * the content. The header stays while the content loads or fails, and every
 * page has the same width.
 *
 * @param root0
 * @param root0.title       Name of the page, as in the menu.
 * @param root0.description One sentence: what the page is for.
 * @param root0.actions     Buttons or filters of the whole page.
 * @param root0.children
 */
export function Page( {
	title,
	description,
	actions,
	children,
}: {
	title: string;
	description?: ReactNode;
	actions?: ReactNode;
	children: ReactNode;
} ) {
	return (
		<div className="sc:flex sc:max-w-6xl sc:flex-col sc:gap-6 sc:py-4">
			<header className="sc:flex sc:flex-wrap sc:items-start sc:justify-between sc:gap-x-6 sc:gap-y-3">
				<div className="sc:flex sc:min-w-0 sc:flex-col sc:gap-1">
					<ScreenTitle>{ title }</ScreenTitle>
					{ description && (
						<p className="sc:max-w-3xl sc:text-muted-foreground">
							{ description }
						</p>
					) }
				</div>
				{ actions && (
					<div className="sc:flex sc:flex-wrap sc:items-end sc:gap-3">
						{ actions }
					</div>
				) }
			</header>
			{ children }
		</div>
	);
}

/**
 * Grey shapes in place of the content while it loads.
 *
 * @param root0
 * @param root0.label     What loads, for screen readers.
 * @param root0.rows      Number of blocks.
 * @param root0.className Size of a block.
 */
export function Loading( {
	label,
	rows = 3,
	className = 'sc:h-28',
}: {
	label: string;
	rows?: number;
	className?: string;
} ) {
	return (
		<div
			role="status"
			className="sc:flex sc:flex-col sc:gap-4"
			data-testid="sortcapy-loading"
		>
			<span className="sc:sr-only">{ label }</span>
			{ Array.from( { length: rows }, ( _, index ) => (
				<Skeleton
					key={ index }
					className={ cn( 'sc:w-full sc:rounded-xl', className ) }
				/>
			) ) }
		</div>
	);
}

/**
 * The content could not be loaded: what failed, why, and a way to try again.
 *
 * @param root0
 * @param root0.title
 * @param root0.message Message of the server.
 * @param root0.onRetry
 */
export function LoadError( {
	title,
	message,
	onRetry,
}: {
	title: string;
	message: string;
	onRetry: () => void;
} ) {
	return (
		<WithIllustration name="api-error">
			<Alert variant="destructive" data-testid="sortcapy-load-error">
				<CircleAlert aria-hidden="true" />
				<AlertTitle>{ title }</AlertTitle>
				<AlertDescription>
					<p>{ message }</p>
					<Button
						type="button"
						size="sm"
						variant="outline"
						className="sc:max-sm:h-11"
						onClick={ onRetry }
					>
						{ __( 'Try again', 'sortcapy' ) }
					</Button>
				</AlertDescription>
			</Alert>
		</WithIllustration>
	);
}
