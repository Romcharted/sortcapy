/**
 * External dependencies
 */
import { useState } from 'react';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { SourceInfo } from '@/api/sources';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
	Slider,
	SliderThumb,
	SliderTrack,
	handlePosition,
} from '@/components/ui/slider';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { formatPercent } from '@/lib/format';
import { cn } from '@/lib/utils';
import { ownThresholdValid, thresholdCategories, type Draft } from './draft';
import { LEVELS, levelOf, levelThresholds, type Level } from './levels';

const ACCURACY_URL = 'admin.php?page=sortcapy-quality';

/** Narrower than this (in percent), a zone does not show its name. */
const ROOM = 14;

function levelLabel( level: Level ): string {
	const labels: Record< Level, string > = {
		careful: __( 'Careful', 'sortcapy' ),
		balanced: __( 'Balanced', 'sortcapy' ),
		autonomous: __( 'Autonomous', 'sortcapy' ),
	};
	return labels[ level ];
}

/**
 * When SortCapy acts on its own: three levels, or two handles on the
 * confidence of the model, and what happens on each side of them.
 *
 * @param props          Props.
 * @param props.source   Integration.
 * @param props.draft    Draft.
 * @param props.onChange Called with what changed.
 */
export function SensitivityTab( {
	source,
	draft,
	onChange,
}: {
	source: SourceInfo;
	draft: Draft;
	onChange: ( changes: Partial< Draft > ) => void;
} ) {
	const { floor, auto } = draft;
	// Decided once: clearing the last value must not fold the list.
	const [ expanded ] = useState( () =>
		Object.values( draft.own ).some( Boolean )
	);
	const levels = levelThresholds( source.defaults );
	const level = levelOf( draft, levels );
	const from = formatPercent( floor / 100 );
	const to = formatPercent( auto / 100 );
	const spam = source.outcomes.some( ( outcome ) => outcome.id === 'spam' );
	const categories = thresholdCategories( source, draft );
	const ownValid = categories.every( ( { id } ) =>
		ownThresholdValid( draft.own[ id ] ?? '', floor )
	);

	const zones = [
		{
			id: 'review',
			name: __( 'You check', 'sortcapy' ),
			range: sprintf(
				/* translators: %s: confidence percentage, e.g. 60%. */
				__( 'below %s', 'sortcapy' ),
				from
			),
			text: __( 'The item waits for you in To review.', 'sortcapy' ),
			style: { left: 0, width: handlePosition( floor ) },
			size: floor,
			color: 'sc:bg-warning/45 sc:text-warning-foreground',
		},
		{
			id: 'cautious',
			name: __( 'Cautious action', 'sortcapy' ),
			range: sprintf(
				/* translators: 1: confidence percentage, e.g. 60%, 2: confidence percentage, e.g. 85%. */
				__( 'from %1$s to %2$s', 'sortcapy' ),
				from,
				to
			),
			text: spam
				? __(
						'Spam is set aside instead of deleted; the rest stays as WordPress decided.',
						'sortcapy'
					)
				: __(
						'A more cautious version of the action is applied.',
						'sortcapy'
					),
			style: {
				left: handlePosition( floor ),
				right: `calc(100% - ${ handlePosition( auto ) })`,
			},
			size: auto - floor,
			color: 'sc:bg-accent sc:text-accent-foreground',
		},
		{
			id: 'alone',
			name: __( 'On its own', 'sortcapy' ),
			range: sprintf(
				/* translators: %s: confidence percentage, e.g. 85%. */
				__( 'from %s', 'sortcapy' ),
				to
			),
			text: __(
				'The action of the category is applied at once.',
				'sortcapy'
			),
			style: { left: handlePosition( auto ), right: 0 },
			size: 100 - auto,
			color: 'sc:bg-primary sc:text-primary-foreground',
		},
	];

	return (
		<section
			className="sc:flex sc:flex-col sc:gap-5 sc:rounded-xl sc:border sc:bg-card sc:p-5 sc:shadow-sm sc:max-sm:p-4"
			aria-labelledby="sortcapy-sensitivity"
		>
			<div className="sc:flex sc:flex-wrap sc:items-center sc:justify-between sc:gap-3">
				<h2
					id="sortcapy-sensitivity"
					className="sc:m-0 sc:text-base sc:font-semibold sc:text-foreground"
				>
					{ __( 'When does SortCapy act on its own?', 'sortcapy' ) }
				</h2>
				<div className="sc:flex sc:flex-wrap sc:items-center sc:gap-3 sc:max-sm:w-full">
					{ level === '' && (
						<span
							className="sc:text-sm sc:text-muted-foreground"
							data-testid="sortcapy-custom-level"
						>
							{ __( 'Your own setting', 'sortcapy' ) }
						</span>
					) }
					<ToggleGroup
						value={ level }
						onValueChange={ ( value ) =>
							onChange( levels[ value as Level ] )
						}
						aria-label={ __( 'Level', 'sortcapy' ) }
						className="sc:max-sm:w-full sc:max-sm:*:flex-1"
					>
						{ LEVELS.map( ( item ) => (
							<ToggleGroupItem key={ item } value={ item }>
								{ levelLabel( item ) }
							</ToggleGroupItem>
						) ) }
					</ToggleGroup>
				</div>
			</div>

			<div className="sc:flex sc:flex-col sc:gap-1">
				<Slider
					value={ [ floor, auto ] }
					min={ 0 }
					max={ 100 }
					step={ 1 }
					onValueChange={ ( [ low = floor, high = auto ] ) =>
						onChange( { floor: low, auto: high } )
					}
				>
					<SliderTrack>
						{ zones.map( ( zone ) => (
							<span
								key={ zone.id }
								aria-hidden="true"
								style={ zone.style }
								className={ cn(
									'sc:absolute sc:inset-y-0 sc:flex sc:items-center sc:justify-center sc:overflow-hidden sc:text-xs sc:font-semibold sc:whitespace-nowrap',
									zone.color
								) }
							>
								{ zone.size >= ROOM && (
									<span className="sc:max-sm:hidden">
										{ zone.name }
									</span>
								) }
							</span>
						) ) }
					</SliderTrack>
					<SliderThumb
						aria-label={ __( 'Cautious action from', 'sortcapy' ) }
						aria-valuetext={ from }
					/>
					<SliderThumb
						aria-label={ __( 'On its own from', 'sortcapy' ) }
						aria-valuetext={ to }
					/>
				</Slider>
				<div
					aria-hidden="true"
					className="sc:flex sc:justify-between sc:text-xs sc:text-muted-foreground"
				>
					<span>
						{ sprintf(
							/* translators: %s: 0%. */
							__( 'Not sure (%s)', 'sortcapy' ),
							formatPercent( 0 )
						) }
					</span>
					<span>
						{ sprintf(
							/* translators: %s: 100%. */
							__( 'Certain (%s)', 'sortcapy' ),
							formatPercent( 1 )
						) }
					</span>
				</div>
			</div>

			<dl
				className="sc:m-0 sc:grid sc:gap-x-5 sc:gap-y-3 sc:sm:grid-cols-3"
				data-testid="sortcapy-zones"
			>
				{ zones.map( ( zone ) => (
					<div key={ zone.id } className="sc:flex sc:gap-2.5">
						<span
							aria-hidden="true"
							className={ cn(
								'sc:mt-1 sc:size-3 sc:shrink-0 sc:rounded-sm sc:border sc:border-input',
								zone.color
							) }
						/>
						<div className="sc:flex sc:flex-col sc:gap-0.5 sc:text-sm">
							<dt className="sc:font-semibold">
								{ sprintf(
									/* translators: 1: what happens, e.g. You check, 2: range of confidence, e.g. below 60%. */
									__( '%1$s: %2$s', 'sortcapy' ),
									zone.name,
									zone.range
								) }
							</dt>
							<dd className="sc:m-0 sc:text-muted-foreground">
								{ zone.text }
							</dd>
						</div>
					</div>
				) ) }
			</dl>
			<p className="sc:m-0 sc:text-sm">
				<a
					href={ ACCURACY_URL }
					className="sc:inline-flex sc:min-h-6 sc:items-center sc:font-medium sc:text-primary sc:underline sc:underline-offset-4 sc:max-sm:min-h-11"
				>
					{ __(
						'See the thresholds your corrections suggest',
						'sortcapy'
					) }
				</a>
			</p>

			{ categories.length > 0 && (
				<details
					className="sc:border-t sc:pt-4 sc:text-sm"
					open={ expanded }
					data-testid="sortcapy-category-thresholds"
				>
					<summary className="sc:cursor-pointer sc:py-1 sc:font-semibold sc:max-sm:py-3">
						{ __(
							'A different threshold for a category',
							'sortcapy'
						) }
					</summary>
					<p className="sc:mt-1 sc:mb-3 sc:text-muted-foreground">
						{ sprintf(
							/* translators: %s: confidence percentage, e.g. 85%. */
							__(
								'SortCapy acts on its own from this confidence for the category. Empty: %s, as above.',
								'sortcapy'
							),
							to
						) }
					</p>
					<div className="sc:grid sc:gap-3 sc:sm:grid-cols-2 sc:lg:grid-cols-3">
						{ categories.map( ( category ) => {
							const id = `sortcapy-own-${ category.id }`;
							const value = draft.own[ category.id ] ?? '';
							return (
								<div
									key={ category.id }
									className="sc:flex sc:items-center sc:justify-between sc:gap-3"
								>
									<Label
										htmlFor={ id }
										className="sc:min-w-0 sc:font-normal"
									>
										{ category.label || category.id }
									</Label>
									<span className="sc:flex sc:shrink-0 sc:items-center sc:gap-1.5">
										<Input
											id={ id }
											type="number"
											inputMode="numeric"
											min={ floor }
											max={ 100 }
											step={ 1 }
											placeholder={ String( auto ) }
											value={ value }
											aria-invalid={
												! ownThresholdValid(
													value,
													floor
												)
											}
											className="sc:w-20 sc:text-right sc:max-sm:h-11"
											onChange={ ( event ) =>
												onChange( {
													own: {
														...draft.own,
														[ category.id ]:
															event.target.value,
													},
												} )
											}
										/>
										<span aria-hidden="true">%</span>
									</span>
								</div>
							);
						} ) }
					</div>
					{ ! ownValid && (
						<p
							role="alert"
							className="sc:mt-3 sc:mb-0 sc:text-destructive"
						>
							{ sprintf(
								/* translators: %s: confidence percentage, e.g. 60%. */
								__(
									'Use numbers from %s, the first handle, to 100.',
									'sortcapy'
								),
								from
							) }
						</p>
					) }
				</details>
			) }
		</section>
	);
}
