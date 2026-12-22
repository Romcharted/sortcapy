/**
 * External dependencies
 */
import { useEffect, useMemo, useState } from 'react';
import type { ColumnDef, PaginationState } from '@tanstack/react-table';
import {
	Check,
	CircleAlert,
	CircleCheck,
	ExternalLink,
	Loader2,
	PencilLine,
	RefreshCw,
} from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	review,
	type DecisionItem,
	type ReviewAction,
	type ReviewQueue,
	type ReviewResult,
	type ReviewSource,
} from '@/api/review';
import { ConfidencePill } from '@/components/ConfidencePill';
import { DataTable } from '@/components/DataTable';
import {
	Illustration,
	WithIllustration,
} from '@/components/brand/Illustration';
import { ScreenTitle } from '@/components/brand/ScreenTitle';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
	Card,
	CardAction,
	CardDescription,
	CardHeader,
	CardTitle,
} from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import {
	Select,
	SelectContent,
	SelectItem,
	SelectTrigger,
	SelectValue,
} from '@/components/ui/select';
import { useReviewQueue } from '@/hooks/useReviewQueue';
import { errorMessage } from '@/lib/errors';
import { formatAge, formatDateTime } from '@/lib/format';
import { CorrectDialog } from './review/CorrectDialog';

const ALL = 'all';
const PAGE_SIZE = 20;

type StatusFilter = typeof ALL | 'pending_review' | 'error' | 'blocked';

type Notice =
	| { kind: 'success'; text: string; detail?: string }
	| { kind: 'error'; text: string; detail?: string };

/**
 * Readable result of a review action.
 *
 * @param action Action applied.
 * @param result Server answer.
 */
export function resultNotice(
	action: ReviewAction,
	result: ReviewResult
): Notice {
	const failure = result.results.find( ( entry ) => ! entry.ok );
	if ( result.done === 0 ) {
		return {
			kind: 'error',
			text: __( 'Nothing was changed.', 'sortcapy' ),
			detail: failure?.message ?? undefined,
		};
	}
	let text: string;
	if ( action === 'confirm' ) {
		text = sprintf(
			/* translators: %d: number of items. */
			_n(
				'%d label confirmed.',
				'%d labels confirmed.',
				result.done,
				'sortcapy'
			),
			result.done
		);
	} else if ( action === 'correct' ) {
		text = sprintf(
			/* translators: %d: number of items. */
			_n(
				'%d label corrected.',
				'%d labels corrected.',
				result.done,
				'sortcapy'
			),
			result.done
		);
	} else {
		text = sprintf(
			/* translators: %d: number of items. */
			_n(
				'%d item queued to be checked again.',
				'%d items queued to be checked again.',
				result.done,
				'sortcapy'
			),
			result.done
		);
	}
	return {
		kind: 'success',
		text,
		detail:
			result.failed > 0
				? sprintf(
						/* translators: 1: number of items, 2: reason. */
						_n(
							'%1$d item could not be reviewed: %2$s',
							'%1$d items could not be reviewed: %2$s',
							result.failed,
							'sortcapy'
						),
						result.failed,
						failure?.message ?? ''
					)
				: undefined,
	};
}

function statusBadge( item: DecisionItem ) {
	if ( item.status === 'error' ) {
		return (
			<Badge variant="destructive" data-status="error">
				<CircleAlert aria-hidden="true" />
				{ __( 'No answer', 'sortcapy' ) }
			</Badge>
		);
	}
	// Source API 1.7: the Source asked for a human (a risky order).
	if ( item.applied_action === 'review' ) {
		return (
			<Badge variant="outline" data-status="review">
				{ __( 'Flagged for a check', 'sortcapy' ) }
			</Badge>
		);
	}
	if ( item.status === 'auto' ) {
		return (
			<Badge variant="outline" data-status="auto">
				{ __( 'Blocked as spam', 'sortcapy' ) }
			</Badge>
		);
	}
	return (
		<Badge variant="secondary" data-status={ item.status }>
			{ __( 'Low confidence', 'sortcapy' ) }
		</Badge>
	);
}

