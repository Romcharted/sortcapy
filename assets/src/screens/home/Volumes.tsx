/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { StatsReport } from '@/api/stats';
import { formatNumber } from '@/lib/format';
import { cn } from '@/lib/utils';
import { DailyChart } from './DailyChart';
import { historyUrl } from './links';
import {
	chartSeries,
	dayVolumes,
	integrationVolumes,
	type IntegrationVolume,
} from './overview';
import { Panel } from './Panel';

/** Integrations listed; the others are added up in one line. */
const LISTED = 5;

/**
 * One integration: its items, a bar for its size, its spam. Its name opens
 * its history over the same days.
 *
 * @param root0
 * @param root0.volume
 * @param root0.max    Items of the busiest integration.
 * @param root0.href
 */
function Integration( {
	volume,
	max,
	href,
}: {
	volume: IntegrationVolume;
	max: number;
	href: string;
} ) {
	return (
		<li className="sc:relative sc:m-0 sc:flex sc:flex-col sc:gap-1">
			<div className="sc:flex sc:items-baseline sc:justify-between sc:gap-3">
				<a
					href={ href }
					className="sc:min-w-0 sc:truncate sc:font-medium sc:text-foreground sc:no-underline sc:outline-none sc:after:absolute sc:after:-inset-1.5 sc:after:rounded-md sc:hover:underline sc:focus-visible:after:ring-2 sc:focus-visible:after:ring-ring"
				>
					{ volume.label }
				</a>
				<span className="sc:tabular-nums">
					{ formatNumber( volume.sorted ) }
				</span>
			</div>
			<div
				className="sc:h-2 sc:overflow-hidden sc:rounded-full sc:bg-muted"
				aria-hidden="true"
			>
				<div
					className="sc:h-full sc:min-w-1 sc:rounded-full sc:bg-primary"
					style={ { width: `${ ( volume.sorted / max ) * 100 }%` } }
				/>
			</div>
			<span className="sc:text-xs sc:text-muted-foreground">
				{ volume.spam > 0
					? sprintf(
							/* translators: %s: number of items sorted as spam. */
							_n(
								'including %s spam',
								'including %s spam',
								volume.spam,
								'sortcapy'
							),
							formatNumber( volume.spam )
						)
					: __( 'no spam', 'sortcapy' ) }
			</span>
		</li>
	);
}

/**
 * What was sorted over the period: per day, then per integration.
 *
 * @param root0
 * @param root0.report Statistics.
 */
export function Volumes( { report }: { report: StatsReport } ) {
	const volumes = integrationVolumes( report );
	const days = dayVolumes( report, volumes );
	const rest = volumes.slice( LISTED );
	const title = __( 'Items sorted per day', 'sortcapy' );

	return (
		<div className="sc:grid sc:gap-4 sc:lg:grid-cols-3">
			<Panel
				title={ title }
				className="sc:lg:col-span-2"
				testId="sortcapy-by-day"
				aside={
					<span
						className="sc:flex sc:flex-wrap sc:gap-x-4 sc:gap-y-1 sc:text-xs sc:text-muted-foreground"
						aria-hidden="true"
					>
						{ chartSeries( volumes ).map( ( label, index ) => (
							<span
								key={ label }
								className="sc:flex sc:items-center sc:gap-1.5"
							>
								<span
									className={ cn(
										'sc:size-2.5 sc:rounded-xs',
										index === 0
											? 'sc:bg-primary'
											: 'sc:bg-primary/70'
									) }
								/>
								{ label }
							</span>
						) ) }
					</span>
				}
			>
				<DailyChart title={ title } days={ days } volumes={ volumes } />
			</Panel>
			<Panel
				title={ __( 'Per integration', 'sortcapy' ) }
				testId="sortcapy-by-integration"
			>
				{ volumes.length === 0 && (
					<p className="sc:text-muted-foreground">
						{ __(
							'No item got an answer in this period.',
							'sortcapy'
						) }
					</p>
				) }
				<ul className="sc:m-0 sc:flex sc:list-none sc:flex-col sc:gap-4 sc:p-0">
					{ volumes.slice( 0, LISTED ).map( ( volume ) => (
						<Integration
							key={ volume.id }
							volume={ volume }
							max={ volumes[ 0 ]?.sorted ?? 1 }
							href={ historyUrl(
								volume.id,
								days[ 0 ]?.date ?? '',
								days[ days.length - 1 ]?.date ?? ''
							) }
						/>
					) ) }
					{ rest.length > 0 && (
						<li className="sc:m-0 sc:flex sc:justify-between sc:gap-3 sc:text-muted-foreground">
							<span>
								{ sprintf(
									/* translators: %s: number of integrations. */
									_n(
										'%s other integration',
										'%s other integrations',
										rest.length,
										'sortcapy'
									),
									formatNumber( rest.length )
								) }
							</span>
							<span className="sc:tabular-nums">
								{ formatNumber(
									rest.reduce(
										( sum, volume ) => sum + volume.sorted,
										0
									)
								) }
							</span>
						</li>
					) }
				</ul>
			</Panel>
		</div>
	);
}
