import * as React from 'react';
import { cn } from '@/lib/utils';
import { CircleIcon } from 'lucide-react';
import { RadioGroup as RadioGroupPrimitive } from 'radix-ui';

function RadioGroup( {
	className,
	...props
}: React.ComponentProps< typeof RadioGroupPrimitive.Root > ) {
	return (
		<RadioGroupPrimitive.Root
			data-slot="radio-group"
			className={ cn( 'sc:grid sc:gap-3', className ) }
			{ ...props }
		/>
	);
}

// SortCapy: forwardRef because WordPress ships React 18 (shadcn v4 targets React 19,
// where ref is a plain prop). Radix's Slot/Presence pass refs to this component.
const RadioGroupItem = React.forwardRef<
	React.ComponentRef< typeof RadioGroupPrimitive.Item >,
	React.ComponentPropsWithoutRef< typeof RadioGroupPrimitive.Item >
>( ( { className, ...props }, ref ) => {
	return (
		<RadioGroupPrimitive.Item
			ref={ ref }
			data-slot="radio-group-item"
			className={ cn(
				'sc:aspect-square sc:size-4 sc:shrink-0 sc:rounded-full sc:border sc:border-input sc:text-primary sc:shadow-xs sc:transition-[color,box-shadow] sc:outline-none sc:focus-visible:border-ring sc:focus-visible:ring-[3px] sc:focus-visible:ring-ring/50 sc:disabled:cursor-not-allowed sc:disabled:opacity-50 sc:aria-invalid:border-destructive sc:aria-invalid:ring-destructive/20 sc:dark:bg-input/30 sc:dark:aria-invalid:ring-destructive/40',
				className
			) }
			{ ...props }
		>
			<RadioGroupPrimitive.Indicator
				data-slot="radio-group-indicator"
				className="sc:relative sc:flex sc:items-center sc:justify-center"
			>
				<CircleIcon className="sc:absolute sc:top-1/2 sc:left-1/2 sc:size-2 sc:-translate-x-1/2 sc:-translate-y-1/2 sc:fill-primary" />
			</RadioGroupPrimitive.Indicator>
		</RadioGroupPrimitive.Item>
	);
} );
RadioGroupItem.displayName = 'RadioGroupItem';

export { RadioGroup, RadioGroupItem };
