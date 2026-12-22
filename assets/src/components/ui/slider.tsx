import * as React from 'react';
import { cn } from '@/lib/utils';
import { Slider as SliderPrimitive } from 'radix-ui';

/** Width of a handle, in pixels (`w-6`). */
const HANDLE = 24;

/**
 * Where the middle of a handle is drawn for a value between 0 and 100: Radix
 * moves the handles inwards near both ends, so that they stay in the track.
 *
 * @param value Percentage.
 */
export function handlePosition( value: number ): string {
	const shift = ( HANDLE / 2 ) * ( 1 - value / 50 );
	return `calc(${ value }% + ${ Number( shift.toFixed( 2 ) ) }px)`;
}

/**
 * SortCapy: a slider with one handle per value. `children` is what the track
 * shows behind the handles.
 * @param root0
 * @param root0.className
 * @param root0.children
 */
function Slider( {
	className,
	children,
	...props
}: React.ComponentProps< typeof SliderPrimitive.Root > ) {
	return (
		<SliderPrimitive.Root
			data-slot="slider"
			className={ cn(
				'sc:relative sc:flex sc:h-11 sc:w-full sc:touch-none sc:items-center sc:select-none sc:data-[disabled]:opacity-50',
				className
			) }
			{ ...props }
		>
			{ children }
		</SliderPrimitive.Root>
	);
}

function SliderTrack( {
	className,
	...props
}: React.ComponentProps< typeof SliderPrimitive.Track > ) {
	return (
		<SliderPrimitive.Track
			data-slot="slider-track"
			className={ cn(
				'sc:relative sc:h-9 sc:w-full sc:grow sc:overflow-hidden sc:rounded-lg sc:bg-muted',
				className
			) }
			{ ...props }
		/>
	);
}

// A thin bar with a 24 x 44 px hit area, wider on a phone.
const SliderThumb = React.forwardRef<
	React.ComponentRef< typeof SliderPrimitive.Thumb >,
	React.ComponentPropsWithoutRef< typeof SliderPrimitive.Thumb >
>( ( { className, ...props }, ref ) => (
	<SliderPrimitive.Thumb
		ref={ ref }
		data-slot="slider-thumb"
		className={ cn(
			'sc:relative sc:flex sc:h-11 sc:w-6 sc:cursor-ew-resize sc:items-center sc:justify-center sc:rounded-md sc:outline-none sc:before:h-full sc:before:w-1.5 sc:before:rounded-full sc:before:bg-foreground sc:before:content-[""] sc:focus-visible:ring-[3px] sc:focus-visible:ring-ring sc:max-sm:after:absolute sc:max-sm:after:-inset-x-2.5 sc:max-sm:after:inset-y-0 sc:max-sm:after:content-[""]',
			className
		) }
		{ ...props }
	/>
) );
SliderThumb.displayName = 'SliderThumb';

export { Slider, SliderTrack, SliderThumb };
