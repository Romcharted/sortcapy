/**
 * External dependencies
 */
import { Check, RefreshCw } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { DecisionItem, ReviewSource } from '@/api/review';
import { Button } from '@/components/ui/button';
import type { RunReview } from '@/hooks/useReviewActions';
import { CategoryMenu, NotSpamButton } from './CategoryMenu';
import { categoriesOf, notSpam } from './describe';

/**
 * Actions on the selected items. It takes the place of the filters, so the
 * list does not move. The suggestions of several integrations can be
 * accepted together; a category belongs to one integration.
 *
 * @param root0
 * @param root0.items   Selected items.
 * @param root0.sources
 * @param root0.blocked Whether it is the "Blocked spam" tab.
 * @param root0.busy
 * @param root0.run
 * @param root0.onClear
 */
export function SelectionBar( {
	items,
	sources,
	blocked,
	busy,
	run,
	onClear,
}: {
	items: DecisionItem[];
	sources: ReviewSource[];
	blocked: boolean;
	busy: boolean;
	run: RunReview;
	onClear: () => void;
} ) {
	const allowed = items.filter( ( item ) => item.can_review );
	const labelled = allowed.filter( ( item ) => item.label !== null );
	const ids = new Set( items.map( ( item ) => item.source ) );
	const mixed = ids.size > 1;
	const categories = mixed
		? []
		: categoriesOf( sources, items[ 0 ]?.source ?? '' );
	const locked = busy || allowed.length === 0;
	const correct = ( category: string ) => run( 'correct', allowed, category );

	return (
		<div
			className="sc:flex sc:min-h-15 sc:flex-wrap sc:items-center sc:gap-2 sc:rounded-lg sc:border sc:bg-secondary sc:px-3 sc:py-2"
			role="toolbar"
			aria-label={ __( 'Bulk actions', 'sortcapy' ) }
		>
			<span className="sc:pr-2 sc:text-sm" aria-live="polite">
				{ sprintf(
					/* translators: %d: number of selected items. */
					_n(
						'%d selected',
						'%d selected',
						items.length,
						'sortcapy'
					),
					items.length
				) }
			</span>
			{ blocked ? (
				<NotSpamButton
					categories={ notSpam( categories ) }
					disabled={ locked || mixed }
					onChoose={ correct }
				/>
			) : (
				<Button
					type="button"
					size="sm"
					disabled={ locked || labelled.length === 0 }
					onClick={ () => run( 'confirm', labelled ) }
				>
					<Check aria-hidden="true" />
					{ __( 'Accept the suggestions', 'sortcapy' ) }
				</Button>
			) }
			{ blocked ? (
				<Button
					type="button"
					size="sm"
					variant="outline"
					disabled={ locked }
					onClick={ () => run( 'confirm', allowed ) }
				>
					{ __( 'It is spam', 'sortcapy' ) }
				</Button>
			) : (
				<CategoryMenu
					categories={ categories }
					disabled={ locked }
					onChoose={ correct }
				>
					{ __( 'Change the category', 'sortcapy' ) }
				</CategoryMenu>
			) }
			<Button
				type="button"
				size="sm"
				variant="ghost"
				disabled={ locked }
				onClick={ () => run( 'reclassify', allowed ) }
			>
				<RefreshCw aria-hidden="true" />
				{ __( 'Check again', 'sortcapy' ) }
			</Button>
			<Button type="button" size="sm" variant="ghost" onClick={ onClear }>
				{ __( 'Clear the selection', 'sortcapy' ) }
			</Button>
			{ mixed && (
				<span className="sc:text-xs sc:text-muted-foreground">
					{ __(
						'To choose a category, select items of one integration.',
						'sortcapy'
					) }
				</span>
			) }
		</div>
	);
}
