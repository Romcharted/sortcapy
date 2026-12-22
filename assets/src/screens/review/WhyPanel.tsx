/**
 * External dependencies
 */
import { useRef } from 'react';
import { Check, ExternalLink } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { DecisionItem, ReviewSource } from '@/api/review';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
	Sheet,
	SheetContent,
	SheetDescription,
	SheetHeader,
	SheetTitle,
} from '@/components/ui/sheet';
import type { RunReview } from '@/hooks/useReviewActions';
import { formatCost, formatDateTime, formatPercent } from '@/lib/format';
import { CategoryMenu, NotSpamButton } from './CategoryMenu';
import {
	categoriesOf,
	isBlocked,
	isMasked,
	isWaiting,
	itemOrigin,
	itemText,
	notSpam,
	outcomeText,
} from './describe';

/**
 * Where a confidence falls between "a person decides", "careful action" and
 * "acts alone", with today's thresholds of the integration.
 *
 * @param root0
 * @param root0.confidence Confidence, 0 to 1.
 * @param root0.floor      Below it, a person decides.
 * @param root0.auto       From it on, SortCapy acts alone.
 */
function Scale( {
	confidence,
	floor,
	auto,
}: {
	confidence: number;
	floor: number;
	auto: number;
} ) {
	const zones = [
		{
			label: __( 'To review', 'sortcapy' ),
			size: floor,
			className: 'sc:bg-warning/35 sc:text-warning-foreground',
		},
		{
			label: __( 'Careful', 'sortcapy' ),
			size: Math.max( auto - floor, 0 ),
			className: 'sc:bg-accent sc:text-accent-foreground',
		},
		{
			label: __( 'Alone', 'sortcapy' ),
			size: Math.max( 1 - Math.max( auto, floor ), 0 ),
			className: 'sc:bg-primary sc:text-primary-foreground',
		},
	];
	return (
		<div
			role="img"
			aria-label={ sprintf(
				/* translators: 1: confidence, 2: lower threshold, 3: upper threshold, all like 85%. */
				__(
					'Confidence: %1$s. To review below %2$s, alone from %3$s.',
					'sortcapy'
				),
				formatPercent( confidence ),
				formatPercent( floor ),
				formatPercent( auto )
			) }
			className="sc:relative sc:py-1.5"
			data-testid="sortcapy-why-scale"
		>
			<div className="sc:flex sc:h-8 sc:overflow-hidden sc:rounded-md">
				{ zones.map( ( zone ) => (
					<span
						key={ zone.label }
						className={ `sc:flex sc:items-center sc:justify-center sc:overflow-hidden sc:text-xs sc:font-medium sc:whitespace-nowrap ${ zone.className }` }
						style={ { width: `${ zone.size * 100 }%` } }
					>
						{ zone.size >= 0.12 && zone.label }
					</span>
				) ) }
			</div>
			<span
				className="sc:absolute sc:inset-y-0 sc:w-1.5 sc:-translate-x-1/2 sc:rounded-full sc:border sc:border-background sc:bg-foreground"
				style={ {
					left: `${ Math.min(
						Math.max( confidence * 100, 1 ),
						99
					) }%`,
				} }
			/>
		</div>
	);
}

/**
 * Why the threshold led to this result, '' when today's thresholds no
 * longer explain it (they were changed since, or the integration asked for
 * a check).
 *
 * @param item  Decision.
 * @param floor Lower threshold.
 * @param auto  Upper threshold.
 */
function thresholdText(
	item: DecisionItem,
	floor: number,
	auto: number
): string {
	const confidence = item.confidence ?? 0;
	if ( item.applied_action === 'review' ) {
		return __(
			'This integration asked for a person to check it, whatever the confidence.',
			'sortcapy'
		);
	}
	if ( item.status === 'auto' && confidence >= auto ) {
		return sprintf(
			/* translators: %s: threshold, like 85%. */
			__( 'From %s on, it acts alone.', 'sortcapy' ),
			formatPercent( auto )
		);
	}
	if (
		item.status === 'suggested' &&
		confidence >= floor &&
		confidence < auto
	) {
		return sprintf(
			/* translators: 1: lower threshold, 2: upper threshold. */
			__(
				'Between %1$s and %2$s, it acts carefully: nothing is blocked or trashed.',
				'sortcapy'
			),
			formatPercent( floor ),
			formatPercent( auto )
		);
	}
	if ( item.status === 'pending_review' && confidence < floor ) {
		return sprintf(
			/* translators: %s: threshold, like 60%. */
			__( 'Below %s, it asks you.', 'sortcapy' ),
			formatPercent( floor )
		);
	}
	return '';
}

/**
 * Side panel about one item: its text, why SortCapy sorted it that way,
 * and the answers. The list stays in view.
 *
 * @param root0
 * @param root0.item    Item, null when closed.
 * @param root0.sources
 * @param root0.busy
 * @param root0.run
 * @param root0.onClose
 */
