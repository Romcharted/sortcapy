/**
 * External dependencies
 */
import type { ReactNode } from 'react';
import { Equal, TrendingDown, TrendingUp } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { StatsReport } from '@/api/stats';
import { Card, CardTitle } from '@/components/ui/card';
import { useBilledBy } from '@/lib/billing';
import { formatCost, formatNumber, formatPercent } from '@/lib/format';
import { locale } from '@/lib/locale';
import { ACCURACY_URL } from './links';

/** One cent, in billionths of a dollar. */
const CENT = 10_000_000;

/**
 * A cost to the cent, "< $0.01" when it is less.
 *
 * @param nanos Cost in nano-dollars.
 */
function roundCost( nanos: number ): string {
	const format = ( value: number ) =>
		new Intl.NumberFormat( locale(), {
			style: 'currency',
			currency: 'USD',
		} ).format( value / 1e9 );
	return nanos > 0 && nanos < CENT
		? `< ${ format( CENT ) }`
		: format( nanos );
}

/**
 * How much a figure moved since the period before. More is not always
 * better (spam, cost), so the colour stays neutral.
 *
 * @param root0
 * @param root0.by     Difference.
 * @param root0.days   Length of the period.
 * @param root0.format Writes the size of the difference.
 */
function Change( {
	by,
	days,
	format = formatNumber,
}: {
	by: number;
	days: number;
	format?: ( value: number ) => string;
} ) {
	let Icon = Equal;
	let text = format( 0 );
	let spoken: string = sprintf(
		/* translators: %s: number of days. */
		_n(
			'the same as the %s day before',
			'the same as the %s days before',
			days,
			'sortcapy'
		),
		formatNumber( days )
	);
	if ( by !== 0 ) {
		Icon = by > 0 ? TrendingUp : TrendingDown;
		text = `${ by > 0 ? '+' : '−' }${ format( Math.abs( by ) ) }`;
		spoken = sprintf(
			/* translators: 1: difference, like +15, 2: number of days. */
			_n(
				'%1$s compared with the %2$s day before',
				'%1$s compared with the %2$s days before',
				days,
				'sortcapy'
			),
			text,
			formatNumber( days )
		);
	}
	return (
		<span
			className="sc:relative sc:inline-flex sc:items-center sc:gap-1 sc:text-xs sc:text-muted-foreground sc:tabular-nums"
			data-testid="sortcapy-change"
			title={ spoken }
		>
			<Icon className="sc:size-3.5" aria-hidden="true" />
			<span aria-hidden="true">{ text }</span>
			<span className="sc:sr-only">{ spoken }</span>
		</span>
	);
}

function Figure( {
	label,
	value,
	change,
	testId,
	children,
}: {
	label: string;
	value: string;
	change?: ReactNode;
	testId: string;
	children: ReactNode;
} ) {
	return (
		<Card
			className="sc:relative sc:min-w-0 sc:gap-1 sc:px-5 sc:py-4 sc:max-sm:px-4"
			data-testid={ testId }
		>
			<span className="sc:text-sm sc:text-muted-foreground">
				{ label }
			</span>
			<div className="sc:flex sc:flex-wrap sc:items-baseline sc:gap-x-2.5 sc:gap-y-1">
				<CardTitle className="sc:text-2xl sc:leading-tight sc:tabular-nums">
					{ value }
				</CardTitle>
				{ change }
			</div>
			<div className="sc:flex sc:flex-col sc:gap-0.5 sc:text-xs sc:text-muted-foreground">
				{ children }
			</div>
		</Card>
	);
}

/**
 * The four figures of the period, each with its change since the period
 * before when that one is complete.
 *
 * @param root0
 * @param root0.report Statistics.
 */
