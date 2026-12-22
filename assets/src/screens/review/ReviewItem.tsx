/**
 * External dependencies
 */
import { useId } from 'react';
import {
	Check,
	CircleAlert,
	Ellipsis,
	ExternalLink,
	Info,
	RefreshCw,
} from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { DecisionItem, ReviewCategory } from '@/api/review';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
	DropdownMenu,
	DropdownMenuContent,
	DropdownMenuItem,
	DropdownMenuSeparator,
	DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
	Tooltip,
	TooltipContent,
	TooltipTrigger,
} from '@/components/ui/tooltip';
import type { RunReview } from '@/hooks/useReviewActions';
import { formatAge, formatDateTime, formatPercent } from '@/lib/format';
import { cn } from '@/lib/utils';
import { CategoryMenu, NotSpamButton } from './CategoryMenu';
import { itemName, itemOrigin, itemText, notSpam } from './describe';

/**
 * What the model proposed, in one sentence.
 *
 * @param root0
 * @param root0.item
 * @param root0.blocked Whether it already acted on it.
 */
function Suggestion( {
	item,
	blocked,
}: {
	item: DecisionItem;
	blocked: boolean;
} ) {
	if ( item.label === null ) {
		return (
			<Badge variant="destructive" data-status="error">
				<CircleAlert aria-hidden="true" />
				{ __( 'No answer: choose the category', 'sortcapy' ) }
			</Badge>
		);
	}
	return (
		<>
			<span>
				{ blocked
					? __( 'Blocked:', 'sortcapy' )
					: __( 'Suggestion:', 'sortcapy' ) }{ ' ' }
				<strong className="sc:text-foreground">
					{ item.label_name ?? item.label }
				</strong>
				{ item.confidence !== null &&
					`, ${ sprintf(
						/* translators: %s: confidence, like 64%. */
						__( '%s sure', 'sortcapy' ),
						formatPercent( item.confidence )
					) }` }
			</span>
			{ /* Source API 1.7: the integration asked for a person (a risky order). */ }
			{ item.applied_action === 'review' && (
				<Badge variant="outline" data-status="review">
					{ __( 'Flagged for a check', 'sortcapy' ) }
				</Badge>
			) }
			{ ( item.images_sent ?? 0 ) > 0 && (
				<span data-testid="sortcapy-images-sent">
					{ sprintf(
						/* translators: %s: number of images. */
						_n(
							'Read with %s image',
							'Read with %s images',
							item.images_sent ?? 0,
							'sortcapy'
						),
						String( item.images_sent ?? 0 )
					) }
				</span>
			) }
		</>
	);
}

/**
 * One item of the queue or of the blocked spam: its text first, then the
 * suggestion, then the answers. The button that agrees carries the name of
 * the category; its tooltip says what happens on the site.
 *
 * @param root0
 * @param root0.item
 * @param root0.blocked    Whether it is in the "Blocked spam" tab.
 * @param root0.categories Categories of its integration.
 * @param root0.selected
 * @param root0.busy
 * @param root0.onSelect
 * @param root0.onDetails  Opens the "Why?" panel.
 * @param root0.run        Applies an answer.
 */
