import * as React from 'react';
import { cn } from '@/lib/utils';
import { XIcon } from 'lucide-react';
import { Toast as ToastPrimitive } from 'radix-ui';
import { __ } from '@wordpress/i18n';

const ToastProvider = ToastPrimitive.Provider;

// SortCapy: Radix renders the viewport where it is written, inside
// #sortcapy-root, and each toast in the viewport. Only the hidden text for
// screen readers goes to <body>, with inline styles of its own.
function ToastViewport( {
	className,
	...props
}: React.ComponentProps< typeof ToastPrimitive.Viewport > ) {
	return (
		<ToastPrimitive.Viewport
			data-slot="toast-viewport"
			className={ cn(
				'sc:fixed sc:right-4 sc:bottom-4 sc:z-[100004] sc:flex sc:w-[calc(100%-2rem)] sc:max-w-sm sc:flex-col sc:gap-2 sc:outline-none',
				className
			) }
			{ ...props }
		/>
	);
}

// SortCapy: forwardRef because WordPress ships React 18 (shadcn v4 targets React 19,
// where ref is a plain prop). Radix's Presence passes refs to this component.
const Toast = React.forwardRef<
	React.ComponentRef< typeof ToastPrimitive.Root >,
	React.ComponentPropsWithoutRef< typeof ToastPrimitive.Root >
>( ( { className, ...props }, ref ) => (
	<ToastPrimitive.Root
		ref={ ref }
		data-slot="toast"
		className={ cn(
			'sc:flex sc:items-start sc:gap-3 sc:rounded-lg sc:bg-foreground sc:px-4 sc:py-3 sc:text-sm sc:text-background sc:shadow-lg sc:outline-none sc:focus-visible:ring-[3px] sc:focus-visible:ring-ring/50 sc:data-[state=open]:animate-in sc:data-[state=open]:fade-in-0 sc:data-[state=open]:slide-in-from-bottom-2 sc:motion-reduce:animate-none',
			className
		) }
		{ ...props }
	/>
) );
Toast.displayName = 'Toast';

function ToastTitle( {
	className,
	...props
}: React.ComponentProps< typeof ToastPrimitive.Title > ) {
	return (
		<ToastPrimitive.Title
			data-slot="toast-title"
			className={ cn( 'sc:font-medium', className ) }
			{ ...props }
		/>
	);
}

function ToastDescription( {
	className,
	...props
}: React.ComponentProps< typeof ToastPrimitive.Description > ) {
	return (
		<ToastPrimitive.Description
			data-slot="toast-description"
			className={ cn( 'sc:opacity-90', className ) }
			{ ...props }
		/>
	);
}

function ToastClose( {
	className,
	...props
}: React.ComponentProps< typeof ToastPrimitive.Close > ) {
	return (
		<ToastPrimitive.Close
			data-slot="toast-close"
			className={ cn(
				'sc:-my-0.5 sc:-mr-1 sc:ml-auto sc:inline-flex sc:size-6 sc:shrink-0 sc:items-center sc:justify-center sc:rounded-sm sc:opacity-80 sc:outline-none sc:hover:opacity-100 sc:focus-visible:ring-2 sc:focus-visible:ring-background',
				className
			) }
			aria-label={ __( 'Close', 'sortcapy' ) }
			{ ...props }
		>
			<XIcon className="sc:size-4" aria-hidden="true" />
		</ToastPrimitive.Close>
	);
}

export {
	Toast,
	ToastClose,
	ToastDescription,
	ToastProvider,
	ToastTitle,
	ToastViewport,
};