export function Figures( { report }: { report: StatsReport } ) {
	const billedBy = useBilledBy();
	const { totals, previous, shadow } = report;
	const { days } = report.period;
	const spam = report.spam ?? { stopped: 0, held: 0 };
	const sorted = totals.decisions - totals.errors;
	const automatic =
		report.by_status.find( ( row ) => row.status === 'auto' )?.count ?? 0;
	// The connector's requests have no price here: "$0.00" would be wrong.
	const unpriced = billedBy !== '' && totals.cost_nanos === 0;
	// The exact amount, when the figure only says "< $0.01".
	const exactCost =
		totals.cost_nanos > 0 && totals.cost_nanos < CENT
			? sprintf(
					/* translators: 1: exact cost, 2: number of days. */
					_n(
						'%1$s over %2$s day',
						'%1$s over %2$s days',
						days,
						'sortcapy'
					),
					formatCost( totals.cost_nanos ),
					formatNumber( days )
				)
			: __( 'As billed by the provider', 'sortcapy' );
	const points = ( share: number ) => Math.round( share * 100 );

	return (
		<div className="sc:grid sc:grid-cols-2 sc:gap-4 sc:max-sm:gap-3 sc:lg:grid-cols-4">
			<Figure
				testId="sortcapy-spam-stopped"
				label={ __( 'Spam stopped', 'sortcapy' ) }
				value={ formatNumber( spam.stopped ) }
				change={
					previous && (
						<Change
							by={ spam.stopped - previous.spam_stopped }
							days={ days }
						/>
					)
				}
			>
				{ spam.held > 0
					? sprintf(
							/* translators: %s: number of items that look like spam and were only put on hold. */
							_n(
								'+ %s set aside as a precaution',
								'+ %s set aside as a precaution',
								spam.held,
								'sortcapy'
							),
							formatNumber( spam.held )
						)
					: __( 'Blocked automatically', 'sortcapy' ) }
			</Figure>
			<Figure
				testId="sortcapy-stat-decisions"
				label={ __( 'Items sorted', 'sortcapy' ) }
				value={ formatNumber( sorted ) }
				change={
					previous && (
						<Change
							by={ sorted - previous.decisions + previous.errors }
							days={ days }
						/>
					)
				}
			>
				<span>
					{ sprintf(
						/* translators: %s: number of items. */
						_n(
							'%s without your help',
							'%s without your help',
							automatic,
							'sortcapy'
						),
						formatNumber( automatic )
					) }
				</span>
				{ totals.errors > 0 && (
					<span data-testid="sortcapy-stat-errors">
						{ sprintf(
							/* translators: %s: number of items the provider did not answer for. */
							_n(
								'%s more got no answer',
								'%s more got no answer',
								totals.errors,
								'sortcapy'
							),
							formatNumber( totals.errors )
						) }
					</span>
				) }
			</Figure>
			<Figure
				testId="sortcapy-stat-accuracy"
				label={ __( 'Accuracy', 'sortcapy' ) }
				value={ formatPercent( totals.accuracy ) }
				change={
					previous &&
					previous.accuracy !== null &&
					totals.accuracy !== null && (
						<Change
							by={
								points( totals.accuracy ) -
								points( previous.accuracy )
							}
							days={ days }
							format={ ( value ) =>
								sprintf(
									/* translators: %s: difference between two percentages, in points. */
									_n(
										'%s point',
										'%s points',
										value,
										'sortcapy'
									),
									formatNumber( value )
								)
							}
						/>
					)
				}
			>
				{ /* The whole card is the target. */ }
				<a
					href={ ACCURACY_URL }
					className="sc:w-fit sc:text-primary sc:underline sc:underline-offset-4 sc:outline-none sc:after:absolute sc:after:inset-0 sc:after:rounded-xl sc:hover:no-underline sc:focus-visible:after:ring-2 sc:focus-visible:after:ring-ring"
				>
					{ totals.feedback > 0
						? sprintf(
								/* translators: 1: decisions the model got right, 2: reviewed decisions. */
								__(
									'%1$s right out of %2$s reviewed',
									'sortcapy'
								),
								formatNumber( totals.correct ),
								formatNumber( totals.feedback )
							)
						: __( 'Nothing reviewed yet', 'sortcapy' ) }
				</a>
			</Figure>
			<Figure
				testId="sortcapy-stat-cost"
				label={ __( 'Cost', 'sortcapy' ) }
				value={ unpriced ? '—' : roundCost( totals.cost_nanos ) }
				change={
					previous &&
					! unpriced && (
						<Change
							by={ totals.cost_nanos - previous.cost_nanos }
							days={ days }
							format={ formatCost }
						/>
					)
				}
			>
				<span>
					{ billedBy !== ''
						? sprintf(
								/* translators: %s: connector name, such as OpenAI. */
								__(
									'Connector requests: billed by %s on your account',
									'sortcapy'
								),
								billedBy
							)
						: exactCost }
				</span>
				{ shadow && ( shadow.enabled || shadow.spent_nanos > 0 ) && (
					<span data-testid="sortcapy-stat-shadow-cost">
						{ sprintf(
							/* translators: 1: amount spent this month, 2: monthly cap. */
							__(
								'+ %1$s for the shadow model this month (cap %2$s)',
								'sortcapy'
							),
							formatCost( shadow.spent_nanos ),
							formatCost( shadow.cap_nanos )
						) }
					</span>
				) }
			</Figure>
		</div>
	);
}
