/**
 * External dependencies
 */
import {
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
	type ReactNode,
} from 'react';
import { CircleAlert } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { DecisionItem, QueueQuery, ReviewAction } from '@/api/review';
import { LoadError, Loading } from '@/components/Page';
import { Pager } from '@/components/Pager';
import { Illustration } from '@/components/brand/Illustration';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
	Card,
	CardAction,
	CardDescription,
	CardHeader,
	CardTitle,
} from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { TooltipProvider } from '@/components/ui/tooltip';
import { useReviewActions } from '@/hooks/useReviewActions';
import { useReviewQueue } from '@/hooks/useReviewQueue';
import { setUrlParams, urlParam } from '@/lib/url';
import { cn } from '@/lib/utils';
import { categoriesOf } from './describe';
import { categoryOptions, FilterSelect, SourceFilter } from './Filters';
import { ReviewItem } from './ReviewItem';
import { SelectionBar } from './SelectionBar';
import { useListKeys } from './useListKeys';
import { WhyPanel } from './WhyPanel';

const PAGE_SIZE = 20;

/** Choice of the category filter for the items the model did not answer. */
const NO_ANSWER = 'no-answer';

type Order = NonNullable< QueueQuery[ 'order' ] >;

interface QueueFilters {
	source: string;
	label: string;
	order: Order;
}

/**
 * The list of the "To review" and "Blocked spam" tabs: one item after the
 * other, each with its answers. An answered item leaves at once and the
 * keyboard moves on to the next one.
 *
 * @param root0
 * @param root0.blocked   Lists the spam blocked with confidence instead.
 * @param root0.onWaiting Called with the number of items waiting.
 * @param root0.emptyLink Button of the empty state.
 */
