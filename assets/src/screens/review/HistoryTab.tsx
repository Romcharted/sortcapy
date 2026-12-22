/**
 * External dependencies
 */
import {
	useCallback,
	useEffect,
	useMemo,
	useState,
	type ReactNode,
} from 'react';
import type { ColumnDef } from '@tanstack/react-table';
import { CircleAlert } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { DecisionItem, QueueQuery } from '@/api/review';
import { DataTable } from '@/components/DataTable';
import { LoadError, Loading } from '@/components/Page';
import { PeriodField, type Period } from '@/components/PeriodField';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { useReviewActions } from '@/hooks/useReviewActions';
import { useReviewQueue } from '@/hooks/useReviewQueue';
import { fromDay } from '@/lib/dates';
import { formatDateTime, formatPercent } from '@/lib/format';
import { setUrlParams, urlParam } from '@/lib/url';
import { cn } from '@/lib/utils';
import {
	categoriesOf,
	finalCategory,
	itemOrigin,
	itemText,
	outcomeText,
} from './describe';
import { categoryOptions, FilterSelect, SourceFilter } from './Filters';
import { WhyPanel } from './WhyPanel';

const PAGE_SIZE = 20;

const RESULTS = [ 'automatic', 'reviewed', 'queue' ] as const;

interface HistoryFilters {
	source: string;
	label: string;
	result: string;
	after: string;
	before: string;
}

const NO_FILTER: HistoryFilters = {
	source: '',
	label: '',
	result: '',
	after: '',
	before: '',
};

/** The filters named in the address, so that other pages can link to them. */
function initialFilters(): HistoryFilters {
	const day = ( name: string ) =>
		fromDay( urlParam( name ) ) ? urlParam( name ) : '';
	return {
		source: urlParam( 'source' ),
		label: urlParam( 'label' ),
		result:
			RESULTS.find( ( value ) => value === urlParam( 'result' ) ) ?? '',
		after: day( 'after' ),
		before: day( 'before' ),
	};
}

/**
 * Everything SortCapy sorted, newest first, with what was done. An item
 * opens the "Why?" panel, where its category can still be corrected.
 *
 * @param root0
 * @param root0.onWaiting Called with the number of items waiting.
 */
