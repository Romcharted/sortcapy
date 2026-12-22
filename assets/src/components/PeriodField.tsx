/**
 * External dependencies
 */
import { useId, useState } from 'react';
import type { DateRange } from 'react-day-picker';
import { CalendarDays } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { Button } from '@/components/ui/button';
import { Calendar } from '@/components/ui/calendar';
import { Label } from '@/components/ui/label';
import {
	Popover,
	PopoverContent,
	PopoverTrigger,
} from '@/components/ui/popover';
import { fromDay, toDay } from '@/lib/dates';
import { formatFullDay } from '@/lib/format';
import { cn } from '@/lib/utils';

/** Two calendar days (YYYY-MM-DD), both included; '' leaves a side open. */
export interface Period {
	after: string;
	before: string;
}

/** WordPress was released in 2003: nothing on a site is older. */
const FIRST_MONTH = new Date( 2003, 0, 1 );

/**
 * A period as a short text.
 *
 * @param period        Period.
 * @param period.after
 * @param period.before
 */
export function periodText( { after, before }: Period ): string {
	if ( after && before ) {
		return after === before
			? formatFullDay( after )
			: sprintf(
					/* translators: 1: first day, 2: last day. */
					__( '%1$s – %2$s', 'sortcapy' ),
					formatFullDay( after ),
					formatFullDay( before )
				);
	}
	if ( after ) {
		/* translators: %s: date. */
		return sprintf( __( 'Since %s', 'sortcapy' ), formatFullDay( after ) );
	}
	if ( before ) {
		/* translators: %s: date. */
		return sprintf( __( 'Until %s', 'sortcapy' ), formatFullDay( before ) );
	}
	return __( 'Any date', 'sortcapy' );
}

/**
 * Usual periods, open until today.
 *
 * @param today Current day.
 */
function shortcuts( today: Date ): Array< { label: string; period: Period } > {
	const since = ( date: Date ): Period => ( {
		after: toDay( date ),
		before: '',
	} );
	const [ year, month, day ] = [
		today.getFullYear(),
		today.getMonth(),
		today.getDate(),
	];
	return [
		{
			label: __( 'Any date', 'sortcapy' ),
			period: { after: '', before: '' },
		},
		{
			label: __( 'Last 30 days', 'sortcapy' ),
			period: since( new Date( year, month, day - 29 ) ),
		},
		{
			label: __( 'Last 12 months', 'sortcapy' ),
			period: since( new Date( year - 1, month, day ) ),
		},
		{
			label: __( 'This year', 'sortcapy' ),
			period: since( new Date( year, 0, 1 ) ),
		},
	];
}

/**
 * The one way to choose dates: a button that says the period, and a
 * calendar with shortcuts. Two clicks choose a first and a last day; the
 * native date fields follow the language of the browser instead of the
 * site's.
 *
 * @param root0
 * @param root0.value     Current period.
 * @param root0.onChange  Called with a complete period.
 * @param root0.label     Visible label.
 * @param root0.className Class of the button.
 */
export function PeriodField( {
	value,
	onChange,
	label = __( 'Period', 'sortcapy' ),
	className,
}: {
	value: Period;
	onChange: ( period: Period ) => void;
	label?: string;
	className?: string;
} ) {
	const id = useId();
	const [ open, setOpen ] = useState( false );
	// First day chosen, waiting for the last one.
	const [ start, setStart ] = useState< Date | null >( null );
	const today = new Date();

	const apply = ( period: Period ) => {
		setStart( null );
		setOpen( false );
		onChange( period );
	};

	const from = fromDay( value.after );
	const to = fromDay( value.before );
	const selected: DateRange | undefined = start
		? { from: start, to: undefined }
		: ( from || to ) && {
				from: from ?? FIRST_MONTH,
				to: to ?? today,
			};

	return (
		<div className="sc:flex sc:flex-col sc:gap-1.5">
			<Label htmlFor={ id }>{ label }</Label>
			<Popover
				open={ open }
				onOpenChange={ ( next ) => {
					setStart( null );
					setOpen( next );
				} }
			>
				<PopoverTrigger asChild>
					<Button
						id={ id }
						type="button"
						variant="outline"
						aria-label={ sprintf(
							/* translators: 1: name of the field, 2: its value. */
							__( '%1$s: %2$s', 'sortcapy' ),
							label,
							periodText( value )
						) }
						className={ cn(
							'sc:justify-between sc:border-input sc:bg-card sc:font-normal sc:max-sm:h-11',
							className
						) }
					>
						<span className="sc:truncate">
							{ periodText( value ) }
						</span>
						<CalendarDays
							className="sc:text-muted-foreground"
							aria-hidden="true"
						/>
					</Button>
				</PopoverTrigger>
				<PopoverContent
					aria-label={ label }
					className="sc:flex sc:w-fit sc:max-w-[calc(100vw-1rem)] sc:flex-col sc:gap-3"
				>
					<div className="sc:grid sc:grid-cols-2 sc:gap-2">
						{ shortcuts( today ).map( ( shortcut ) => (
							<Button
								key={ shortcut.label }
								type="button"
								size="sm"
								variant="outline"
								className="sc:max-sm:h-11"
								onClick={ () => apply( shortcut.period ) }
							>
								{ shortcut.label }
							</Button>
						) ) }
					</div>
					<Calendar
						mode="range"
						selected={ selected }
						onSelect={ ( _range, day ) => {
							if ( ! start ) {
								setStart( day );
								return;
							}
							const [ first, last ] =
								day < start ? [ day, start ] : [ start, day ];
							apply( {
								after: toDay( first ),
								before: toDay( last ),
							} );
						} }
						defaultMonth={ to ?? from ?? today }
						startMonth={ FIRST_MONTH }
						endMonth={ today }
						disabled={ { after: today } }
					/>
					<p
						className="sc:m-0 sc:text-xs sc:text-muted-foreground"
						aria-live="polite"
					>
						{ start
							? sprintf(
									/* translators: %s: first day of the period. */
									__(
										'From %s: now choose the last day.',
										'sortcapy'
									),
									formatFullDay( toDay( start ) )
								)
							: __(
									'Choose the first day, then the last one.',
									'sortcapy'
								) }
					</p>
				</PopoverContent>
			</Popover>
		</div>
	);
}
