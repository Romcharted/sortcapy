/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { formatPercent } from '@/lib/format';
import { cn } from '@/lib/utils';

/**
 * Confidence band, with the default thresholds of a Source: automatic from
 * 85 %, suggested from 60 %, held for review below.
 *
 * @param confidence Confidence between 0 and 1.
 */
export function confidenceLevel(
	confidence: number
): 'high' | 'medium' | 'low' {
	if ( confidence >= 0.85 ) {
		return 'high';
	}
	return confidence >= 0.6 ? 'medium' : 'low';
}

const styles = {
	high: 'sc:bg-success sc:text-success-foreground',
	medium: 'sc:bg-warning sc:text-warning-foreground',
	low: 'sc:bg-muted sc:text-foreground sc:border-border',
} as const;

/**
 * The model's confidence as a small pill. The percentage is always written,
 * so the colour is never the only signal.
 *
 * @param root0            Props.
 * @param root0.confidence Confidence between 0 and 1, null when unknown.
 */
export function ConfidencePill( {
	confidence,
}: {
	confidence: number | null;
} ) {
	if ( confidence === null ) {
		return <span className="sc:text-muted-foreground">—</span>;
	}
	const level = confidenceLevel( confidence );
	return (
		<span
			data-level={ level }
			title={ sprintf(
				/* translators: %s: confidence, as a percentage. */
				__( 'Confidence: %s', 'sortcapy' ),
				formatPercent( confidence )
			) }
			className={ cn(
				'sc:inline-flex sc:items-center sc:rounded-full sc:border sc:border-transparent sc:px-2 sc:py-0.5 sc:text-xs sc:font-medium sc:tabular-nums',
				styles[ level ]
			) }
		>
			{ formatPercent( confidence ) }
		</span>
	);
}
