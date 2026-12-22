import * as React from 'react';
import { cn } from '@/lib/utils';
import { ToggleGroup as ToggleGroupPrimitive } from 'radix-ui';

/**
 * SortCapy: a row of choices where one is always chosen. Pressing the chosen
 * one again changes nothing (Radix would report an empty value).
 * @param root0
 * @param root0.className
 * @param root0.onValueChange
 */
function ToggleGroup( {
	className,
	onValueChange,
	...props
}: Omit<
	React.ComponentProps< typeof ToggleGroupPrimitive.Root >,
	'type' | 'value' | 'defaultValue' | 'onValueChange'
> & {
	value: string;
	onValueChange: ( value: string ) => void;
} ) {
	return (
		<ToggleGroupPrimitive.Root
			data-slot="toggle-group"
			className={ cn(
				'sc:inline-flex sc:h-9 sc:w-fit sc:items-stretch sc:gap-0.5 sc:rounded-lg sc:border sc:bg-muted sc:p-0.5 sc:max-sm:h-[50px]',
				className
			) }
			{ ...props }
			type="single"
			onValueChange={ ( value: string ) => {
				if ( value ) {
					onValueChange( value );
				}
			} }
		/>
	);
}

// SortCapy: forwardRef because WordPress ships React 18 (shadcn v4 targets React 19,
// where ref is a plain prop). Radix's Slot/Presence pass refs to this component.
const ToggleGroupItem = React.forwardRef<
	React.ComponentRef< typeof ToggleGroupPrimitive.Item >,
	React.ComponentPropsWithoutRef< typeof ToggleGroupPrimitive.Item >
>( ( { className, ...props }, ref ) => (
	<ToggleGroupPrimitive.Item
		ref={ ref }
		data-slot="toggle-group-item"
		className={ cn(
			'sc:inline-flex sc:min-w-8 sc:cursor-pointer sc:items-center sc:justify-center sc:gap-1.5 sc:rounded-md sc:border-0 sc:bg-transparent sc:px-3 sc:text-sm sc:font-medium sc:whitespace-nowrap sc:text-muted-foreground sc:transition-colors sc:outline-none sc:hover:text-foreground sc:focus-visible:ring-[3px] sc:focus-visible:ring-ring/50 sc:disabled:pointer-events-none sc:disabled:opacity-50 sc:data-[state=on]:bg-card sc:data-[state=on]:text-foreground sc:data-[state=on]:shadow-sm sc:max-sm:min-w-11 sc:max-sm:px-2 sc:[&_svg]:pointer-events-none sc:[&_svg]:size-4 sc:[&_svg]:shrink-0',
			className
		) }
		{ ...props }
	/>
) );
ToggleGroupItem.displayName = 'ToggleGroupItem';

export { ToggleGroup, ToggleGroupItem };
