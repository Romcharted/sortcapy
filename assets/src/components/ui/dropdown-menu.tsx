import * as React from 'react';
import { cn } from '@/lib/utils';
import { DropdownMenu as DropdownMenuPrimitive } from 'radix-ui';

import { usePortalContainer } from '@/components/PortalContainer';

function DropdownMenu( {
	...props
}: React.ComponentProps< typeof DropdownMenuPrimitive.Root > ) {
	return (
		<DropdownMenuPrimitive.Root data-slot="dropdown-menu" { ...props } />
	);
}

// SortCapy: React 18, so a trigger that may receive a ref forwards it.
const DropdownMenuTrigger = React.forwardRef<
	React.ComponentRef< typeof DropdownMenuPrimitive.Trigger >,
	React.ComponentPropsWithoutRef< typeof DropdownMenuPrimitive.Trigger >
>( ( props, ref ) => (
	<DropdownMenuPrimitive.Trigger
		ref={ ref }
		data-slot="dropdown-menu-trigger"
		{ ...props }
	/>
) );
DropdownMenuTrigger.displayName = 'DropdownMenuTrigger';

function DropdownMenuContent( {
	className,
	sideOffset = 4,
	...props
}: React.ComponentProps< typeof DropdownMenuPrimitive.Content > ) {
	// SortCapy: portals target the container inside #sortcapy-root, above the
	// admin bar (z-index 99999).
	const container = usePortalContainer();
	if ( ! container ) {
		return null;
	}
	return (
		<DropdownMenuPrimitive.Portal container={ container }>
			<DropdownMenuPrimitive.Content
				data-slot="dropdown-menu-content"
				sideOffset={ sideOffset }
				className={ cn(
					'sc:z-[100002] sc:max-h-(--radix-dropdown-menu-content-available-height) sc:min-w-[8rem] sc:max-w-80 sc:origin-(--radix-dropdown-menu-content-transform-origin) sc:overflow-x-hidden sc:overflow-y-auto sc:rounded-md sc:border sc:bg-popover sc:p-1 sc:text-popover-foreground sc:shadow-md sc:data-[state=closed]:animate-out sc:data-[state=closed]:fade-out-0 sc:data-[state=open]:animate-in sc:data-[state=open]:fade-in-0',
					className
				) }
				{ ...props }
			/>
		</DropdownMenuPrimitive.Portal>
	);
}

function DropdownMenuItem( {
	className,
	...props
}: React.ComponentProps< typeof DropdownMenuPrimitive.Item > ) {
	return (
		<DropdownMenuPrimitive.Item
			data-slot="dropdown-menu-item"
			className={ cn(
				'sc:relative sc:flex sc:min-h-8 sc:cursor-default sc:items-center sc:gap-2 sc:rounded-sm sc:px-2 sc:py-1.5 sc:text-sm sc:text-popover-foreground sc:no-underline sc:outline-hidden sc:select-none sc:focus:bg-accent sc:focus:text-accent-foreground sc:data-[disabled]:pointer-events-none sc:data-[disabled]:opacity-50 sc:max-sm:min-h-11 sc:[&_svg]:pointer-events-none sc:[&_svg]:shrink-0 sc:[&_svg:not([class*=size-])]:size-4 sc:[&_svg:not([class*=text-])]:text-muted-foreground',
				className
			) }
			{ ...props }
		/>
	);
}

function DropdownMenuSeparator( {
	className,
	...props
}: React.ComponentProps< typeof DropdownMenuPrimitive.Separator > ) {
	return (
		<DropdownMenuPrimitive.Separator
			data-slot="dropdown-menu-separator"
			className={ cn(
				'sc:-mx-1 sc:my-1 sc:h-px sc:bg-border',
				className
			) }
			{ ...props }
		/>
	);
}

export {
	DropdownMenu,
	DropdownMenuTrigger,
	DropdownMenuContent,
	DropdownMenuItem,
	DropdownMenuSeparator,
};