export function QueueTab( {
	blocked = false,
	onWaiting,
	emptyLink,
}: {
	blocked?: boolean;
	onWaiting: ( count: number ) => void;
	emptyLink?: ReactNode;
} ) {
	const defaultOrder: Order = blocked ? 'desc' : 'asc';
	const [ filters, setFilters ] = useState< QueueFilters >( () => ( {
		source: urlParam( 'source' ),
		label: blocked ? '' : urlParam( 'label' ),
		order: defaultOrder,
	} ) );
	const [ page, setPage ] = useState( 1 );
	const [ selected, setSelected ] = useState< number[] >( [] );
	const [ details, setDetails ] = useState< DecisionItem | null >( null );
	// Answered items, hidden until the server's next answer.
	const [ gone, setGone ] = useState< number[] >( [] );
	const list = useRef< HTMLUListElement >( null );
	const empty = useRef< HTMLDivElement >( null );
	// Position to focus once the answered item has left, or null.
	const next = useRef< number | null >( null );

	let status: QueueQuery[ 'status' ] = '';
	if ( blocked ) {
		status = 'blocked';
	} else if ( filters.label === NO_ANSWER ) {
		status = 'error';
	}
	const { state, reload } = useReviewQueue( {
		page,
		per_page: PAGE_SIZE,
		source: filters.source,
		status,
		label: filters.label === NO_ANSWER ? '' : filters.label,
		order: filters.order,
	} );
	const data = state.data;
	const items = useMemo(
		() =>
			( data?.items ?? [] ).filter(
				( item ) => ! gone.includes( item.id )
			),
		[ data, gone ]
	);
	const sources = useMemo( () => data?.sources ?? [], [ data ] );
	const chosen = items.filter( ( item ) => selected.includes( item.id ) );

	useEffect( () => {
		if ( state.status === 'success' ) {
			setGone( [] );
			onWaiting( state.data.waiting );
			// The last page empties once its items are reviewed.
			setPage( ( current ) =>
				Math.min( current, Math.max( state.data.total_pages, 1 ) )
			);
		}
	}, [ state, onWaiting ] );

	const shown = useRef< DecisionItem[] >( [] );
	shown.current = items;
	const onDone = useCallback(
		( action: ReviewAction, ids: number[] ) => {
			const first = shown.current.findIndex( ( item ) =>
				ids.includes( item.id )
			);
			next.current = first === -1 ? null : first;
			setSelected( [] );
			// An item to check again stays until its new answer.
			if ( action !== 'reclassify' ) {
				setGone( ids );
			}
			reload();
		},
		[ reload ]
	);
	const { busy, failure, run } = useReviewActions( onDone );

	useEffect( () => {
		if ( next.current === null ) {
			return;
		}
		const rows =
			list.current?.querySelectorAll< HTMLElement >(
				'[data-review-item]'
			);
		const target = rows?.length
			? rows[ Math.min( next.current, rows.length - 1 ) ]
			: empty.current;
		if ( target ) {
			next.current = null;
			target.focus();
		}
	}, [ items, state ] );

	// Back on this browser tab: someone else may have answered meanwhile.
	const idle = ! busy && selected.length === 0 && details === null;
	useEffect( () => {
		const onVisible = () => {
			if ( idle && document.visibilityState === 'visible' ) {
				reload();
			}
		};
		document.addEventListener( 'visibilitychange', onVisible );
		return () =>
			document.removeEventListener( 'visibilitychange', onVisible );
	}, [ idle, reload ] );

	useListKeys(
		list,
		useCallback(
			( id: number ) => {
				const item = shown.current.find( ( entry ) => entry.id === id );
				if ( ! item || busy ) {
					return;
				}
				if ( blocked || item.label === null || ! item.can_review ) {
					setDetails( item );
				} else {
					run( 'confirm', [ item ] );
				}
			},
			[ blocked, busy, run ]
		)
	);

	const change = ( values: Partial< QueueFilters > ) => {
		const updated = { ...filters, ...values };
		// A category of another integration would match nothing.
		if (
			values.source &&
			updated.label !== NO_ANSWER &&
			! categoriesOf( sources, values.source ).some(
				( category ) => category.id === updated.label
			)
		) {
			updated.label = '';
		}
		setFilters( updated );
		setPage( 1 );
		setSelected( [] );
		setUrlParams( { source: updated.source, label: updated.label } );
	};
	const filtered = filters.source !== '' || filters.label !== '';
	const total = Math.max( ( data?.total ?? 0 ) - gone.length, 0 );
	const allSelected = items.length > 0 && chosen.length === items.length;

	let content: ReactNode;
	if ( state.status === 'error' ) {
		content = (
			<LoadError
				title={ __( 'The items could not be loaded', 'sortcapy' ) }
				message={ state.message }
				onRetry={ reload }
			/>
		);
	} else if ( ! data || ( items.length === 0 && total > 0 ) ) {
		content = (
			<Loading
				label={ __( 'Loading the items…', 'sortcapy' ) }
				rows={ 4 }
				className="sc:h-22"
			/>
		);
	} else if ( items.length === 0 ) {
		content = (
			<div ref={ empty } tabIndex={ -1 } className="sc:outline-none">
				{ filtered ? (
					<Card>
						<CardHeader>
							<CardTitle>
								{ __(
									'No item matches these filters.',
									'sortcapy'
								) }
							</CardTitle>
							<div className="sc:pt-2">
								<Button
									size="sm"
									variant="outline"
									onClick={ () =>
										change( { source: '', label: '' } )
									}
								>
									{ __( 'Clear the filters', 'sortcapy' ) }
								</Button>
							</div>
						</CardHeader>
					</Card>
				) : (
					<EmptyQueue blocked={ blocked } link={ emptyLink } />
				) }
			</div>
		);
	} else {
		content = (
			<>
				<div className="sc:rounded-xl sc:border sc:bg-card sc:shadow-sm">
					<div className="sc:flex sc:min-h-11 sc:flex-wrap sc:items-center sc:justify-between sc:gap-x-4 sc:gap-y-1 sc:rounded-t-xl sc:border-b sc:bg-muted sc:px-4 sc:py-2 sc:text-xs sc:text-muted-foreground">
						<span className="sc:flex sc:items-center sc:gap-4">
							<span className="sc:-m-1 sc:flex sc:p-1">
								<Checkbox
									checked={
										allSelected ||
										( chosen.length > 0 && 'indeterminate' )
									}
									onCheckedChange={ ( value ) =>
										setSelected(
											value === true
												? items.map(
														( item ) => item.id
													)
												: []
										)
									}
									aria-label={ __(
										'Select all the items of this page',
										'sortcapy'
									) }
								/>
							</span>
							{ sprintf(
								/* translators: %d: number of items. */
								_n( '%d item', '%d items', total, 'sortcapy' ),
								total
							) }
						</span>
						<span className="sc:max-sm:hidden">
							{ blocked
								? __(
										'J / K: move · Enter: details',
										'sortcapy'
									)
								: __(
										'J / K: move · Enter: accept',
										'sortcapy'
									) }
						</span>
					</div>
					<ul
						ref={ list }
						data-sortcapy-list=""
						className={ cn(
							'sc:m-0 sc:list-none sc:p-0 sc:transition-opacity',
							state.status === 'loading' &&
								gone.length === 0 &&
								'sc:opacity-60'
						) }
						aria-label={
							blocked
								? __( 'Blocked spam', 'sortcapy' )
								: __( 'Items to review', 'sortcapy' )
						}
						aria-busy={ state.status === 'loading' }
					>
						{ items.map( ( item ) => (
							<ReviewItem
								key={ item.id }
								item={ item }
								blocked={ blocked }
								categories={ categoriesOf(
									sources,
									item.source
								) }
								selected={ selected.includes( item.id ) }
								busy={ busy }
								onSelect={ ( value ) =>
									setSelected( ( current ) =>
										value
											? [ ...current, item.id ]
											: current.filter(
													( id ) => id !== item.id
												)
									)
								}
								onDetails={ () => setDetails( item ) }
								run={ run }
							/>
						) ) }
					</ul>
				</div>
				{ data.total_pages > 1 && (
					<div className="sc:flex sc:justify-end">
						<Pager
							page={ page }
							pages={ data.total_pages }
							onPrevious={ () => {
								setPage( page - 1 );
								setSelected( [] );
							} }
							onNext={ () => {
								setPage( page + 1 );
								setSelected( [] );
							} }
						/>
					</div>
				) }
			</>
		);
	}

	const orders: Array< { value: Order; label: string } > = [
		{ value: 'asc', label: __( 'Oldest first', 'sortcapy' ) },
		{ value: 'desc', label: __( 'Newest first', 'sortcapy' ) },
		{ value: 'least_sure', label: __( 'Least sure first', 'sortcapy' ) },
	];

	return (
		<TooltipProvider delayDuration={ 300 }>
			<div className="sc:flex sc:flex-col sc:gap-4">
				{ failure && (
					<Alert
						variant="destructive"
						data-testid="sortcapy-review-notice"
					>
						<CircleAlert aria-hidden="true" />
						<AlertTitle>{ failure.text }</AlertTitle>
						{ failure.detail && (
							<AlertDescription>
								{ failure.detail }
							</AlertDescription>
						) }
					</Alert>
				) }
				{ chosen.length > 0 ? (
					<SelectionBar
						items={ chosen }
						sources={ sources }
						blocked={ blocked }
						busy={ busy }
						run={ run }
						onClear={ () => setSelected( [] ) }
					/>
				) : (
					<div className="sc:flex sc:min-h-15 sc:flex-wrap sc:items-end sc:gap-3 sc:max-sm:grid sc:max-sm:grid-cols-2">
						<SourceFilter
							sources={ sources }
							value={ filters.source }
							onChange={ ( source ) => change( { source } ) }
						/>
						{ ! blocked && (
							<FilterSelect
								label={ __( 'Category', 'sortcapy' ) }
								all={ __( 'All categories', 'sortcapy' ) }
								value={ filters.label }
								options={ [
									...categoryOptions(
										sources,
										filters.source
									),
									{
										value: NO_ANSWER,
										label: __( 'No answer', 'sortcapy' ),
									},
								] }
								testId="sortcapy-review-category"
								onChange={ ( label ) => change( { label } ) }
							/>
						) }
						<FilterSelect
							label={ __( 'Order', 'sortcapy' ) }
							value={ filters.order }
							options={ orders }
							onChange={ ( order ) =>
								change( { order: order as Order } )
							}
						/>
					</div>
				) }
				{ content }
			</div>
			<WhyPanel
				item={ details }
				sources={ sources }
				busy={ busy }
				run={ run }
				onClose={ () => setDetails( null ) }
			/>
		</TooltipProvider>
	);
}

function EmptyQueue( {
	blocked,
	link,
}: {
	blocked: boolean;
	link?: ReactNode;
} ) {
	return (
		<Card data-testid="sortcapy-review-empty">
			<CardHeader>
				<CardTitle className="sc:text-lg">
					{ blocked
						? __( 'No blocked spam', 'sortcapy' )
						: __( 'Nothing to review', 'sortcapy' ) }
				</CardTitle>
				<CardDescription>
					{ blocked
						? __(
								'What SortCapy blocks on its own is listed here, so that you can bring back a real message.',
								'sortcapy'
							)
						: __(
								'Every item was sorted with enough confidence. Items the model is unsure about, or that arrive during an outage, will wait here.',
								'sortcapy'
							) }
				</CardDescription>
				{ link && <div className="sc:pt-2">{ link }</div> }
				<CardAction>
					<Illustration
						name="review-empty"
						className="sc:-my-4 sc:size-28"
					/>
				</CardAction>
			</CardHeader>
		</Card>
	);
}
