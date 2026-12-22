/**
 * External dependencies
 */
import { useState, type KeyboardEvent } from 'react';

/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { formatDay, formatNumber } from '@/lib/format';
import { cn } from '@/lib/utils';
import type { DayVolume, IntegrationVolume } from './overview';

/**
 * Items sorted each day, drawn with CSS: the busiest integration at the
 * bottom of the bar, the others above it. One day shows its figures under
 * the pointer, on a tap, or with the arrow keys; screen readers also get
 * every day in a table.
 *
 * @param root0
 * @param root0.title   Name of the chart.
 * @param root0.days    Days, oldest first.
 * @param root0.volumes Integrations, in the order of the counts of a day.
 */
export function DailyChart( {
	title,
	days,
	volumes,
}: {
	title: string;
	days: DayVolume[];
	volumes: IntegrationVolume[];
} ) {
	const [ active, setActive ] = useState< number | null >( null );
	const last = days.length - 1;
	const max = Math.max( ...days.map( ( day ) => day.sorted ), 1 );
	const shown = active === null ? undefined : days[ active ];

	const total = ( day: DayVolume ) =>
		sprintf(
			/* translators: %s: number of items. */
			_n( '%s item', '%s items', day.sorted, 'sortcapy' ),
			formatNumber( day.sorted )
		);
	const detail = ( day: DayVolume ) =>
		volumes.flatMap( ( { id, label }, index ) => {
			const count = day.counts[ index ] ?? 0;
			return count > 0
				? [ { id, text: `${ label }: ${ formatNumber( count ) }` } ]
				: [];
		} );
	const spoken = ( day: DayVolume ) =>
		[
			`${ formatDay( day.date ) }: ${ total( day ) }`,
			...detail( day ).map( ( { text } ) => text ),
		].join( ', ' );

	const onKeyDown = ( event: KeyboardEvent ) => {
		const from = active ?? last;
		const target = {
			ArrowLeft: from - 1,
			ArrowDown: from - 1,
			ArrowRight: from + 1,
			ArrowUp: from + 1,
			Home: 0,
			End: last,
		}[ event.key ];
		if ( event.key === 'Escape' ) {
			setActive( null );
		} else if ( target !== undefined ) {
			event.preventDefault();
			setActive( Math.min( last, Math.max( 0, target ) ) );
		}
	};

	const current = days[ active ?? last ];

	return (
		<figure className="sc:relative sc:m-0 sc:flex sc:min-w-0 sc:flex-1 sc:flex-col sc:gap-1.5">
			<div
				role="slider"
				tabIndex={ 0 }
				aria-label={ title }
				aria-readonly="true"
				aria-valuemin={ 1 }
				aria-valuemax={ days.length }
				aria-valuenow={ ( active ?? last ) + 1 }
				aria-valuetext={ current && spoken( current ) }
				className="sc:relative sc:flex sc:min-h-40 sc:flex-1 sc:rounded-sm sc:border-b sc:outline-none sc:focus-visible:ring-2 sc:focus-visible:ring-ring sc:focus-visible:ring-offset-4 sc:focus-visible:ring-offset-card"
				onKeyDown={ onKeyDown }
				onFocus={ () => setActive( ( index ) => index ?? last ) }
				onBlur={ () => setActive( null ) }
				onPointerLeave={ ( event ) => {
					// A finger leaves as soon as it lifts: the tap must stay.
					if ( event.pointerType === 'mouse' ) {
						setActive( null );
					}
				} }
			>
				{ days.map( ( day, index ) => {
					const main = day.counts[ 0 ] ?? 0;
					const others = day.sorted - main;
					return (
						<div
							key={ day.date }
							className={ cn(
								'sc:flex sc:min-w-0 sc:flex-1 sc:flex-col sc:justify-end sc:gap-px sc:rounded-t-[3px]',
								days.length > 31 ? 'sc:px-px' : 'sc:px-0.5',
								index === active && 'sc:bg-muted'
							) }
							data-testid="sortcapy-day"
							onPointerEnter={ () => setActive( index ) }
							onPointerDown={ () => setActive( index ) }
						>
							{ others > 0 && (
								<div
									className="sc:min-h-0.5 sc:rounded-t-[3px] sc:bg-primary/70"
									style={ {
										height: `${ ( others / max ) * 100 }%`,
									} }
								/>
							) }
							{ main > 0 && (
								<div
									className={ cn(
										'sc:min-h-0.5 sc:bg-primary',
										others === 0 && 'sc:rounded-t-[3px]'
									) }
									style={ {
										height: `${ ( main / max ) * 100 }%`,
									} }
								/>
							) }
						</div>
					);
				} ) }
				{ shown && active !== null && (
					<div
						aria-hidden="true"
						data-testid="sortcapy-day-tooltip"
						className="sc:pointer-events-none sc:absolute sc:bottom-full sc:z-10 sc:mb-1 sc:w-max sc:max-w-56 sc:rounded-md sc:border sc:bg-popover sc:px-2.5 sc:py-1.5 sc:text-xs sc:text-popover-foreground sc:shadow-md"
						// Opens towards the middle, never past the edge.
						style={
							active < days.length / 2
								? {
										left: `${
											( active / days.length ) * 100
										}%`,
									}
								: {
										right: `${
											( ( last - active ) /
												days.length ) *
											100
										}%`,
									}
						}
					>
						<span className="sc:block sc:font-medium">
							{ formatDay( shown.date ) }
						</span>
						<span className="sc:block">{ total( shown ) }</span>
						{ volumes.length > 1 &&
							detail( shown ).map( ( { id, text } ) => (
								<span
									key={ id }
									className="sc:block sc:text-muted-foreground"
								>
									{ text }
								</span>
							) ) }
					</div>
				) }
			</div>
			<div
				className="sc:flex sc:justify-between sc:text-xs sc:text-muted-foreground"
				aria-hidden="true"
			>
				<span>{ formatDay( days[ 0 ]?.date ?? '' ) }</span>
				<span>{ formatDay( days[ last ]?.date ?? '' ) }</span>
			</div>

			{ /* On a wrapper: a table ignores the 1 px width of sr-only. */ }
			<div className="sc:sr-only">
				<table>
					<caption>{ title }</caption>
					<thead>
						<tr>
							<th scope="col">{ __( 'Day', 'sortcapy' ) }</th>
							<th scope="col">{ __( 'Total', 'sortcapy' ) }</th>
							{ volumes.map( ( { id, label } ) => (
								<th key={ id } scope="col">
									{ label }
								</th>
							) ) }
						</tr>
					</thead>
					<tbody>
						{ days.map( ( day ) => (
							<tr key={ day.date }>
								<th scope="row">{ formatDay( day.date ) }</th>
								<td>{ formatNumber( day.sorted ) }</td>
								{ volumes.map( ( { id }, index ) => (
									<td key={ id }>
										{ formatNumber(
											day.counts[ index ] ?? 0
										) }
									</td>
								) ) }
							</tr>
						) ) }
					</tbody>
				</table>
			</div>
		</figure>
	);
}
