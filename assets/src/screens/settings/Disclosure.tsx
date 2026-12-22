/**
 * External dependencies
 */
import type { ReactNode } from 'react';
import { ChevronRight } from 'lucide-react';

/**
 * Internal dependencies
 */
import { cn } from '@/lib/utils';

/**
 * Options most people never change, on one line with their current value.
 * The content stays mounted while closed: what is typed in it stays.
 *
 * @param root0
 * @param root0.id           Prefix of the element ids.
 * @param root0.title
 * @param root0.summary      Current value, readable without opening.
 * @param root0.open
 * @param root0.onOpenChange
 * @param root0.children
 */
export function Disclosure( {
	id,
	title,
	summary,
	open,
	onOpenChange,
	children,
}: {
	id: string;
	title: string;
	summary: ReactNode;
	open: boolean;
	onOpenChange: ( open: boolean ) => void;
	children: ReactNode;
} ) {
	return (
		<div className="sc:rounded-xl sc:border sc:bg-card sc:text-card-foreground sc:shadow-sm">
			<h3 className="sc:m-0 sc:text-sm">
				<button
					type="button"
					aria-expanded={ open }
					aria-controls={ `${ id }-content` }
					onClick={ () => onOpenChange( ! open ) }
					className="sc:flex sc:min-h-12 sc:w-full sc:cursor-pointer sc:flex-wrap sc:items-center sc:gap-x-2 sc:gap-y-0.5 sc:rounded-xl sc:border-0 sc:bg-transparent sc:px-6 sc:py-3 sc:text-left sc:text-sm sc:text-foreground sc:outline-none sc:hover:bg-accent/50 sc:focus-visible:ring-[3px] sc:focus-visible:ring-ring/50"
				>
					<ChevronRight
						aria-hidden="true"
						className={ cn(
							'sc:size-4 sc:shrink-0 sc:transition-transform',
							open && 'sc:rotate-90'
						) }
					/>
					<span className="sc:font-semibold">{ title }</span>
					<span className="sc:ml-auto sc:font-normal sc:text-muted-foreground">
						{ summary }
					</span>
				</button>
			</h3>
			<div id={ `${ id }-content` } hidden={ ! open }>
				<div className="sc:flex sc:flex-col sc:gap-4 sc:border-t sc:px-6 sc:py-5">
					{ children }
				</div>
			</div>
		</div>
	);
}
