import * as React from 'react';
import { cn } from '@/lib/utils';
import { AlertDialog as AlertDialogPrimitive } from 'radix-ui';

import { usePortalContainer } from '@/components/PortalContainer';
import { buttonVariants } from '@/components/ui/button';

function AlertDialog( {
	...props
}: React.ComponentProps< typeof AlertDialogPrimitive.Root > ) {
	return <AlertDialogPrimitive.Root data-slot="alert-dialog" { ...props } />;
}

// SortCapy: portals target the container inside #sortcapy-root. The layers sit
// above those of Dialog: a question about a form opens on top of it.
function AlertDialogContent( {
	className,
	...props
}: React.ComponentProps< typeof AlertDialogPrimitive.Content > ) {
	const container = usePortalContainer();
	if ( ! container ) {
		return null;
	}
	return (
		<AlertDialogPrimitive.Portal container={ container }>
			<AlertDialogPrimitive.Overlay
				data-slot="alert-dialog-overlay"
				className="sc:fixed sc:inset-0 sc:z-[100002] sc:bg-black/50"
			/>
			<AlertDialogPrimitive.Content
				data-slot="alert-dialog-content"
				className={ cn(
					'sc:fixed sc:top-[50%] sc:left-[50%] sc:z-[100003] sc:grid sc:w-full sc:max-w-[calc(100%-2rem)] sc:translate-x-[-50%] sc:translate-y-[-50%] sc:gap-4 sc:rounded-lg sc:border sc:bg-background sc:p-6 sc:shadow-lg sc:outline-none sc:sm:max-w-md',
					className
				) }
				{ ...props }
			/>
		</AlertDialogPrimitive.Portal>
	);
}

function AlertDialogHeader( {
	className,
	...props
}: React.ComponentProps< 'div' > ) {
	return (
		<div
			data-slot="alert-dialog-header"
			className={ cn( 'sc:flex sc:flex-col sc:gap-2', className ) }
			{ ...props }
		/>
	);
}

function AlertDialogFooter( {
	className,
	...props
}: React.ComponentProps< 'div' > ) {
	return (
		<div
			data-slot="alert-dialog-footer"
			className={ cn(
				'sc:flex sc:flex-col-reverse sc:gap-2 sc:sm:flex-row sc:sm:justify-end',
				className
			) }
			{ ...props }
		/>
	);
}

function AlertDialogTitle( {
	className,
	...props
}: React.ComponentProps< typeof AlertDialogPrimitive.Title > ) {
	return (
		<AlertDialogPrimitive.Title
			data-slot="alert-dialog-title"
			className={ cn( 'sc:text-lg sc:font-semibold', className ) }
			{ ...props }
		/>
	);
}

function AlertDialogDescription( {
	className,
	...props
}: React.ComponentProps< typeof AlertDialogPrimitive.Description > ) {
	return (
		<AlertDialogPrimitive.Description
			data-slot="alert-dialog-description"
			className={ cn( 'sc:text-sm sc:text-muted-foreground', className ) }
			{ ...props }
		/>
	);
}

function AlertDialogAction( {
	className,
	...props
}: React.ComponentProps< typeof AlertDialogPrimitive.Action > ) {
	return (
		<AlertDialogPrimitive.Action
			className={ cn(
				buttonVariants( { variant: 'destructive' } ),
				className
			) }
			{ ...props }
		/>
	);
}

function AlertDialogCancel( {
	className,
	...props
}: React.ComponentProps< typeof AlertDialogPrimitive.Cancel > ) {
	return (
		<AlertDialogPrimitive.Cancel
			className={ cn(
				buttonVariants( { variant: 'outline' } ),
				className
			) }
			{ ...props }
		/>
	);
}

export {
	AlertDialog,
	AlertDialogAction,
	AlertDialogCancel,
	AlertDialogContent,
	AlertDialogDescription,
	AlertDialogFooter,
	AlertDialogHeader,
	AlertDialogTitle,
};