export function WhyPanel( {
	item,
	sources,
	busy,
	run,
	onClose,
}: {
	item: DecisionItem | null;
	sources: ReviewSource[];
	busy: boolean;
	run: RunReview;
	onClose: () => void;
} ) {
	// Keeps the content while the panel slides out.
	const last = useRef< DecisionItem | null >( item );
	if ( item ) {
		last.current = item;
	}
	const shown = item ?? last.current;

	return (
		<Sheet
			open={ item !== null }
			onOpenChange={ ( open ) => {
				if ( ! open ) {
					onClose();
				}
			} }
		>
			<SheetContent data-testid="sortcapy-why">
				{ shown && (
					<WhyContent
						item={ shown }
						sources={ sources }
						busy={ busy }
						run={ async ( ...args ) => {
							onClose();
							await run( ...args );
						} }
					/>
				) }
			</SheetContent>
		</Sheet>
	);
}

function WhyContent( {
	item,
	sources,
	busy,
	run,
}: {
	item: DecisionItem;
	sources: ReviewSource[];
	busy: boolean;
	run: RunReview;
} ) {
	const source = sources.find( ( entry ) => entry.id === item.source );
	const categories = categoriesOf( sources, item.source );
	const category = categories.find( ( entry ) => entry.id === item.label );
	const { text, missing } = itemText( item );
	const blocked = isBlocked( item );
	const locked = busy || ! item.can_review || item.object_id === 0;
	const current = item.answer ?? item.label;
	const others = categories.filter( ( entry ) => entry.id !== current );
	const choose = ( id: string ) => run( 'correct', [ item ], id );

	return (
		<>
			<SheetHeader>
				<SheetTitle>
					{ item.object?.author && ! isMasked( item.object.author )
						? item.object.author
						: item.source_label }
				</SheetTitle>
				<SheetDescription>{ itemOrigin( item ) }</SheetDescription>
				<div className="sc:pt-1">
					<Badge
						variant={ isWaiting( item ) ? 'default' : 'secondary' }
					>
						{ outcomeText( item ) }
					</Badge>
				</div>
			</SheetHeader>

			<p
				className={ `sc:m-0 sc:rounded-lg sc:border sc:bg-card sc:p-4 sc:text-sm sc:break-words ${
					missing ? 'sc:text-muted-foreground sc:italic' : ''
				}` }
			>
				{ text }
			</p>

			<section className="sc:flex sc:flex-col sc:gap-2">
				<h3 className="sc:m-0 sc:text-sm sc:font-semibold sc:text-foreground">
					{ __( 'Why?', 'sortcapy' ) }
				</h3>
				{ item.label === null || item.confidence === null ? (
					<p className="sc:m-0 sc:text-sm">
						{ __(
							'The model did not answer, so SortCapy decided nothing.',
							'sortcapy'
						) }
						{ item.error_code && (
							<>
								{ ' ' }
								<code className="sc:text-xs">
									{ item.error_code }
								</code>
							</>
						) }
					</p>
				) : (
					<>
						<p className="sc:m-0 sc:text-sm">
							{ sprintf(
								/* translators: 1: category, 2: confidence, like 99%. */
								__(
									'SortCapy chose “%1$s” and is %2$s sure.',
									'sortcapy'
								),
								item.label_name ?? item.label,
								formatPercent( item.confidence )
							) }{ ' ' }
							{ source &&
								category &&
								thresholdText(
									item,
									source.review_floor,
									category.auto_threshold
								) }
						</p>
						{ source && category && (
							<Scale
								confidence={ item.confidence }
								floor={ source.review_floor }
								auto={ category.auto_threshold }
							/>
						) }
						{ category?.description && (
							<p className="sc:m-0 sc:text-xs sc:text-muted-foreground">
								{ sprintf(
									/* translators: 1: category, 2: its description. */
									__( '“%1$s” means: %2$s', 'sortcapy' ),
									category.label,
									category.description
								) }
							</p>
						) }
					</>
				) }
				{ item.answer && item.answer !== item.label && (
					<p className="sc:m-0 sc:text-sm">
						{ sprintf(
							/* translators: %s: category. */
							__( 'It was corrected to “%s”.', 'sortcapy' ),
							item.answer_name || item.answer
						) }
					</p>
				) }
				<p className="sc:m-0 sc:text-xs sc:text-muted-foreground">
					{ [
						formatDateTime( item.created_at ),
						item.model,
						formatCost( item.cost_nanos ),
					]
						.filter( Boolean )
						.join( ' · ' ) }
				</p>
			</section>

			<div className="sc:flex sc:flex-wrap sc:gap-2">
				{ blocked && (
					<NotSpamButton
						categories={ notSpam( categories ) }
						disabled={ locked }
						className="sc:max-sm:h-11"
						onChoose={ choose }
					/>
				) }
				{ ! blocked && isWaiting( item ) && item.label !== null && (
					<Button
						type="button"
						size="sm"
						disabled={ locked }
						className="sc:max-sm:h-11"
						title={ category?.action_label }
						onClick={ () => run( 'confirm', [ item ] ) }
					>
						<Check aria-hidden="true" />
						{ item.label_name ?? item.label }
					</Button>
				) }
				{ ! blocked && (
					<CategoryMenu
						categories={ others }
						disabled={ locked }
						className="sc:max-sm:h-11"
						onChoose={ choose }
					>
						{ __( 'Other category', 'sortcapy' ) }
					</CategoryMenu>
				) }
				{ item.object?.url && (
					<Button
						asChild
						size="sm"
						variant="outline"
						className="sc:max-sm:h-11"
					>
						<a href={ item.object.url }>
							<ExternalLink aria-hidden="true" />
							{ __( 'Open the item', 'sortcapy' ) }
						</a>
					</Button>
				) }
			</div>
		</>
	);
}
