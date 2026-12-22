/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { Badge } from '@/components/ui/badge';
import { useReviewQueue } from '@/hooks/useReviewQueue';
import { cn } from '@/lib/utils';
import {
	finalCategory,
	itemOrigin,
	itemText,
	outcomeText,
} from '../review/describe';
import { HISTORY_URL } from './links';
import { Panel, PanelError, PanelLoading, TextLink } from './Panel';

/**
 * The last items SortCapy sorted on its own, whatever the period: those
 * that wait for a person are already announced at the top of the page.
 *
 * @param root0
 * @param root0.className
 */
export function LatestItems( { className }: { className?: string } ) {
	const { state, reload } = useReviewQueue( {
		view: 'history',
		status: 'automatic',
		page: 1,
		per_page: 3,
	} );
	const items = state.data?.items.slice( 0, 3 );

	return (
		<Panel
			title={ __( 'Latest items sorted', 'sortcapy' ) }
			className={ className }
			testId="sortcapy-latest"
			aside={
				<TextLink href={ HISTORY_URL }>
					{ __( 'Full history', 'sortcapy' ) }
				</TextLink>
			}
		>
			{ state.status === 'error' && (
				<PanelError
					title={ __(
						'The latest items could not be loaded.',
						'sortcapy'
					) }
					message={ state.message }
					onRetry={ reload }
				/>
			) }
			{ state.status === 'loading' && ! items && (
				<PanelLoading
					label={ __( 'Loading the latest items…', 'sortcapy' ) }
				/>
			) }
			{ state.status !== 'error' && items?.length === 0 && (
				<p className="sc:text-muted-foreground">
					{ __(
						'What SortCapy sorts on its own will be listed here.',
						'sortcapy'
					) }
				</p>
			) }
			{ state.status !== 'error' && items && items.length > 0 && (
				<ul className="sc:m-0 sc:flex sc:list-none sc:flex-col sc:p-0">
					{ items.map( ( item ) => {
						const { text, missing } = itemText( item );
						return (
							<li
								key={ item.id }
								className="sc:m-0 sc:flex sc:items-center sc:justify-between sc:gap-x-6 sc:gap-y-2 sc:border-t sc:py-3 sc:last:pb-0 sc:max-sm:flex-col sc:max-sm:items-start"
							>
								<div className="sc:flex sc:max-w-full sc:min-w-0 sc:flex-col sc:gap-0.5">
									<span
										className={ cn(
											'sc:truncate sc:max-sm:line-clamp-2 sc:max-sm:whitespace-normal',
											missing &&
												'sc:text-muted-foreground sc:italic'
										) }
									>
										{ text }
									</span>
									<span className="sc:truncate sc:text-xs sc:text-muted-foreground">
										{ itemOrigin( item ) }
									</span>
								</div>
								<div className="sc:flex sc:shrink-0 sc:flex-col sc:items-end sc:gap-1 sc:max-sm:flex-row sc:max-sm:items-center sc:max-sm:gap-2">
									<Badge variant="outline">
										{ finalCategory( item ) }
									</Badge>
									<span className="sc:text-xs sc:text-muted-foreground">
										{ outcomeText( item ) }
									</span>
								</div>
							</li>
						);
					} ) }
				</ul>
			) }
		</Panel>
	);
}
