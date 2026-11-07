/**
 * External dependencies
 */
import { Check } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { cn } from '@/lib/utils';

/**
 * The steps of a multi-step flow, as an ordered list. The current step
 * carries aria-current="step"; done steps are marked for screen readers
 * too, not only by the check icon.
 *
 * @param root0         Props.
 * @param root0.steps   Step names, in order.
 * @param root0.current Index of the current step.
 * @param root0.label   Accessible name of the list.
 */
export function Stepper( {
	steps,
	current,
	label,
}: {
	steps: string[];
	current: number;
	label: string;
} ) {
	return (
		<nav aria-label={ label }>
			<ol className="sc:flex sc:flex-wrap sc:items-center sc:gap-x-4 sc:gap-y-2 sc:text-sm">
				{ steps.map( ( step, index ) => {
					const done = index < current;
					const active = index === current;
					return (
						<li
							key={ step }
							aria-current={ active ? 'step' : undefined }
							className={ cn(
								'sc:flex sc:items-center sc:gap-2',
								active
									? 'sc:font-semibold sc:text-foreground'
									: 'sc:text-muted-foreground'
							) }
						>
							<span
								aria-hidden="true"
								className={ cn(
									'sc:flex sc:size-6 sc:items-center sc:justify-center sc:rounded-full sc:border sc:text-xs',
									active &&
										'sc:border-primary sc:bg-primary sc:text-primary-foreground',
									done && 'sc:border-primary sc:text-primary'
								) }
							>
								{ done ? (
									<Check className="sc:size-3.5" />
								) : (
									index + 1
								) }
							</span>
							<span>
								{ step }
								{ done && (
									<span className="sc:sr-only">
										{ ' ' }
										{ __( '(done)', 'sortcapy' ) }
									</span>
								) }
							</span>
						</li>
					);
				} ) }
			</ol>
		</nav>
	);
}
