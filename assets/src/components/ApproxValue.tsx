/**
 * External dependencies
 */
import { Info } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	Tooltip,
	TooltipContent,
	TooltipProvider,
	TooltipTrigger,
} from '@/components/ui/tooltip';

/**
 * Why a latency is approximate, shown in the tooltip.
 */
export function approxLatencyReason(): string {
	return __(
		'Approximate: for days already summarised in the daily statistics, SortCapy keeps how many calls answered within each time bucket (100 ms to 10 s), not every call, so the value can be off by up to one bucket.',
		'sortcapy'
	);
}

/**
 * A value prefixed with "≈" and an information button whose tooltip says
 * why it is approximate; the value alone when it is exact.
 *
 * @param props             Props.
 * @param props.value       Formatted value.
 * @param props.approximate Whether the value is approximate.
 * @param props.reason      Tooltip text.
 */
export function ApproxValue( {
	value,
	approximate,
	reason = approxLatencyReason(),
}: {
	value: string;
	approximate: boolean;
	reason?: string;
} ) {
	if ( ! approximate ) {
		return <>{ value }</>;
	}
	return (
		<span className="sc:inline-flex sc:items-center sc:gap-1">
			{ sprintf(
				/* translators: %s: an approximate value, e.g. "250 ms". */
				__( '≈ %s', 'sortcapy' ),
				value
			) }
			<TooltipProvider>
				<Tooltip>
					<TooltipTrigger asChild>
						<button
							type="button"
							className="sc:inline-flex sc:cursor-help sc:rounded-full sc:text-muted-foreground sc:hover:text-foreground sc:focus-visible:outline-2 sc:focus-visible:outline-ring"
							aria-label={ reason }
						>
							<Info className="sc:size-3.5" aria-hidden="true" />
						</button>
					</TooltipTrigger>
					<TooltipContent>{ reason }</TooltipContent>
				</Tooltip>
			</TooltipProvider>
		</span>
	);
}
