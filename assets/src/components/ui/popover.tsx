import * as React from 'react';
import { cn } from '@/lib/utils';
import { Popover as PopoverPrimitive } from 'radix-ui';

import { usePortalContainer } from '@/components/PortalContainer';

function Popover( {
	...props
}: React.ComponentProps< typeof PopoverPrimitive.Root > ) {
	return <PopoverPrimitive.Root data-slot="popover" { ...props } />;
}

// SortCapy: React 18, so a trigger that may receive a ref forwards it.
const PopoverTrigger = React.forwardRef<
	React.ComponentRef< typeof PopoverPrimitive.Trigger >,
	React.ComponentPropsWithoutRef< typeof PopoverPrimitive.Trigger >
>( ( props, ref ) => (
	<PopoverPrimitive.Trigger
		ref={ ref }
		data-slot="popover-trigger"
		{ ...props }
	/>
) );
PopoverTrigger.displayName = 'PopoverTrigger';

function PopoverContent( {
	className,
	align = 'start',
	sideOffset = 4,
	...props
}: React.ComponentProps< typeof PopoverPrimitive.Content > ) {
	// SortCapy: portals target the container inside #sortcapy-root, above the
	// admin bar (z-index 99999).
	const container = usePortalContainer();
	if ( ! container ) {
		return null;
	}
	return (
		<PopoverPrimitive.Portal container={ container }>
			<PopoverPrimitive.Content
				data-slot="popover-content"
				align={ align }
				sideOffset={ sideOffset }
				collisionPadding={ 8 }
				className={ cn(
					'sc:z-[100002] sc:max-h-(--radix-popover-content-available-height) sc:origin-(--radix-popover-content-transform-origin) sc:overflow-y-auto sc:rounded-md sc:border sc:bg-popover sc:p-4 sc:text-popover-foreground sc:shadow-md sc:outline-hidden sc:data-[state=closed]:animate-out sc:data-[state=closed]:fade-out-0 sc:data-[state=open]:animate-in sc:data-[state=open]:fade-in-0',
					className
				) }
				{ ...props }
			/>
		</PopoverPrimitive.Portal>
	);
}

export { Popover, PopoverTrigger, PopoverContent };
