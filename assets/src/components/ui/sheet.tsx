import * as React from 'react';
import { cn } from '@/lib/utils';
import { XIcon } from 'lucide-react';
import { Dialog as SheetPrimitive } from 'radix-ui';

import { usePortalContainer } from '@/components/PortalContainer';
import { __ } from '@wordpress/i18n';

function Sheet( {
	...props
}: React.ComponentProps< typeof SheetPrimitive.Root > ) {
	return <SheetPrimitive.Root data-slot="sheet" { ...props } />;
}

/**
 * SortCapy: opens on the right only, above the admin bar, and takes the
 * whole width of a phone.
 * @param root0
 * @param root0.className
 * @param root0.children
 */
function SheetContent( {
	className,
	children,
	...props
}: React.ComponentProps< typeof SheetPrimitive.Content > ) {
	const container = usePortalContainer();
	if ( ! container ) {
		return null;
	}
	return (
		<SheetPrimitive.Portal container={ container }>
			<SheetPrimitive.Overlay
				data-slot="sheet-overlay"
				className="sc:fixed sc:inset-0 sc:z-[100000] sc:bg-black/50 sc:data-[state=closed]:animate-out sc:data-[state=closed]:fade-out-0 sc:data-[state=open]:animate-in sc:data-[state=open]:fade-in-0"
			/>
			<SheetPrimitive.Content
				data-slot="sheet-content"
				className={ cn(
					'sc:fixed sc:inset-y-0 sc:right-0 sc:z-[100001] sc:flex sc:h-full sc:w-full sc:flex-col sc:gap-5 sc:overflow-y-auto sc:border-l sc:bg-background sc:p-6 sc:shadow-lg sc:outline-none sc:data-[state=closed]:animate-out sc:data-[state=closed]:duration-200 sc:data-[state=closed]:slide-out-to-right sc:data-[state=open]:animate-in sc:data-[state=open]:duration-300 sc:data-[state=open]:slide-in-from-right sc:sm:max-w-lg',
					className
				) }
				{ ...props }
			>
				{ children }
				<SheetPrimitive.Close
					data-slot="sheet-close"
					className="sc:absolute sc:top-4 sc:right-4 sc:inline-flex sc:size-8 sc:items-center sc:justify-center sc:rounded-md sc:text-muted-foreground sc:hover:bg-accent sc:hover:text-accent-foreground sc:focus-visible:ring-[3px] sc:focus-visible:ring-ring/50 sc:focus-visible:outline-hidden sc:max-sm:size-11"
				>
					<XIcon className="sc:size-4" aria-hidden="true" />
					<span className="sc:sr-only">
						{ __( 'Close', 'sortcapy' ) }
					</span>
				</SheetPrimitive.Close>
			</SheetPrimitive.Content>
		</SheetPrimitive.Portal>
	);
}

function SheetHeader( { className, ...props }: React.ComponentProps< 'div' > ) {
	return (
		<div
			data-slot="sheet-header"
			className={ cn(
				'sc:flex sc:flex-col sc:gap-1 sc:pr-10',
				className
			) }
			{ ...props }
		/>
	);
}

function SheetTitle( {
	className,
	...props
}: React.ComponentProps< typeof SheetPrimitive.Title > ) {
	return (
		<SheetPrimitive.Title
			data-slot="sheet-title"
			className={ cn(
				'sc:m-0 sc:text-lg sc:leading-snug sc:font-semibold sc:text-foreground',
				className
			) }
			{ ...props }
		/>
	);
}

function SheetDescription( {
	className,
	...props
}: React.ComponentProps< typeof SheetPrimitive.Description > ) {
	return (
		<SheetPrimitive.Description
			data-slot="sheet-description"
			className={ cn(
				'sc:m-0 sc:text-sm sc:text-muted-foreground',
				className
			) }
			{ ...props }
		/>
	);
}

export { Sheet, SheetContent, SheetHeader, SheetTitle, SheetDescription };
