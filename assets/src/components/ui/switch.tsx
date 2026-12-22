import * as React from 'react';
import { cn } from '@/lib/utils';
import { Switch as SwitchPrimitive } from 'radix-ui';

// SortCapy: forwardRef because WordPress ships React 18 (shadcn v4 targets React 19,
// where ref is a plain prop). Radix's Slot/Presence pass refs to this component.
// The track is at least 24 px high (WCAG 2.5.8) and the thumb stays white.
const Switch = React.forwardRef<
	React.ComponentRef< typeof SwitchPrimitive.Root >,
	React.ComponentPropsWithoutRef< typeof SwitchPrimitive.Root > & {
		size?: 'sm' | 'default';
	}
>( ( { className, size = 'default', ...props }, ref ) => {
	return (
		<SwitchPrimitive.Root
			ref={ ref }
			data-slot="switch"
			data-size={ size }
			className={ cn(
				'sc:peer sc:group/switch sc:inline-flex sc:shrink-0 sc:items-center sc:rounded-full sc:p-0.5 sc:transition-all sc:outline-none sc:focus-visible:ring-[3px] sc:focus-visible:ring-ring/50 sc:disabled:cursor-not-allowed sc:disabled:opacity-50 sc:data-[size=default]:h-6 sc:data-[size=default]:w-11 sc:data-[size=sm]:h-5 sc:data-[size=sm]:w-9 sc:data-[state=checked]:bg-primary sc:data-[state=unchecked]:bg-input sc:dark:data-[state=unchecked]:bg-input/80',
				className
			) }
			{ ...props }
		>
			<SwitchPrimitive.Thumb
				data-slot="switch-thumb"
				className={ cn(
					'sc:pointer-events-none sc:block sc:rounded-full sc:bg-white sc:shadow-sm sc:transition-transform sc:group-data-[size=default]/switch:size-5 sc:group-data-[size=sm]/switch:size-4 sc:data-[state=checked]:translate-x-full sc:data-[state=unchecked]:translate-x-0'
				) }
			/>
		</SwitchPrimitive.Root>
	);
} );
Switch.displayName = 'Switch';

export { Switch };
