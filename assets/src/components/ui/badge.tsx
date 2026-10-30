import * as React from 'react';
import { cva, type VariantProps } from 'class-variance-authority';
import { cn } from '@/lib/utils';
import { Slot } from 'radix-ui';

const badgeVariants = cva(
	'sc:inline-flex sc:w-fit sc:shrink-0 sc:items-center sc:justify-center sc:gap-1 sc:overflow-hidden sc:rounded-full sc:border sc:border-transparent sc:px-2 sc:py-0.5 sc:text-xs sc:font-medium sc:whitespace-nowrap sc:transition-[color,box-shadow] sc:focus-visible:border-ring sc:focus-visible:ring-[3px] sc:focus-visible:ring-ring/50 sc:aria-invalid:border-destructive sc:aria-invalid:ring-destructive/20 sc:dark:aria-invalid:ring-destructive/40 sc:[&>svg]:pointer-events-none sc:[&>svg]:size-3',
	{
		variants: {
			variant: {
				default:
					'sc:bg-primary sc:text-primary-foreground sc:[a&]:hover:bg-primary/90',
				secondary:
					'sc:bg-secondary sc:text-secondary-foreground sc:[a&]:hover:bg-secondary/90',
				destructive:
					'sc:bg-destructive sc:text-white sc:focus-visible:ring-destructive/20 sc:dark:bg-destructive/60 sc:dark:focus-visible:ring-destructive/40 sc:[a&]:hover:bg-destructive/90',
				outline:
					'sc:border-border sc:text-foreground sc:[a&]:hover:bg-accent sc:[a&]:hover:text-accent-foreground',
				ghost: 'sc:[a&]:hover:bg-accent sc:[a&]:hover:text-accent-foreground',
				link: 'sc:text-primary sc:underline-offset-4 sc:[a&]:hover:underline',
			},
		},
		defaultVariants: {
			variant: 'default',
		},
	}
);

// SortCapy: forwardRef because WordPress ships React 18 (shadcn v4 targets React 19,
// where ref is a plain prop). Radix's Slot/Presence pass refs to this component.
const Badge = React.forwardRef<
	HTMLSpanElement,
	React.ComponentPropsWithoutRef< 'span' > &
		VariantProps< typeof badgeVariants > & { asChild?: boolean }
>( ( { className, variant = 'default', asChild = false, ...props }, ref ) => {
	const Comp = asChild ? Slot.Root : 'span';

	return (
		<Comp
			ref={ ref }
			data-slot="badge"
			data-variant={ variant }
			className={ cn( badgeVariants( { variant } ), className ) }
			{ ...props }
		/>
	);
} );
Badge.displayName = 'Badge';

export { Badge, badgeVariants };