export function ReviewItem( {
	item,
	blocked,
	categories,
	selected,
	busy,
	onSelect,
	onDetails,
	run,
}: {
	item: DecisionItem;
	blocked: boolean;
	categories: ReviewCategory[];
	selected: boolean;
	busy: boolean;
	onSelect: ( selected: boolean ) => void;
	onDetails: () => void;
	run: RunReview;
} ) {
	const id = useId();
	const name = itemName( item );
	const { text, missing } = itemText( item );
	const locked = busy || ! item.can_review;
	const suggested = categories.find(
		( category ) => category.id === item.label
	);
	const wide = 'sc:max-sm:h-11 sc:max-sm:w-full';

	return (
		<li
			tabIndex={ -1 }
			data-review-item={ item.id }
			aria-labelledby={ `${ id }-text ${ id }-suggestion` }
			className={ cn(
				'sc:m-0 sc:flex sc:scroll-my-24 sc:flex-wrap sc:items-center sc:gap-x-4 sc:gap-y-3 sc:border-b sc:px-4 sc:py-3.5 sc:outline-none sc:last:border-b-0 sc:focus-visible:ring-2 sc:focus-visible:ring-ring sc:focus-visible:ring-inset',
				selected && 'sc:bg-accent/60'
			) }
		>
			<div className="sc:flex sc:min-w-0 sc:flex-1 sc:basis-80 sc:items-start sc:gap-4 sc:max-sm:basis-full">
				<span className="sc:-m-1 sc:flex sc:p-1 sc:pt-2">
					<Checkbox
						checked={ selected }
						onCheckedChange={ ( value ) =>
							onSelect( value === true )
						}
						aria-label={ sprintf(
							/* translators: %s: item. */
							__( 'Select %s', 'sortcapy' ),
							name
						) }
					/>
				</span>
				<div className="sc:flex sc:min-w-0 sc:flex-col sc:gap-1">
					<span className="sc:text-xs sc:text-muted-foreground">
						{ itemOrigin( item ) }
						{ ', ' }
						<time
							dateTime={ item.created_at }
							title={ formatDateTime( item.created_at ) }
						>
							{ sprintf(
								/* translators: %s: duration, like "2 days". */
								__( '%s ago', 'sortcapy' ),
								formatAge( item.created_at )
							) }
						</time>
					</span>
					<p
						id={ `${ id }-text` }
						className={ cn(
							'sc:m-0 sc:line-clamp-3 sc:text-sm sc:break-words',
							missing && 'sc:text-muted-foreground sc:italic'
						) }
					>
						{ text }
					</p>
					<div
						id={ `${ id }-suggestion` }
						className="sc:flex sc:flex-wrap sc:items-center sc:gap-x-2 sc:gap-y-1 sc:text-xs sc:text-muted-foreground"
					>
						<Suggestion item={ item } blocked={ blocked } />
					</div>
				</div>
			</div>

			<div
				className="sc:flex sc:flex-wrap sc:items-center sc:justify-end sc:gap-2 sc:max-sm:w-full"
				data-review-actions=""
			>
				{ blocked ? (
					<NotSpamButton
						name={ name }
						categories={ notSpam( categories ) }
						disabled={ locked }
						className="sc:max-sm:h-11 sc:max-sm:flex-1"
						onChoose={ ( category ) =>
							run( 'correct', [ item ], category )
						}
					/>
				) : (
					<>
						{ item.label !== null && (
							<Tooltip>
								<TooltipTrigger asChild>
									<Button
										type="button"
										size="sm"
										className={ wide }
										disabled={ locked }
										onClick={ () =>
											run( 'confirm', [ item ] )
										}
										aria-label={ sprintf(
											/* translators: 1: category, 2: item. */
											__(
												'Confirm “%1$s” for %2$s',
												'sortcapy'
											),
											item.label_name ?? item.label,
											name
										) }
									>
										<Check aria-hidden="true" />
										<span className="sc:max-w-40 sc:truncate">
											{ item.label_name ?? item.label }
										</span>
									</Button>
								</TooltipTrigger>
								{ suggested && (
									<TooltipContent>
										{ suggested.action_label }
									</TooltipContent>
								) }
							</Tooltip>
						) }
						<CategoryMenu
							label={
								item.label === null
									? sprintf(
											/* translators: %s: item. */
											__(
												'Choose the category for %s',
												'sortcapy'
											),
											name
										)
									: sprintf(
											/* translators: %s: item. */
											__(
												'Other category for %s',
												'sortcapy'
											),
											name
										)
							}
							primary={ item.label === null }
							categories={ categories.filter(
								( category ) => category.id !== item.label
							) }
							disabled={ locked }
							className="sc:max-sm:h-11 sc:max-sm:flex-1"
							onChoose={ ( category ) =>
								run( 'correct', [ item ], category )
							}
						>
							{ item.label === null
								? __( 'Choose the category', 'sortcapy' )
								: __( 'Other category', 'sortcapy' ) }
						</CategoryMenu>
					</>
				) }
				<DropdownMenu>
					<DropdownMenuTrigger asChild>
						<Button
							type="button"
							size="icon-sm"
							variant="ghost"
							className="sc:max-sm:size-11"
							aria-label={ sprintf(
								/* translators: %s: item. */
								__( 'More actions for %s', 'sortcapy' ),
								name
							) }
						>
							<Ellipsis aria-hidden="true" />
						</Button>
					</DropdownMenuTrigger>
					<DropdownMenuContent align="end">
						<DropdownMenuItem onSelect={ onDetails }>
							<Info aria-hidden="true" />
							{ __( 'Why?', 'sortcapy' ) }
						</DropdownMenuItem>
						<DropdownMenuItem
							disabled={ locked }
							onSelect={ () => run( 'reclassify', [ item ] ) }
						>
							<RefreshCw aria-hidden="true" />
							{ __( 'Check again', 'sortcapy' ) }
						</DropdownMenuItem>
						{ blocked && (
							<DropdownMenuItem
								disabled={ locked }
								onSelect={ () => run( 'confirm', [ item ] ) }
							>
								<Check aria-hidden="true" />
								{ __( 'It is spam', 'sortcapy' ) }
							</DropdownMenuItem>
						) }
						{ item.object?.url && (
							<>
								<DropdownMenuSeparator />
								<DropdownMenuItem asChild>
									<a href={ item.object.url }>
										<ExternalLink aria-hidden="true" />
										{ __( 'Open the item', 'sortcapy' ) }
									</a>
								</DropdownMenuItem>
							</>
						) }
					</DropdownMenuContent>
				</DropdownMenu>
			</div>
		</li>
	);
}
