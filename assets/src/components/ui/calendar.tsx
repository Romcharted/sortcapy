import * as React from 'react';
import { DayPicker, type DayButtonProps } from 'react-day-picker';
import { ChevronDown, ChevronLeft, ChevronRight } from 'lucide-react';

import { buttonVariants } from '@/components/ui/button';
import { locale, weekStart } from '@/lib/locale';
import { cn } from '@/lib/utils';
import { __ } from '@wordpress/i18n';

function format( date: Date, options: Intl.DateTimeFormatOptions ): string {
	return new Intl.DateTimeFormat( locale(), options ).format( date );
}

/**
 * SortCapy: names of days and months come from Intl in the language of the
 * admin (no date-fns locale to bundle), and weeks start as in Settings >
 * General. Months and years are lists: existing content can be years old.
 * @param props Props of react-day-picker.
 */
function Calendar( props: React.ComponentProps< typeof DayPicker > ) {
	const nav = cn(
		buttonVariants( { variant: 'ghost' } ),
		'sc:size-8 sc:p-0 sc:select-none sc:aria-disabled:opacity-50 sc:max-sm:size-11'
	);
	return (
		<DayPicker
			showOutsideDays={ false }
			captionLayout="dropdown"
			weekStartsOn={ weekStart() }
			formatters={ {
				formatWeekdayName: ( date ) =>
					format( date, { weekday: 'narrow' } ),
				formatMonthDropdown: ( date ) =>
					format( date, { month: 'long' } ),
				formatYearDropdown: ( date ) =>
					format( date, { year: 'numeric' } ),
			} }
			labels={ {
				labelNext: () => __( 'Next month', 'sortcapy' ),
				labelPrevious: () => __( 'Previous month', 'sortcapy' ),
				labelMonthDropdown: () => __( 'Month', 'sortcapy' ),
				labelYearDropdown: () => __( 'Year', 'sortcapy' ),
				labelNav: () => __( 'Change month', 'sortcapy' ),
				labelGrid: ( date ) =>
					format( date, { month: 'long', year: 'numeric' } ),
				labelWeekday: ( date ) => format( date, { weekday: 'long' } ),
				labelDayButton: ( date ) =>
					format( date, { dateStyle: 'full' } ),
			} }
			classNames={ {
				root: 'sc:w-fit',
				months: 'sc:relative sc:flex sc:flex-col',
				month: 'sc:flex sc:flex-col sc:gap-3',
				nav: 'sc:absolute sc:inset-x-0 sc:top-0 sc:flex sc:items-center sc:justify-between',
				button_previous: nav,
				button_next: nav,
				month_caption:
					'sc:flex sc:h-8 sc:items-center sc:justify-center sc:px-10 sc:max-sm:h-11',
				dropdowns:
					'sc:relative sc:z-1 sc:flex sc:items-center sc:gap-1.5 sc:text-sm sc:font-medium',
				dropdown_root:
					'sc:relative sc:rounded-md sc:has-focus-visible:ring-[3px] sc:has-focus-visible:ring-ring/50',
				dropdown:
					'sc:absolute sc:inset-0 sc:m-0 sc:w-full sc:max-w-none sc:min-h-0 sc:cursor-pointer sc:opacity-0',
				caption_label:
					'sc:flex sc:h-8 sc:items-center sc:gap-1 sc:rounded-md sc:px-1.5 sc:text-sm sc:font-semibold',
				month_grid: 'sc:border-collapse',
				weekdays: 'sc:flex',
				weekday:
					'sc:w-9 sc:p-0 sc:text-center sc:text-xs sc:font-normal sc:text-muted-foreground sc:max-sm:w-10',
				week: 'sc:mt-1 sc:flex',
				day: 'sc:size-9 sc:p-0 sc:text-center sc:text-sm sc:max-sm:size-10',
				range_start: 'sc:rounded-l-md sc:bg-accent',
				range_middle: 'sc:bg-accent',
				range_end: 'sc:rounded-r-md sc:bg-accent',
				today: 'sc:font-bold sc:underline sc:underline-offset-4',
				disabled: 'sc:opacity-40',
				hidden: 'sc:invisible',
			} }
			components={ {
				Chevron: ( { orientation } ) => {
					let Icon = ChevronDown;
					if ( orientation === 'left' ) {
						Icon = ChevronLeft;
					} else if ( orientation === 'right' ) {
						Icon = ChevronRight;
					}
					return <Icon className="sc:size-4" aria-hidden="true" />;
				},
				DayButton: CalendarDayButton,
			} }
			{ ...props }
		/>
	);
}

function CalendarDayButton( {
	className,
	day: _day,
	modifiers,
	...props
}: DayButtonProps ) {
	const ref = React.useRef< HTMLButtonElement >( null );
	React.useEffect( () => {
		if ( modifiers.focused ) {
			ref.current?.focus();
		}
	}, [ modifiers.focused ] );

	const edge =
		modifiers.range_start ||
		modifiers.range_end ||
		( modifiers.selected && ! modifiers.range_middle );
	return (
		<button
			ref={ ref }
			type="button"
			className={ cn(
				'sc:size-full sc:cursor-pointer sc:rounded-md sc:border-0 sc:bg-transparent sc:p-0 sc:text-sm sc:text-inherit sc:outline-hidden sc:hover:bg-secondary sc:focus-visible:ring-[3px] sc:focus-visible:ring-ring/50 sc:disabled:cursor-default sc:disabled:hover:bg-transparent',
				edge &&
					'sc:bg-primary sc:text-primary-foreground sc:hover:bg-primary/90',
				className
			) }
			{ ...props }
		/>
	);
}

export { Calendar };
