/**
 * WordPress dependencies
 */
import { sprintf, __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { cn } from '@/lib/utils';

/**
 * The name of a row, which opens it: the whole row can be clicked (its row
 * is `sc:relative`), with one stop for the keyboard.
 *
 * @param props           Props.
 * @param props.name      Name; a dash when it has none yet.
 * @param props.problem   What it misses, null when nothing.
 * @param props.className
 * @param props.onClick
 */
export function RowButton( {
	name,
	problem,
	className,
	onClick,
}: {
	name: string;
	problem: string | null;
	className?: string;
	onClick: () => void;
} ) {
	return (
		<div className="sc:flex sc:min-w-0 sc:flex-col sc:gap-0.5 sc:py-1 sc:whitespace-normal">
			<button
				type="button"
				className={ cn(
					'sc:cursor-pointer sc:border-0 sc:bg-transparent sc:p-0 sc:text-left sc:text-sm sc:font-semibold sc:break-words sc:text-foreground sc:outline-none sc:after:absolute sc:after:inset-0 sc:after:content-[""] sc:focus-visible:after:ring-2 sc:focus-visible:after:ring-ring sc:focus-visible:after:ring-inset',
					className
				) }
				aria-label={ sprintf(
					/* translators: %s: name of a category or a label. */
					__( 'Edit %s', 'sortcapy' ),
					name || '—'
				) }
				onClick={ onClick }
			>
				{ name || '—' }
			</button>
			{ problem && (
				<span className="sc:text-xs sc:text-destructive">
					{ problem }
				</span>
			) }
		</div>
	);
}

/**
 * A row opened by its RowButton. On a phone, where cells are stacked, "Edit"
 * sits next to the name.
 */
export const CLICKABLE_ROW =
	'sc:relative sc:max-sm:[&>td:last-child]:absolute sc:max-sm:[&>td:last-child]:top-3 sc:max-sm:[&>td:last-child]:right-0';

/** "Edit", at the end of a row: a hint for the eye, the row is the button. */
export function EditHint() {
	return (
		<span
			aria-hidden="true"
			className="sc:text-sm sc:font-medium sc:text-primary"
		>
			{ __( 'Edit', 'sortcapy' ) }
		</span>
	);
}
