/**
 * External dependencies
 */
import type { AnchorHTMLAttributes, ReactNode } from 'react';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Skeleton } from '@/components/ui/skeleton';
import { cn } from '@/lib/utils';

/**
 * A titled card of the Overview.
 *
 * @param root0
 * @param root0.title
 * @param root0.aside     Link or legend on the right of the title.
 * @param root0.testId
 * @param root0.className
 * @param root0.children
 */
export function Panel( {
	title,
	aside,
	testId,
	className,
	children,
}: {
	title: string;
	aside?: ReactNode;
	testId?: string;
	className?: string;
	children: ReactNode;
} ) {
	return (
		<Card
			className={ cn(
				'sc:min-w-0 sc:gap-4 sc:px-5 sc:py-5 sc:max-sm:px-4',
				className
			) }
			data-testid={ testId }
		>
			<div className="sc:flex sc:min-h-6 sc:flex-wrap sc:items-center sc:justify-between sc:gap-x-4 sc:gap-y-1">
				<h2 className="sc:text-base sc:font-semibold">{ title }</h2>
				{ aside }
			</div>
			{ children }
		</Card>
	);
}

/**
 * A text link with a target large enough for a finger.
 *
 * @param root0           Attributes of the link.
 * @param root0.className
 * @param root0.children
 */
export function TextLink( {
	className,
	children,
	...props
}: AnchorHTMLAttributes< HTMLAnchorElement > ) {
	return (
		<a
			className={ cn(
				'sc:inline-flex sc:min-h-6 sc:w-fit sc:items-center sc:rounded-sm sc:text-sm sc:text-primary sc:underline sc:underline-offset-4 sc:outline-none sc:hover:no-underline sc:focus-visible:ring-2 sc:focus-visible:ring-ring sc:max-sm:min-h-11',
				className
			) }
			{ ...props }
		>
			{ children }
		</a>
	);
}

/**
 * Grey lines in place of the content of a panel.
 *
 * @param root0
 * @param root0.label What loads, for screen readers.
 */
export function PanelLoading( { label }: { label: string } ) {
	return (
		<div role="status" className="sc:relative sc:flex sc:flex-col sc:gap-3">
			<span className="sc:sr-only">{ label }</span>
			{ [ 0, 1, 2 ].map( ( line ) => (
				<Skeleton key={ line } className="sc:h-9 sc:w-full" />
			) ) }
		</div>
	);
}

/**
 * One panel could not be loaded; the rest of the page still stands.
 *
 * @param root0
 * @param root0.title
 * @param root0.message Message of the server.
 * @param root0.onRetry
 */
export function PanelError( {
	title,
	message,
	onRetry,
}: {
	title: string;
	message: string;
	onRetry: () => void;
} ) {
	return (
		<div role="alert" className="sc:flex sc:flex-col sc:gap-3">
			<p className="sc:text-sm">
				<span className="sc:block sc:font-medium sc:text-destructive">
					{ title }
				</span>
				<span className="sc:text-muted-foreground">{ message }</span>
			</p>
			<Button
				type="button"
				size="sm"
				variant="outline"
				className="sc:w-fit sc:max-sm:h-11"
				onClick={ onRetry }
			>
				{ __( 'Try again', 'sortcapy' ) }
			</Button>
		</div>
	);
}