function ItemCell( { item }: { item: DecisionItem } ) {
	const object = item.object;
	let fallback: string = __( 'This item no longer exists.', 'sortcapy' );
	if ( ! item.can_review ) {
		fallback = __( 'You are not allowed to see this item.', 'sortcapy' );
	}
	return (
		<div className="sc:flex sc:max-w-md sc:flex-col sc:gap-1 sc:whitespace-normal">
			<span className="sc:text-xs sc:text-muted-foreground">
				{ object?.title
					? sprintf(
							/* translators: 1: source name, 2: what the item is attached to (post title). */
							__( '%1$s · %2$s', 'sortcapy' ),
							item.source_label,
							object.title
						)
					: sprintf(
							/* translators: 1: source name, 2: object identifier. */
							__( '%1$s · #%2$d', 'sortcapy' ),
							item.source_label,
							item.object_id
						) }
			</span>
			{ object ? (
				<p className="sc:line-clamp-3 sc:text-sm">{ object.excerpt }</p>
			) : (
				<p className="sc:text-sm sc:text-muted-foreground sc:italic">
					{ fallback }
				</p>
			) }
			{ object && (
				<span className="sc:flex sc:flex-wrap sc:items-center sc:gap-x-2 sc:text-xs sc:text-muted-foreground">
					{ object.author && <span>{ object.author }</span> }
					{ object.state && <span>{ object.state }</span> }
					{ object.url && (
						<a
							href={ object.url }
							className="sc:inline-flex sc:items-center sc:gap-1 sc:text-primary sc:underline-offset-4 sc:hover:underline"
						>
							{ __( 'Edit', 'sortcapy' ) }
							<ExternalLink
								className="sc:size-3"
								aria-hidden="true"
							/>
						</a>
					) }
				</span>
			) }
		</div>
	);
}

/**
 * SortCapy > Review: every decision waiting for a human, from every Source,
 * paginated and filtered on the server. Confirming or correcting applies the
 * category's action and records a feedback row.
 */
