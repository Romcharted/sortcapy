/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { cn } from '@/lib/utils';

export interface Bar {
	key: string;
	/** Category name (axis label). */
	label: string;
	value: number;
	/** Formatted value, shown in the tooltip and the table. */
	display: string;
	/** Extra line in the tooltip and the table. */
	detail?: string;
	/** Reference value drawn as a thin tick (same scale as value). */
	marker?: number | null;
	/** Formatted marker value, for the table. */
	markerDisplay?: string;
}

interface BarChartProps {
	title: string;
	bars: Bar[];
	/** Highest value of the scale; defaults to the largest bar. */
	max?: number;
	orientation?: 'vertical' | 'horizontal';
	/** Name of the marker, for the legend and the table. */
	markerLabel?: string;
	/** Header of the value column of the table. */
	valueLabel?: string;
	className?: string;
}

/**
 * A single-series bar chart drawn with CSS (no chart library): thin bars in
 * the primary colour on a recessive track, 4 px rounded data ends anchored to
 * the baseline, a 2 px gap between bars, a tooltip on hover and keyboard
 * focus, and the same figures in a table for screen readers. The title
 * names the series, so there is no legend box; an optional marker gets one.
 *
 * @param props Props.
 */
export function BarChart( props: BarChartProps ) {
	const {
		title,
		bars,
		orientation = 'vertical',
		markerLabel,
		valueLabel = __( 'Value', 'sortcapy' ),
		className,
	} = props;
	const max = Math.max(
		props.max ?? 0,
		...bars.map( ( bar ) => Math.max( bar.value, bar.marker ?? 0 ) ),
		1e-9
	);
	const share = ( value: number ) =>
		`${ Math.min( 100, ( value / max ) * 100 ) }%`;

	return (
		<figure
			className={ cn(
				'sc:relative sc:m-0 sc:flex sc:min-w-0 sc:flex-col sc:gap-2',
				className
			) }
		>
			<figcaption className="sc:flex sc:flex-wrap sc:items-center sc:justify-between sc:gap-2 sc:text-sm sc:font-medium">
				{ title }
				{ markerLabel && (
					<span className="sc:flex sc:items-center sc:gap-1.5 sc:text-xs sc:font-normal sc:text-muted-foreground">
						<span
							className="sc:inline-block sc:h-3 sc:w-0.5 sc:bg-foreground"
							aria-hidden="true"
						/>
						{ markerLabel }
					</span>
				) }
			</figcaption>

			{ orientation === 'vertical' ? (
				<div aria-hidden="true">
					<div className="sc:flex sc:h-40 sc:items-end sc:gap-0.5 sc:border-b sc:border-border">
						{ bars.map( ( bar, index ) => (
							<div
								key={ bar.key }
								className="sc:group sc:relative sc:flex sc:h-full sc:min-w-0 sc:flex-1 sc:items-end"
								data-testid="sortcapy-bar"
							>
								<div
									className={ cn(
										'sc:w-full sc:rounded-t sc:bg-primary',
										bar.value > 0 && 'sc:min-h-0.5'
									) }
									style={ { height: share( bar.value ) } }
								/>
								<span
									className={ cn(
										'sc:pointer-events-none sc:absolute sc:bottom-full sc:z-10 sc:mb-1 sc:hidden sc:w-max sc:max-w-48 sc:rounded-md sc:border sc:bg-popover sc:px-2 sc:py-1 sc:text-xs sc:text-popover-foreground sc:shadow-md sc:group-hover:block',
										// Opens towards the middle of the chart, never past its edge.
										index < bars.length / 2
											? 'sc:left-0'
											: 'sc:right-0'
									) }
								>
									<span className="sc:block sc:font-medium">
										{ bar.label }
									</span>
									{ bar.display }
									{ bar.detail && (
										<span className="sc:block sc:text-muted-foreground">
											{ bar.detail }
										</span>
									) }
								</span>
							</div>
						) ) }
					</div>
					<div className="sc:mt-1 sc:flex sc:justify-between sc:text-xs sc:text-muted-foreground">
						<span>{ bars[ 0 ]?.label }</span>
						{ bars.length > 2 && (
							<span>
								{ bars[ Math.floor( bars.length / 2 ) ]?.label }
							</span>
						) }
						<span>{ bars[ bars.length - 1 ]?.label }</span>
					</div>
				</div>
			) : (
				<div
					className="sc:flex sc:flex-col sc:gap-1.5"
					aria-hidden="true"
				>
					{ bars.map( ( bar ) => (
						<div
							key={ bar.key }
							className="sc:group sc:relative sc:grid sc:grid-cols-[minmax(5rem,10rem)_1fr_auto] sc:items-center sc:gap-3 sc:text-sm"
							data-testid="sortcapy-bar"
						>
							<span className="sc:truncate sc:text-muted-foreground">
								{ bar.label }
							</span>
							<div className="sc:relative sc:h-3 sc:rounded sc:bg-muted">
								<div
									className="sc:h-full sc:rounded-r sc:bg-primary"
									style={ { width: share( bar.value ) } }
								/>
								{ bar.marker !== undefined &&
									bar.marker !== null && (
										<span
											className="sc:absolute sc:-top-1 sc:h-5 sc:w-0.5 sc:bg-foreground"
											style={ {
												left: share( bar.marker ),
											} }
										/>
									) }
							</div>
							<span className="sc:text-right sc:tabular-nums">
								{ bar.display }
							</span>
							{ bar.detail && (
								<span className="sc:pointer-events-none sc:absolute sc:right-0 sc:bottom-full sc:z-10 sc:mb-1 sc:hidden sc:w-max sc:max-w-full sc:rounded-md sc:border sc:bg-popover sc:px-2 sc:py-1 sc:text-xs sc:text-popover-foreground sc:shadow-md sc:group-hover:block">
									{ bar.detail }
								</span>
							) }
						</div>
					) ) }
				</div>
			) }

			{ /* On a wrapper: a table ignores the 1 px width of sr-only. */ }
			<div className="sc:sr-only">
				<table>
					<caption>{ title }</caption>
					<thead>
						<tr>
							<th scope="col">
								{ __( 'Category', 'sortcapy' ) }
							</th>
							<th scope="col">{ valueLabel }</th>
							{ markerLabel && (
								<th scope="col">{ markerLabel }</th>
							) }
							<th scope="col">{ __( 'Details', 'sortcapy' ) }</th>
						</tr>
					</thead>
					<tbody>
						{ bars.map( ( bar ) => (
							<tr key={ bar.key }>
								<th scope="row">{ bar.label }</th>
								<td>{ bar.display }</td>
								{ markerLabel && (
									<td>
										{ bar.marker === undefined ||
										bar.marker === null
											? '—'
											: ( bar.markerDisplay ??
												String( bar.marker ) ) }
									</td>
								) }
								<td>{ bar.detail ?? '' }</td>
							</tr>
						) ) }
					</tbody>
				</table>
			</div>
		</figure>
	);
}
