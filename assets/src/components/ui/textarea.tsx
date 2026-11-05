import * as React from 'react';
import { cn } from '@/lib/utils';

// SortCapy: forwardRef because WordPress ships React 18 (shadcn v4 targets React 19,
// where ref is a plain prop). Form libraries and focus management pass refs here.
const Textarea = React.forwardRef<
	HTMLTextAreaElement,
	React.ComponentPropsWithoutRef< 'textarea' >
>( ( { className, ...props }, ref ) => {
	return (
		<textarea
			ref={ ref }
			data-slot="textarea"
			className={ cn(
				'sc:flex sc:field-sizing-content sc:min-h-16 sc:w-full sc:rounded-md sc:border sc:border-input sc:bg-transparent sc:px-3 sc:py-2 sc:text-base sc:shadow-xs sc:transition-[color,box-shadow] sc:outline-none sc:placeholder:text-muted-foreground sc:focus-visible:border-ring sc:focus-visible:ring-[3px] sc:focus-visible:ring-ring/50 sc:disabled:cursor-not-allowed sc:disabled:opacity-50 sc:aria-invalid:border-destructive sc:aria-invalid:ring-destructive/20 sc:md:text-sm sc:dark:bg-input/30 sc:dark:aria-invalid:ring-destructive/40',
				className
			) }
			{ ...props }
		/>
	);
} );
Textarea.displayName = 'Textarea';

export { Textarea };
