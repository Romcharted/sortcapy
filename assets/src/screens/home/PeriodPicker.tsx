/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { formatNumber } from '@/lib/format';
import { cn } from '@/lib/utils';

export const PERIODS = [ 7, 30, 90 ] as const;
export type PeriodLength = ( typeof PERIODS )[ number ];

/**
 * The period every figure of the page is about.
 *
 * @param root0
 * @param root0.value
 * @param root0.onChange
 */
export function PeriodPicker( {
	value,
	onChange,
}: {
	value: PeriodLength;
	onChange: ( days: PeriodLength ) => void;
} ) {
	return (
		<div
			className="sc:flex sc:rounded-lg sc:border sc:bg-muted sc:p-0.5"
			role="group"
			aria-label={ __( 'Period', 'sortcapy' ) }
		>
			{ PERIODS.map( ( days ) => (
				<button
					key={ days }
					type="button"
					aria-pressed={ days === value }
					className={ cn(
						'sc:h-8 sc:cursor-pointer sc:rounded-md sc:border-0 sc:bg-transparent sc:px-3 sc:text-sm sc:text-muted-foreground sc:outline-none sc:hover:text-foreground sc:focus-visible:ring-2 sc:focus-visible:ring-ring sc:max-sm:h-11',
						days === value &&
							'sc:bg-card sc:font-medium sc:text-foreground sc:shadow-sm'
					) }
					onClick={ () => onChange( days ) }
				>
					{ sprintf(
						/* translators: %s: number of days. */
						_n( '%s day', '%s days', days, 'sortcapy' ),
						formatNumber( days )
					) }
				</button>
			) ) }
		</div>
	);
}
