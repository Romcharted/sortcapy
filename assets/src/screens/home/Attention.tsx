/**
 * External dependencies
 */
import { CircleCheck } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { StatsReport } from '@/api/stats';
import { Button } from '@/components/ui/button';
import { formatAge, formatNumber } from '@/lib/format';
import { REVIEW_URL } from './links';

/**
 * What waits for a person, before anything else, or that nothing does.
 *
 * @param root0
 * @param root0.queue Items to review, whatever the period.
 */
export function Attention( { queue }: { queue: StatsReport[ 'queue' ] } ) {
	if ( queue.size === 0 ) {
		return (
			<div
				className="sc:flex sc:items-center sc:gap-3 sc:rounded-xl sc:border sc:bg-card sc:px-5 sc:py-3.5 sc:max-sm:px-4"
				data-testid="sortcapy-nothing-to-review"
			>
				<CircleCheck
					className="sc:size-5 sc:shrink-0 sc:text-success"
					aria-hidden="true"
				/>
				<p>
					<strong className="sc:font-semibold">
						{ __( 'Nothing to review.', 'sortcapy' ) }
					</strong>{ ' ' }
					<span className="sc:text-muted-foreground">
						{ __(
							'The next items SortCapy hesitates on will be announced here.',
							'sortcapy'
						) }
					</span>
				</p>
			</div>
		);
	}

	return (
		<div
			className="sc:flex sc:flex-wrap sc:items-center sc:justify-between sc:gap-x-6 sc:gap-y-3 sc:rounded-xl sc:border sc:border-warning/50 sc:bg-[color-mix(in_oklab,var(--warning)_12%,var(--card))] sc:px-5 sc:py-3.5 sc:max-sm:px-4"
			data-testid="sortcapy-to-review"
		>
			<div className="sc:flex sc:min-w-0 sc:flex-col sc:gap-0.5">
				<p className="sc:font-semibold">
					{ sprintf(
						/* translators: %s: number of items. */
						_n(
							'%s item to review',
							'%s items to review',
							queue.size,
							'sortcapy'
						),
						formatNumber( queue.size )
					) }
				</p>
				{ queue.oldest && (
					<p className="sc:text-muted-foreground">
						{ sprintf(
							/* translators: %s: age, like "3 days". */
							__(
								'The oldest has been waiting for %s.',
								'sortcapy'
							),
							formatAge( queue.oldest )
						) }
					</p>
				) }
			</div>
			<Button asChild className="sc:max-sm:h-11 sc:max-sm:w-full">
				<a href={ REVIEW_URL }>{ __( 'Review now', 'sortcapy' ) }</a>
			</Button>
		</div>
	);
}
