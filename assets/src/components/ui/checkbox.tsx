import * as React from 'react';
import { cn } from '@/lib/utils';
import { CheckIcon, MinusIcon } from 'lucide-react';
import { Checkbox as CheckboxPrimitive } from 'radix-ui';

// SortCapy: forwardRef because WordPress ships React 18 (shadcn v4 targets React 19,
// where ref is a plain prop). Radix's Slot/Presence pass refs to this component.
// The ::after makes the clickable area larger than the box (WCAG 2.5.8).
const Checkbox = React.forwardRef<
	React.ComponentRef< typeof CheckboxPrimitive.Root >,
	React.ComponentPropsWithoutRef< typeof CheckboxPrimitive.Root >
>( ( { className, ...props }, ref ) => {
	return (
		<CheckboxPrimitive.Root
			ref={ ref }
			data-slot="checkbox"
			className={ cn(
				'sc:peer sc:relative sc:size-4 sc:shrink-0 sc:after:absolute sc:after:-inset-1.5 sc:after:content-[""] sc:rounded-[4px] sc:border sc:border-input sc:shadow-xs sc:transition-shadow sc:outline-none sc:focus-visible:border-ring sc:focus-visible:ring-[3px] sc:focus-visible:ring-ring/50 sc:disabled:cursor-not-allowed sc:disabled:opacity-50 sc:aria-invalid:border-destructive sc:aria-invalid:ring-destructive/20 sc:data-[state=checked]:border-primary sc:data-[state=checked]:bg-primary sc:data-[state=checked]:text-primary-foreground sc:data-[state=indeterminate]:border-primary sc:data-[state=indeterminate]:bg-primary sc:data-[state=indeterminate]:text-primary-foreground sc:group sc:dark:bg-input/30 sc:dark:aria-invalid:ring-destructive/40 sc:dark:data-[state=checked]:bg-primary',
				className
			) }
			{ ...props }
		>
			<CheckboxPrimitive.Indicator
				data-slot="checkbox-indicator"
				className="sc:grid sc:place-content-center sc:text-current sc:transition-none"
			>
				{ /* SortCapy: a dash for the "some rows selected" state. */ }
				<CheckIcon className="sc:size-3.5 sc:group-data-[state=indeterminate]:hidden" />
				<MinusIcon className="sc:hidden sc:size-3.5 sc:group-data-[state=indeterminate]:block" />
			</CheckboxPrimitive.Indicator>
		</CheckboxPrimitive.Root>
	);
} );
Checkbox.displayName = 'Checkbox';

export { Checkbox };
