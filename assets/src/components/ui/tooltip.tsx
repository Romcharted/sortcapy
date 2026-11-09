import * as React from 'react';
import { cn } from '@/lib/utils';
import { Tooltip as TooltipPrimitive } from 'radix-ui';

import { usePortalContainer } from '@/components/PortalContainer';

function TooltipProvider( {
	delayDuration = 0,
	...props
}: React.ComponentProps< typeof TooltipPrimitive.Provider > ) {
	return (
		<TooltipPrimitive.Provider
			data-slot="tooltip-provider"
			delayDuration={ delayDuration }
			{ ...props }
		/>
	);
}

function Tooltip( {
	...props
}: React.ComponentProps< typeof TooltipPrimitive.Root > ) {
	return <TooltipPrimitive.Root data-slot="tooltip" { ...props } />;
}

// SortCapy: React 18, so a trigger that may receive a ref forwards it.
const TooltipTrigger = React.forwardRef<
	React.ElementRef< typeof TooltipPrimitive.Trigger >,
	React.ComponentPropsWithoutRef< typeof TooltipPrimitive.Trigger >
>( ( props, ref ) => (
	<TooltipPrimitive.Trigger
		ref={ ref }
		data-slot="tooltip-trigger"
		{ ...props }
	/>
) );
TooltipTrigger.displayName = 'TooltipTrigger';

function TooltipContent( {
	className,
	sideOffset = 0,
	children,
	...props
}: React.ComponentProps< typeof TooltipPrimitive.Content > ) {
	// SortCapy: portals target the container inside #sortcapy-root, above the
	// admin bar (z-index 99999).
	const container = usePortalContainer();
	if ( ! container ) {
		return null;
	}
	return (
		<TooltipPrimitive.Portal container={ container }>
			<TooltipPrimitive.Content
				data-slot="tooltip-content"
				sideOffset={ sideOffset }
				className={ cn(
					'sc:z-[100002] sc:w-fit sc:max-w-xs sc:origin-(--radix-tooltip-content-transform-origin) sc:animate-in sc:rounded-md sc:bg-foreground sc:px-3 sc:py-1.5 sc:text-xs sc:text-balance sc:text-background sc:fade-in-0 sc:zoom-in-95 sc:data-[side=bottom]:slide-in-from-top-2 sc:data-[side=left]:slide-in-from-right-2 sc:data-[side=right]:slide-in-from-left-2 sc:data-[side=top]:slide-in-from-bottom-2 sc:data-[state=closed]:animate-out sc:data-[state=closed]:fade-out-0 sc:data-[state=closed]:zoom-out-95',
					className
				) }
				{ ...props }
			>
				{ children }
				<TooltipPrimitive.Arrow className="sc:z-[100002] sc:size-2.5 sc:translate-y-[calc(-50%_-_2px)] sc:rotate-45 sc:rounded-[2px] sc:bg-foreground sc:fill-foreground" />
			</TooltipPrimitive.Content>
		</TooltipPrimitive.Portal>
	);
}

export { Tooltip, TooltipTrigger, TooltipContent, TooltipProvider };
