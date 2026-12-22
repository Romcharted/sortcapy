/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { Button } from '@/components/ui/button';

/**
 * "Page 2 of 5" with Previous and Next, for tables and lists.
 *
 * @param root0
 * @param root0.page       Current page, from 1.
 * @param root0.pages      Number of pages.
 * @param root0.onPrevious
 * @param root0.onNext
 */
export function Pager( {
	page,
	pages,
	onPrevious,
	onNext,
}: {
	page: number;
	pages: number;
	onPrevious: () => void;
	onNext: () => void;
} ) {
	return (
		<div className="sc:flex sc:items-center sc:gap-2 sc:text-muted-foreground">
			<span className="sc:text-sm" aria-live="polite">
				{ sprintf(
					/* translators: 1: current page, 2: number of pages. */
					__( 'Page %1$d of %2$d', 'sortcapy' ),
					page,
					pages
				) }
			</span>
			<Button
				type="button"
				variant="outline"
				size="sm"
				className="sc:max-sm:h-11"
				onClick={ onPrevious }
				disabled={ page <= 1 }
			>
				{ __( 'Previous', 'sortcapy' ) }
			</Button>
			<Button
				type="button"
				variant="outline"
				size="sm"
				className="sc:max-sm:h-11"
				onClick={ onNext }
				disabled={ page >= pages }
			>
				{ __( 'Next', 'sortcapy' ) }
			</Button>
		</div>
	);
}