export function ReviewScreen() {
	const [ source, setSource ] = useState< string >( ALL );
	const [ status, setStatus ] = useState< StatusFilter >( ALL );
	const [ pagination, setPagination ] = useState< PaginationState >( {
		pageIndex: 0,
		pageSize: PAGE_SIZE,
	} );
	const [ selected, setSelected ] = useState< DecisionItem[] >( [] );
	const [ tableKey, setTableKey ] = useState( 0 );
	const [ busy, setBusy ] = useState( false );
	const [ notice, setNotice ] = useState< Notice | null >( null );
	const [ correcting, setCorrecting ] = useState< DecisionItem | null >(
		null
	);
	const [ bulkLabel, setBulkLabel ] = useState( '' );

	const { state, reload } = useReviewQueue( {
		page: pagination.pageIndex + 1,
		per_page: pagination.pageSize,
		source: source === ALL ? '' : source,
		status: status === ALL ? '' : status,
	} );
	const data: ReviewQueue | undefined = state.data;

	// A selection only covers the rows on screen: start again on every page
	// or filter change (TanStack cannot resolve rows of another page).
	useEffect( () => {
		setSelected( [] );
		setTableKey( ( key ) => key + 1 );
	}, [ pagination.pageIndex, pagination.pageSize, source, status ] );

	// The last page empties once its items are reviewed: show the one before.
	const lastPage =
		state.status === 'success'
			? Math.max( state.data.total_pages - 1, 0 )
			: null;
	useEffect( () => {
		if ( lastPage !== null ) {
			setPagination( ( current ) =>
				current.pageIndex > lastPage
					? { ...current, pageIndex: lastPage }
					: current
			);
		}
	}, [ lastPage ] );

	const sources = useMemo< ReviewSource[] >(
		() => data?.sources ?? [],
		[ data ]
	);
	const categoriesOf = useMemo(
		() => ( id: string ) =>
			sources.find( ( item ) => item.id === id )?.categories ?? [],
		[ sources ]
	);

	const selectedSources = Array.from(
		new Set( selected.map( ( item ) => item.source ) )
	);
	const bulkCategories =
		selectedSources.length === 1
			? categoriesOf( selectedSources[ 0 ] ?? '' )
			: [];

	async function run(
		action: ReviewAction,
		items: DecisionItem[],
		label?: string
	) {
		setBusy( true );
		setNotice( null );
		try {
			const result = await review(
				action,
				items.map( ( item ) => item.id ),
				label
			);
			setNotice( resultNotice( action, result ) );
			setCorrecting( null );
			setSelected( [] );
			setBulkLabel( '' );
			setTableKey( ( key ) => key + 1 );
			reload();
		} catch ( error ) {
			setNotice( {
				kind: 'error',
				text: errorMessage(
					error,
					__( 'The review could not be saved.', 'sortcapy' )
				),
			} );
		} finally {
			setBusy( false );
		}
	}

	const columns = useMemo< ColumnDef< DecisionItem >[] >(
		() => [
			{
				id: 'item',
				header: __( 'Item', 'sortcapy' ),
				cell: ( { row } ) => <ItemCell item={ row.original } />,
			},
			{
				id: 'label',
				header: __( 'Model chose', 'sortcapy' ),
				cell: ( { row } ) => (
					<div className="sc:flex sc:flex-col sc:items-start sc:gap-1">
						<span className="sc:font-medium">
							{ row.original.label_name ??
								row.original.label ??
								'—' }
						</span>
						<ConfidencePill
							confidence={ row.original.confidence }
						/>
						{ ( row.original.images_sent ?? 0 ) > 0 && (
							<span
								className="sc:text-xs sc:text-muted-foreground"
								data-testid="sortcapy-images-sent"
							>
								{ sprintf(
									/* translators: %s: number of images. */
									_n(
										'Read with %s image',
										'Read with %s images',
										row.original.images_sent ?? 0,
										'sortcapy'
									),
									String( row.original.images_sent ?? 0 )
								) }
							</span>
						) }
					</div>
				),
			},
			{
				id: 'status',
				header: __( 'Why', 'sortcapy' ),
				cell: ( { row } ) => statusBadge( row.original ),
			},
			{
				id: 'received',
				header: __( 'Waiting for', 'sortcapy' ),
				cell: ( { row } ) => (
					<time
						dateTime={ row.original.created_at }
						title={ formatDateTime( row.original.created_at ) }
						className="sc:text-sm sc:whitespace-nowrap"
					>
						{ formatAge( row.original.created_at ) }
					</time>
				),
			},
			{
				id: 'actions',
				header: () => (
					<span className="sc:sr-only">
						{ __( 'Actions', 'sortcapy' ) }
					</span>
				),
				cell: ( { row } ) => {
					const item = row.original;
					const name = item.object?.title ?? `#${ item.object_id }`;
					return (
						<div className="sc:flex sc:flex-wrap sc:justify-end sc:gap-2">
							{ item.label !== null && (
								<Button
									size="sm"
									disabled={ busy || ! item.can_review }
									onClick={ () => run( 'confirm', [ item ] ) }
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
									{ __( 'Confirm', 'sortcapy' ) }
								</Button>
							) }
							<Button
								size="sm"
								variant="outline"
								disabled={ busy || ! item.can_review }
								onClick={ () => setCorrecting( item ) }
								aria-label={ sprintf(
									/* translators: %s: item. */
									__( 'Correct %s', 'sortcapy' ),
									name
								) }
							>
								<PencilLine aria-hidden="true" />
								{ __( 'Correct', 'sortcapy' ) }
							</Button>
							<Button
								size="sm"
								variant="ghost"
								disabled={ busy || ! item.can_review }
								onClick={ () => run( 'reclassify', [ item ] ) }
								aria-label={ sprintf(
									/* translators: %s: item. */
									__( 'Check %s again', 'sortcapy' ),
									name
								) }
							>
								<RefreshCw aria-hidden="true" />
							</Button>
						</div>
					);
				},
			},
		],
		// eslint-disable-next-line react-hooks/exhaustive-deps -- run() only uses setters and reload.
		[ busy ]
	);

	const filtered = source !== ALL || status !== ALL;
	const empty =
		state.status === 'success' && state.data.total === 0 && ! filtered;

	return (
		<div className="sc:flex sc:max-w-6xl sc:flex-col sc:gap-6 sc:py-4">
			<header className="sc:flex sc:flex-col sc:gap-1">
				<ScreenTitle>{ __( 'Review', 'sortcapy' ) }</ScreenTitle>
				<p className="sc:text-sm sc:text-muted-foreground">
					{ __(
						'Items SortCapy could not sort on its own, from every source: the model was not confident enough, or could not be reached. Confirm or correct them: the action of the category is applied, and every answer is recorded to measure the model.',
						'sortcapy'
					) }
				</p>
			</header>

			{ notice && (
				<WithIllustration
					name={ notice.kind === 'error' ? 'api-error' : 'success' }
				>
					<Alert
						variant={
							notice.kind === 'error' ? 'destructive' : 'default'
						}
						data-testid="sortcapy-review-notice"
					>
						{ notice.kind === 'error' ? (
							<CircleAlert aria-hidden="true" />
						) : (
							<CircleCheck aria-hidden="true" />
						) }
						<AlertTitle>{ notice.text }</AlertTitle>
						{ notice.detail && (
							<AlertDescription>
								{ notice.detail }
							</AlertDescription>
						) }
					</Alert>
				</WithIllustration>
			) }

			{ state.status === 'error' && (
				<WithIllustration name="api-error">
					<Alert variant="destructive">
						<CircleAlert aria-hidden="true" />
						<AlertTitle>
							{ __(
								'The queue could not be loaded',
								'sortcapy'
							) }
						</AlertTitle>
						<AlertDescription>
							<p>{ state.message }</p>
							<Button
								size="sm"
								variant="outline"
								onClick={ reload }
							>
								{ __( 'Try again', 'sortcapy' ) }
							</Button>
						</AlertDescription>
					</Alert>
				</WithIllustration>
			) }

			{ empty ? (
				<Card data-testid="sortcapy-review-empty">
					<CardHeader>
						<CardTitle className="sc:text-lg">
							{ __( 'Nothing to review', 'sortcapy' ) }
						</CardTitle>
						<CardDescription>
							{ __(
								'Every item was sorted with enough confidence. Items the model is unsure about, or that arrive during an outage, will wait here.',
								'sortcapy'
							) }
						</CardDescription>
						<div className="sc:pt-2">
							<Button
								size="sm"
								variant="outline"
								onClick={ () => setStatus( 'blocked' ) }
							>
								{ __(
									'See the spam blocked with confidence',
									'sortcapy'
								) }
							</Button>
						</div>
						<CardAction>
							<Illustration
								name="review-empty"
								className="sc:-my-4 sc:size-28"
							/>
						</CardAction>
					</CardHeader>
				</Card>
			) : (
				<section
					className="sc:flex sc:flex-col sc:gap-3"
					aria-label={ __( 'Review queue', 'sortcapy' ) }
				>
					<div className="sc:flex sc:flex-wrap sc:items-end sc:gap-4">
						<div className="sc:flex sc:flex-col sc:gap-1.5">
							<Label htmlFor="sortcapy-review-source">
								{ __( 'Source', 'sortcapy' ) }
							</Label>
							<Select
								value={ source }
								onValueChange={ ( value ) => {
									setSource( value );
									setPagination( ( p ) => ( {
										...p,
										pageIndex: 0,
									} ) );
								} }
							>
								<SelectTrigger
									id="sortcapy-review-source"
									className="sc:w-56"
								>
									<SelectValue />
								</SelectTrigger>
								<SelectContent>
									<SelectItem value={ ALL }>
										{ __( 'All sources', 'sortcapy' ) }
									</SelectItem>
									{ sources.map( ( item ) => (
										<SelectItem
											key={ item.id }
											value={ item.id }
										>
											{ item.label }
										</SelectItem>
									) ) }
								</SelectContent>
							</Select>
						</div>
						<div className="sc:flex sc:flex-col sc:gap-1.5">
							<Label htmlFor="sortcapy-review-status">
								{ __( 'Reason', 'sortcapy' ) }
							</Label>
							<Select
								value={ status }
								onValueChange={ ( value ) => {
									setStatus( value as StatusFilter );
									setPagination( ( p ) => ( {
										...p,
										pageIndex: 0,
									} ) );
								} }
							>
								<SelectTrigger
									id="sortcapy-review-status"
									className="sc:w-56"
								>
									<SelectValue />
								</SelectTrigger>
								<SelectContent>
									<SelectItem value={ ALL }>
										{ __(
											'Everything waiting',
											'sortcapy'
										) }
									</SelectItem>
									<SelectItem value="pending_review">
										{ __( 'Low confidence', 'sortcapy' ) }
									</SelectItem>
									<SelectItem value="error">
										{ __( 'No answer', 'sortcapy' ) }
									</SelectItem>
									<SelectItem value="blocked">
										{ __( 'Blocked as spam', 'sortcapy' ) }
									</SelectItem>
								</SelectContent>
							</Select>
						</div>
						{ state.status === 'loading' && (
							<Loader2
								className="sc:mb-2 sc:size-4 sc:animate-spin sc:text-muted-foreground"
								aria-label={ __( 'Loading…', 'sortcapy' ) }
							/>
						) }
					</div>

					{ selected.length > 0 && (
						<div
							className="sc:flex sc:flex-wrap sc:items-center sc:gap-2 sc:rounded-md sc:border sc:bg-muted sc:p-2"
							role="toolbar"
							aria-label={ __( 'Bulk actions', 'sortcapy' ) }
						>
							<span className="sc:px-2 sc:text-sm">
								{ sprintf(
									/* translators: %d: number of selected items. */
									_n(
										'%d selected',
										'%d selected',
										selected.length,
										'sortcapy'
									),
									selected.length
								) }
							</span>
							<Button
								size="sm"
								disabled={
									busy ||
									selected.some(
										( item ) => item.label === null
									)
								}
								onClick={ () => run( 'confirm', selected ) }
							>
								<Check aria-hidden="true" />
								{ __( 'Confirm', 'sortcapy' ) }
							</Button>
							<Select
								value={ bulkLabel }
								onValueChange={ setBulkLabel }
								disabled={ busy || bulkCategories.length === 0 }
							>
								<SelectTrigger
									className="sc:w-48"
									aria-label={ __(
										'New category',
										'sortcapy'
									) }
								>
									<SelectValue
										placeholder={
											bulkCategories.length === 0
												? __(
														'One source at a time',
														'sortcapy'
													)
												: __(
														'Change category to…',
														'sortcapy'
													)
										}
									/>
								</SelectTrigger>
								<SelectContent>
									{ bulkCategories.map( ( category ) => (
										<SelectItem
											key={ category.id }
											value={ category.id }
										>
											{ category.label }
										</SelectItem>
									) ) }
								</SelectContent>
							</Select>
							<Button
								size="sm"
								variant="outline"
								disabled={ busy || ! bulkLabel }
								onClick={ () =>
									run( 'correct', selected, bulkLabel )
								}
							>
								{ __( 'Apply', 'sortcapy' ) }
							</Button>
							<Button
								size="sm"
								variant="ghost"
								disabled={ busy }
								onClick={ () => run( 'reclassify', selected ) }
							>
								<RefreshCw aria-hidden="true" />
								{ __( 'Check again', 'sortcapy' ) }
							</Button>
						</div>
					) }

					<DataTable
						key={ tableKey }
						label={ __( 'Review queue', 'sortcapy' ) }
						columns={ columns }
						data={ data?.items ?? [] }
						getRowId={ ( row ) => String( row.id ) }
						enableRowSelection
						onRowSelectionChange={ setSelected }
						manualPagination
						pagination={ pagination }
						onPaginationChange={ setPagination }
						rowCount={ data?.total ?? 0 }
						emptyMessage={
							state.status === 'loading' && ! data
								? __( 'Loading…', 'sortcapy' )
								: __(
										'No item matches these filters.',
										'sortcapy'
									)
						}
					/>
				</section>
			) }

			<CorrectDialog
				item={ correcting }
				categories={
					correcting ? categoriesOf( correcting.source ) : []
				}
				busy={ busy }
				onClose={ () => setCorrecting( null ) }
				onSubmit={ ( label ) => {
					if ( correcting ) {
						run( 'correct', [ correcting ], label );
					}
				} }
			/>
		</div>
	);
}