export function HistoryTab( {
	onWaiting,
}: {
	onWaiting: ( count: number ) => void;
} ) {
	const [ filters, setFilters ] = useState( initialFilters );
	const [ pagination, setPagination ] = useState( {
		pageIndex: 0,
		pageSize: PAGE_SIZE,
	} );
	const [ details, setDetails ] = useState< DecisionItem | null >( null );

	const { state, reload } = useReviewQueue( {
		view: 'history',
		page: pagination.pageIndex + 1,
		per_page: PAGE_SIZE,
		source: filters.source,
		status: filters.result as QueueQuery[ 'status' ],
		label: filters.label,
		after: filters.after,
		before: filters.before,
	} );
	const data = state.data;
	const sources = data?.sources ?? [];
	const { busy, failure, run } = useReviewActions(
		useCallback( () => reload(), [ reload ] )
	);

	useEffect( () => {
		if ( state.status === 'success' ) {
			onWaiting( state.data.waiting );
		}
	}, [ state, onWaiting ] );

	const change = ( values: Partial< HistoryFilters > ) => {
		const updated = { ...filters, ...values };
		if (
			values.source &&
			! categoriesOf( sources, values.source ).some(
				( category ) => category.id === updated.label
			)
		) {
			updated.label = '';
		}
		setFilters( updated );
		setPagination( { pageIndex: 0, pageSize: PAGE_SIZE } );
		setUrlParams( { ...updated } );
	};
	const filtered = Object.values( filters ).some( Boolean );

	const columns = useMemo< ColumnDef< DecisionItem >[] >(
		() => [
			{
				id: 'item',
				meta: { label: '' },
				header: __( 'Item', 'sortcapy' ),
				cell: ( { row } ) => {
					const { text, missing } = itemText( row.original );
					return (
						<div className="sc:flex sc:max-w-md sc:flex-col sc:gap-0.5 sc:whitespace-normal">
							<button
								type="button"
								className={ cn(
									'sc:line-clamp-2 sc:cursor-pointer sc:border-0 sc:bg-transparent sc:p-0 sc:text-left sc:text-sm sc:break-words sc:text-foreground sc:underline-offset-4 sc:outline-none sc:after:absolute sc:after:inset-0 sc:hover:underline sc:focus-visible:after:ring-2 sc:focus-visible:after:ring-ring sc:focus-visible:after:ring-inset',
									missing &&
										'sc:text-muted-foreground sc:italic'
								) }
								onClick={ () => setDetails( row.original ) }
							>
								{ text }
							</button>
							<span className="sc:text-xs sc:text-muted-foreground">
								{ itemOrigin( row.original ) }
							</span>
						</div>
					);
				},
			},
			{
				id: 'category',
				header: __( 'Category', 'sortcapy' ),
				cell: ( { row } ) => {
					const item = row.original;
					return (
						<div className="sc:flex sc:flex-col sc:whitespace-normal sc:max-sm:items-end">
							<span className="sc:font-medium">
								{ finalCategory( item ) }
							</span>
							{ item.answer && item.answer !== item.label && (
								<span className="sc:text-xs sc:text-muted-foreground">
									{ sprintf(
										/* translators: %s: category the model had chosen. */
										__( 'instead of %s', 'sortcapy' ),
										item.label_name ?? item.label ?? '—'
									) }
								</span>
							) }
						</div>
					);
				},
			},
			{
				id: 'confidence',
				meta: { align: 'right' },
				header: __( 'Confidence', 'sortcapy' ),
				cell: ( { row } ) => formatPercent( row.original.confidence ),
			},
			{
				id: 'outcome',
				header: __( 'Action', 'sortcapy' ),
				cell: ( { row } ) => (
					<span className="sc:whitespace-normal">
						{ outcomeText( row.original ) }
					</span>
				),
			},
			{
				id: 'when',
				header: __( 'When', 'sortcapy' ),
				cell: ( { row } ) => (
					<time
						dateTime={ row.original.created_at }
						className="sc:whitespace-nowrap"
					>
						{ formatDateTime( row.original.created_at ) }
					</time>
				),
			},
		],
		[]
	);

	const period: Period = { after: filters.after, before: filters.before };

	let content: ReactNode;
	if ( state.status === 'error' ) {
		content = (
			<LoadError
				title={ __( 'The history could not be loaded', 'sortcapy' ) }
				message={ state.message }
				onRetry={ reload }
			/>
		);
	} else if ( ! data ) {
		content = (
			<Loading
				label={ __( 'Loading the history…', 'sortcapy' ) }
				rows={ 5 }
				className="sc:h-14"
			/>
		);
	} else {
		content = (
			<DataTable
				label={ __( 'History', 'sortcapy' ) }
				columns={ columns }
				data={ data.items }
				getRowId={ ( row ) => String( row.id ) }
				rowClassName="sc:relative"
				manualPagination
				pagination={ pagination }
				onPaginationChange={ setPagination }
				rowCount={ data.total }
				emptyMessage={
					filtered
						? __( 'No item matches these filters.', 'sortcapy' )
						: __(
								'Nothing was sorted yet. Every item will be listed here.',
								'sortcapy'
							)
				}
			/>
		);
	}

	return (
		<div className="sc:flex sc:flex-col sc:gap-4">
			{ failure && (
				<Alert
					variant="destructive"
					data-testid="sortcapy-review-notice"
				>
					<CircleAlert aria-hidden="true" />
					<AlertTitle>{ failure.text }</AlertTitle>
					{ failure.detail && (
						<AlertDescription>{ failure.detail }</AlertDescription>
					) }
				</Alert>
			) }
			<div className="sc:flex sc:flex-wrap sc:items-end sc:gap-3 sc:max-sm:grid sc:max-sm:grid-cols-2">
				<SourceFilter
					sources={ sources }
					value={ filters.source }
					onChange={ ( source ) => change( { source } ) }
				/>
				<FilterSelect
					label={ __( 'Suggested category', 'sortcapy' ) }
					all={ __( 'All categories', 'sortcapy' ) }
					value={ filters.label }
					options={ categoryOptions( sources, filters.source ) }
					onChange={ ( label ) => change( { label } ) }
				/>
				<FilterSelect
					label={ __( 'Result', 'sortcapy' ) }
					all={ __( 'All results', 'sortcapy' ) }
					value={ filters.result }
					options={ [
						{
							value: 'automatic',
							label: __( 'Sorted by SortCapy', 'sortcapy' ),
						},
						{
							value: 'reviewed',
							label: __( 'Checked by a person', 'sortcapy' ),
						},
						{
							value: 'queue',
							label: __( 'Waiting for a check', 'sortcapy' ),
						},
					] }
					onChange={ ( result ) => change( { result } ) }
				/>
				<div className="sc:min-w-0">
					<PeriodField
						value={ period }
						onChange={ change }
						className="sc:min-w-52 sc:max-sm:w-full sc:max-sm:min-w-0"
					/>
				</div>
				{ filtered && (
					<Button
						type="button"
						variant="ghost"
						onClick={ () => change( NO_FILTER ) }
					>
						{ __( 'Clear the filters', 'sortcapy' ) }
					</Button>
				) }
			</div>
			{ content }
			<WhyPanel
				item={ details }
				sources={ sources }
				busy={ busy }
				run={ run }
				onClose={ () => setDetails( null ) }
			/>
		</div>
	);
}
