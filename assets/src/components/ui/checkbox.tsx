import * as React from 'react';
import { cn } from '@/lib/utils';
import { CheckIcon } from 'lucide-react';
import { Checkbox as CheckboxPrimitive } from 'radix-ui';

// SortCapy: forwardRef because WordPress ships React 18 (shadcn v4 targets React 19,
// where ref is a plain prop). Radix's Slot/Presence pass refs to this component.
const Checkbox = React.forwardRef<
	React.ComponentRef< typeof CheckboxPrimitive.Root >,
	React.ComponentPropsWithoutRef< typeof CheckboxPrimitive.Root >
>( ( { className, ...props }, ref ) => {
	return (
		<CheckboxPrimitive.Root
			ref={ ref }
			data-slot="checkbox"
			className={ cn(
				'sc:peer sc:size-4 sc:shrink-0 sc:rounded-[4px] sc:border sc:border-input sc:shadow-xs sc:transition-shadow sc:outline-none sc:focus-visible:border-ring sc:focus-visible:ring-[3px] sc:focus-visible:ring-ring/50 sc:disabled:cursor-not-allowed sc:disabled:opacity-50 sc:aria-invalid:border-destructive sc:aria-invalid:ring-destructive/20 sc:data-[state=checked]:border-primary sc:data-[state=checked]:bg-primary sc:data-[state=checked]:text-primary-foreground sc:dark:bg-input/30 sc:dark:aria-invalid:ring-destructive/40 sc:dark:data-[state=checked]:bg-primary',
				className
			) }
			{ ...props }
		>
			<CheckboxPrimitive.Indicator
				data-slot="checkbox-indicator"
				className="sc:grid sc:place-content-center sc:text-current sc:transition-none"
			>
				<CheckIcon className="sc:size-3.5" />
			</CheckboxPrimitive.Indicator>
		</CheckboxPrimitive.Root>
	);
} );
Checkbox.displayName = 'Checkbox';

export { Checkbox };
