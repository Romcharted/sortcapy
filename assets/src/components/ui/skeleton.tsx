import * as React from 'react';
import { cn } from '@/lib/utils';

function Skeleton( { className, ...props }: React.ComponentProps< 'div' > ) {
	return (
		<div
			data-slot="skeleton"
			className={ cn(
				'sc:animate-pulse sc:rounded-md sc:bg-secondary sc:motion-reduce:animate-none',
				className
			) }
			{ ...props }
		/>
	);
}

export { Skeleton };
