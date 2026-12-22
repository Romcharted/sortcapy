/**
 * External dependencies
 */
import { ChevronDown } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { ReviewCategory } from '@/api/review';
import { Button } from '@/components/ui/button';
import {
	DropdownMenu,
	DropdownMenuContent,
	DropdownMenuItem,
	DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { cn } from '@/lib/utils';

/**
 * A button that lists categories, each with what choosing it does on the
 * site. Nothing is chosen in advance.
 *
 * @param root0
 * @param root0.children   Text of the button.
 * @param root0.label      Accessible name; it starts with the text.
 * @param root0.categories Categories offered.
 * @param root0.primary    Whether it is the main action of its row.
 * @param root0.disabled
 * @param root0.title      Why it is disabled.
 * @param root0.className
 * @param root0.onChoose   Called with the identifier of the category.
 */
export function CategoryMenu( {
	children,
	label,
	categories,
	primary = false,
	disabled,
	title,
	className,
	onChoose,
}: {
	children: string;
	label?: string;
	categories: ReviewCategory[];
	primary?: boolean;
	disabled?: boolean;
	title?: string;
	className?: string;
	onChoose: ( category: string ) => void;
} ) {
	return (
		<DropdownMenu>
			<DropdownMenuTrigger asChild>
				<Button
					type="button"
					size="sm"
					variant={ primary ? 'default' : 'outline' }
					disabled={ disabled || categories.length === 0 }
					aria-label={ label }
					title={ title }
					className={ className }
				>
					{ children }
					<ChevronDown aria-hidden="true" />
				</Button>
			</DropdownMenuTrigger>
			<DropdownMenuContent
				align="end"
				aria-label={ __( 'Categories', 'sortcapy' ) }
			>
				{ categories.map( ( category ) => (
					<DropdownMenuItem
						key={ category.id }
						className={ cn(
							'sc:flex-col sc:items-start sc:gap-0'
						) }
						onSelect={ () => onChoose( category.id ) }
					>
						<span>{ category.label }</span>
						<span className="sc:text-xs sc:text-muted-foreground">
							{ category.action_label }
						</span>
					</DropdownMenuItem>
				) ) }
			</DropdownMenuContent>
		</DropdownMenu>
	);
}

/**
 * "Not spam": applies the only other category at once, or asks which one.
 *
 * @param root0
 * @param root0.name       Name of the item, for screen readers.
 * @param root0.categories Categories that are not spam.
 * @param root0.disabled
 * @param root0.className
 * @param root0.onChoose
 */
export function NotSpamButton( {
	name,
	categories,
	disabled,
	className,
	onChoose,
}: {
	name?: string;
	categories: ReviewCategory[];
	disabled?: boolean;
	className?: string;
	onChoose: ( category: string ) => void;
} ) {
	const text = __( 'Not spam', 'sortcapy' );
	const label = name ? `${ text }: ${ name }` : undefined;
	const [ only ] = categories;
	if ( only && categories.length === 1 ) {
		return (
			<Button
				type="button"
				size="sm"
				disabled={ disabled }
				aria-label={ label }
				title={ only.action_label }
				className={ className }
				onClick={ () => onChoose( only.id ) }
			>
				{ text }
			</Button>
		);
	}
	return (
		<CategoryMenu
			primary
			label={ label }
			categories={ categories }
			disabled={ disabled }
			className={ className }
			onChoose={ onChoose }
		>
			{ text }
		</CategoryMenu>
	);
}
