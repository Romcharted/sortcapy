/**
 * External dependencies
 */
import { useState } from 'react';

/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { StatsReport } from '@/api/stats';
import { Illustration } from '@/components/brand/Illustration';
import { LoadError, Page } from '@/components/Page';
import { Card } from '@/components/ui/card';
import { Skeleton } from '@/components/ui/skeleton';
import { useStats } from '@/hooks/useStats';
import { formatNumber } from '@/lib/format';
import { setUrlParams, urlParam } from '@/lib/url';
import { cn } from '@/lib/utils';
import { Attention } from './home/Attention';
import { Figures } from './home/Figures';
import { HealthNotice } from './home/HealthNotice';
import { LatestItems } from './home/LatestItems';
import { NotProtected } from './home/NotProtected';
import { PeriodPicker, PERIODS, type PeriodLength } from './home/PeriodPicker';
import { SetupCard } from './home/SetupCard';
import { Volumes } from './home/Volumes';

const DEFAULT_PERIOD: PeriodLength = 30;

function OverviewLoading() {
	return (
		<div
			role="status"
			className="sc:relative sc:flex sc:flex-col sc:gap-4"
			data-testid="sortcapy-loading"
		>
			<span className="sc:sr-only">
				{ __( 'Loading the statistics…', 'sortcapy' ) }
			</span>
			<Skeleton className="sc:h-18 sc:rounded-xl" />
			<div className="sc:grid sc:grid-cols-2 sc:gap-4 sc:lg:grid-cols-4">
				{ [ 0, 1, 2, 3 ].map( ( tile ) => (
					<Skeleton key={ tile } className="sc:h-28 sc:rounded-xl" />
				) ) }
			</div>
			<div className="sc:grid sc:gap-4 sc:lg:grid-cols-3">
				<Skeleton className="sc:h-64 sc:rounded-xl sc:lg:col-span-2" />
				<Skeleton className="sc:h-64 sc:rounded-xl" />
			</div>
		</div>
	);
}

/**
 * No item over the period.
 *
 * @param root0
 * @param root0.days Length of the period.
 */
function NothingSorted( { days }: { days: number } ) {
	return (
		<Card
			className="sc:flex-row sc:items-center sc:gap-5 sc:px-5 sc:py-4 sc:max-sm:px-4"
			data-testid="sortcapy-stats-empty"
		>
			<Illustration name="stats" className="sc:max-sm:size-16" />
			<div className="sc:flex sc:flex-col sc:gap-1">
				<h2 className="sc:text-base sc:font-semibold">
					{ sprintf(
						/* translators: %s: number of days. */
						_n(
							'Nothing sorted in the last %s day',
							'Nothing sorted in the last %s days',
							days,
							'sortcapy'
						),
						formatNumber( days )
					) }
				</h2>
				<p className="sc:text-muted-foreground">
					{ __(
						'New items are sorted as they arrive, once their integration is on. The figures appear here.',
						'sortcapy'
					) }
				</p>
			</div>
		</Card>
	);
}

/**
 * What the figures cover, and what they are compared with.
 *
 * @param days   Period chosen.
 * @param report Statistics, once loaded.
 */
function description( days: number, report?: StatsReport ): string {
	return report?.previous
		? sprintf(
				/* translators: 1: number of days. */
				__(
					'The last %1$s days, compared with the %1$s days before.',
					'sortcapy'
				),
				formatNumber( days )
			)
		: sprintf(
				/* translators: %s: number of days. */
				__( 'The last %s days.', 'sortcapy' ),
				formatNumber( days )
			);
}

/**
 * SortCapy > Overview: whether something waits for a person, what was
 * sorted over a period, and what is not protected yet. The period is in the
 * address. Without a key, only the way to the setup assistant.
 *
 * @param root0
 * @param root0.canManage Whether the user has manage_sortcapy (integrations, system status, setup).
 * @param root0.demo      Whether the figures are samples.
 */
export function HomeScreen( {
	canManage = true,
	demo = false,
}: {
	canManage?: boolean;
	demo?: boolean;
} ) {
	const [ days, setDays ] = useState< PeriodLength >(
		() =>
			PERIODS.find(
				( period ) => String( period ) === urlParam( 'days' )
			) ?? DEFAULT_PERIOD
	);
	const { state, reload } = useStats( days );
	const report = state.status === 'error' ? undefined : state.report;

	const choose = ( period: PeriodLength ) => {
		setUrlParams( {
			days: period === DEFAULT_PERIOD ? '' : String( period ),
		} );
		setDays( period );
	};

	if ( report && ! report.has_key ) {
		return (
			<Page title={ __( 'Overview', 'sortcapy' ) }>
				<SetupCard canManage={ canManage } />
			</Page>
		);
	}

	return (
		<Page
			title={ __( 'Overview', 'sortcapy' ) }
			description={ description( days, report ) }
			actions={ <PeriodPicker value={ days } onChange={ choose } /> }
		>
			{ state.status === 'error' && (
				<LoadError
					title={ __(
						'The statistics could not be loaded',
						'sortcapy'
					) }
					message={ state.message }
					onRetry={ reload }
				/>
			) }
			{ state.status === 'loading' && ! report && <OverviewLoading /> }
			{ canManage && state.status !== 'loading' && <HealthNotice /> }
			{ report && (
				<div
					className="sc:flex sc:flex-col sc:gap-4"
					aria-busy={ state.status === 'loading' }
					data-testid="sortcapy-overview"
				>
					<Attention queue={ report.queue } />
					<div
						className={ cn(
							'sc:flex sc:flex-col sc:gap-4 sc:transition-opacity',
							state.status === 'loading' && 'sc:opacity-60'
						) }
					>
						{ report.totals.decisions > 0 ? (
							<>
								<Figures report={ report } />
								<Volumes report={ report } />
							</>
						) : (
							<NothingSorted days={ report.period.days } />
						) }
					</div>
					<div className="sc:grid sc:gap-4 sc:lg:grid-cols-3">
						<LatestItems
							className={
								canManage
									? 'sc:lg:col-span-2'
									: 'sc:lg:col-span-3'
							}
						/>
						{ canManage && (
							<NotProtected
								hidden={
									demo
										? report.sources.map( ( { id } ) => id )
										: []
								}
							/>
						) }
					</div>
				</div>
			) }
		</Page>
	);
}
