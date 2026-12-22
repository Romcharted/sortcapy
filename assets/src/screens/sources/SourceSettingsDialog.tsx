/**
 * External dependencies
 */
import { useState } from 'react';
import { CircleAlert, Loader2 } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	resetSource,
	updateSource,
	type SourceInfo,
	type SourceValues,
} from '@/api/sources';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
	Dialog,
	DialogContent,
	DialogDescription,
	DialogFooter,
	DialogHeader,
	DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useDiscardGuard } from '@/hooks/useDiscardGuard';
import { errorMessage } from '@/lib/errors';
import { CategoryEditor, type DraftCategory } from './CategoryEditor';
import { FlagEditor, type DraftFlag } from './FlagEditor';
import { SourceFields, type Options } from './SourceFields';

type Draft = {
	auto: string;
	floor: string;
	/** Category identifier => own automatic threshold in %, '' for none. */
	own: Record< string, string >;
	categories: DraftCategory[];
	options: Options;
	flags: DraftFlag[];
};

function draftFrom( values: SourceValues ): Draft {
	return {
		auto: String( Math.round( values.auto_threshold * 100 ) ),
		floor: String( Math.round( values.review_floor * 100 ) ),
		own: Object.fromEntries(
			Object.entries( values.category_thresholds ?? {} ).map(
				( [ id, threshold ] ) => [
					id,
					String( Math.round( threshold * 100 ) ),
				]
			)
		),
		categories: values.categories.map( ( category ) => ( {
			...category,
			key: category.id,
			isNew: false,
		} ) ),
		options: { ...values.options },
		flags: ( values.flags ?? [] ).map( ( flag ) => ( {
			...flag,
			key: flag.id,
			isNew: false,
			threshold: String( Math.round( flag.threshold * 100 ) ),
		} ) ),
	};
}

/**
 * Thresholds, own settings (Source API 1.2) and categories of one Source.
 * Categories computed by the Source (the terms of a taxonomy) are listed
 * read-only. The server validates everything again and its message is shown
 * as is.
 *
 * @param props         Props.
 * @param props.source  Source being edited.
 * @param props.onClose Called when the dialog closes without saving.
 * @param props.onSaved Called with the saved Source.
 */
export function SourceSettingsDialog( {
	source,
	onClose,
	onSaved,
}: {
	source: SourceInfo;
	onClose: () => void;
	onSaved: ( source: SourceInfo ) => void;
} ) {
	const [ initial ] = useState< Draft >( () => draftFrom( source.settings ) );
	const [ draft, setDraft ] = useState< Draft >( initial );
	const { close, question } = useDiscardGuard(
		JSON.stringify( draft ) !== JSON.stringify( initial ),
		onClose
	);
	const [ busy, setBusy ] = useState< 'save' | 'reset' | null >( null );
	const [ error, setError ] = useState< string | null >( null );

	const auto = Number( draft.auto ) / 100;
	const floor = Number( draft.floor ) / 100;
	const thresholdCategories = (
		source.categories_editable
			? draft.categories
			: source.settings.categories
	).filter( ( category ) => category.id !== '' );
	const ownValid = thresholdCategories.every( ( { id } ) => {
		const value = draft.own[ id ] ?? '';
		return (
			value === '' ||
			( Number( value ) / 100 >= floor && Number( value ) <= 100 )
		);
	} );
	const thresholdsValid =
		draft.auto !== '' &&
		draft.floor !== '' &&
		auto >= 0 &&
		auto <= 1 &&
		floor >= 0 &&
		floor <= auto &&
		ownValid;

	const run = async (
		kind: 'save' | 'reset',
		request: () => Promise< SourceInfo >
	) => {
		setBusy( kind );
		setError( null );
		try {
			onSaved( await request() );
		} catch ( failure ) {
			setError(
				errorMessage(
					failure,
					__( 'The source could not be saved.', 'sortcapy' )
				)
			);
		} finally {
			setBusy( null );
		}
	};

	const save = () =>
		run( 'save', () =>
			updateSource( source.id, {
				auto_threshold: auto,
				review_floor: floor,
				category_thresholds: Object.fromEntries(
					thresholdCategories.map( ( { id } ) => {
						const value = draft.own[ id ] ?? '';
						return [
							id,
							value === '' ? null : Number( value ) / 100,
						];
					} )
				),
				...( source.fields.length > 0
					? { options: draft.options }
					: {} ),
				...( source.categories_editable
					? {
							categories: draft.categories.map(
								( {
									id,
									label,
									description,
									action,
									options,
								} ) => ( {
									id,
									label,
									description,
									action,
									...( source.category_fields.length > 0
										? { options: options ?? {} }
										: {} ),
								} )
							),
						}
					: {} ),
				...( ( source.max_flags ?? 0 ) > 0
					? {
							flags: draft.flags.map(
								( {
									id,
									label,
									description,
									threshold,
									actions,
									options,
								} ) => ( {
									id,
									label,
									description,
									threshold: Number( threshold ) / 100,
									actions,
									options: options ?? {},
								} )
							),
						}
					: {} ),
			} )
		);

	return (
		<Dialog
			open
			onOpenChange={ ( open ) => {
				if ( ! open && busy === null ) {
					close();
				}
			} }
		>
			<DialogContent className="sc:max-h-[85vh] sc:overflow-y-auto sc:sm:max-w-2xl">
				<form
					className="sc:flex sc:flex-col sc:gap-5"
					onSubmit={ ( event ) => {
						event.preventDefault();
						void save();
					} }
					aria-busy={ busy !== null }
				>
					<DialogHeader>
						<DialogTitle>
							{ sprintf(
								/* translators: %s: source name, e.g. Comments. */
								__( 'Configure %s', 'sortcapy' ),
								source.label
							) }
						</DialogTitle>
						<DialogDescription>
							{ __(
								'The model answers with a confidence between 0 and 100%. The two thresholds decide when SortCapy acts on its own and when a human decides.',
								'sortcapy'
							) }
						</DialogDescription>
					</DialogHeader>

					<div className="sc:grid sc:gap-4 sc:sm:grid-cols-2">
						<div className="sc:flex sc:flex-col sc:gap-1.5">
							<Label htmlFor="sortcapy-auto-threshold">
								{ __(
									'Act automatically from (%)',
									'sortcapy'
								) }
							</Label>
							<Input
								id="sortcapy-auto-threshold"
								type="number"
								min={ 0 }
								max={ 100 }
								step={ 1 }
								value={ draft.auto }
								onChange={ ( event ) =>
									setDraft( ( current ) => ( {
										...current,
										auto: event.target.value,
									} ) )
								}
							/>
							<span className="sc:text-xs sc:text-muted-foreground">
								{ __(
									'The category action is applied as is.',
									'sortcapy'
								) }
							</span>
						</div>
						<div className="sc:flex sc:flex-col sc:gap-1.5">
							<Label htmlFor="sortcapy-review-floor">
								{ __(
									'Hold for review below (%)',
									'sortcapy'
								) }
							</Label>
							<Input
								id="sortcapy-review-floor"
								type="number"
								min={ 0 }
								max={ 100 }
								step={ 1 }
								value={ draft.floor }
								onChange={ ( event ) =>
									setDraft( ( current ) => ( {
										...current,
										floor: event.target.value,
									} ) )
								}
							/>
							<span className="sc:text-xs sc:text-muted-foreground">
								{ __(
									'In between, spam is held instead of deleted and legitimate items keep WordPress’ decision.',
									'sortcapy'
								) }
							</span>
						</div>
					</div>
					{ ! thresholdsValid && (
						<p
							className="sc:text-sm sc:text-destructive"
							role="alert"
						>
							{ __(
								'Use numbers from 0 to 100, with the review threshold not above the automatic one, nor above a category’s own threshold.',
								'sortcapy'
							) }
						</p>
					) }

					{ thresholdCategories.length > 0 && (
						<details
							className="sc:flex sc:flex-col sc:gap-2 sc:text-sm"
							open={ Object.keys( draft.own ).length > 0 }
							data-testid="sortcapy-category-thresholds"
						>
							<summary className="sc:cursor-pointer sc:font-medium">
								{ __(
									'Automatic threshold per category (optional)',
									'sortcapy'
								) }
							</summary>
							<p className="sc:mt-2 sc:text-muted-foreground">
								{ __(
									'Leave empty to use the threshold above. SortCapy > Accuracy suggests one when the feedback shows a category can act alone sooner, or should wait longer.',
									'sortcapy'
								) }
							</p>
							<div className="sc:mt-2 sc:grid sc:gap-3 sc:sm:grid-cols-2">
								{ thresholdCategories.map( ( category ) => (
									<div
										key={ category.id }
										className="sc:flex sc:flex-col sc:gap-1.5"
									>
										<Label
											htmlFor={ `sortcapy-own-${ category.id }` }
										>
											{ sprintf(
												/* translators: %s: category name. */
												__( '%s (%%)', 'sortcapy' ),
												category.label || category.id
											) }
										</Label>
										<Input
											id={ `sortcapy-own-${ category.id }` }
											type="number"
											min={ 0 }
											max={ 100 }
											step={ 1 }
											placeholder={ draft.auto }
											value={
												draft.own[ category.id ] ?? ''
											}
											onChange={ ( event ) => {
												const value =
													event.target.value;
												setDraft( ( current ) => ( {
													...current,
													own: {
														...current.own,
														[ category.id ]: value,
													},
												} ) );
											} }
										/>
									</div>
								) ) }
							</div>
						</details>
					) }

					<SourceFields
						fields={ source.fields }
						options={ draft.options }
						onChange={ ( options ) =>
							setDraft( ( current ) => ( {
								...current,
								options,
							} ) )
						}
					/>

					{ source.categories_editable ? (
						<CategoryEditor
							categories={ draft.categories }
							outcomes={ source.outcomes }
							fields={ source.category_fields }
							onChange={ ( categories ) =>
								setDraft( ( current ) => ( {
									...current,
									categories,
								} ) )
							}
						/>
					) : (
						<DerivedCategories source={ source } />
					) }

					{ ( source.max_flags ?? 0 ) > 0 && (
						<FlagEditor
							flags={ draft.flags }
							actions={ source.flag_actions ?? [] }
							fields={ source.flag_fields }
							examples={ source.flag_examples }
							max={ source.max_flags ?? 0 }
							onChange={ ( flags ) =>
								setDraft( ( current ) => ( {
									...current,
									flags,
								} ) )
							}
						/>
					) }

					{ error && (
						<Alert variant="destructive">
							<CircleAlert aria-hidden="true" />
							<AlertDescription>{ error }</AlertDescription>
						</Alert>
					) }

					<DialogFooter className="sc:sm:justify-between">
						<Button
							type="button"
							variant="ghost"
							disabled={ busy !== null }
							onClick={ () =>
								void run( 'reset', () =>
									resetSource( source.id )
								)
							}
						>
							{ busy === 'reset' && (
								<Loader2
									className="sc:animate-spin"
									aria-hidden="true"
								/>
							) }
							{ __( 'Restore defaults', 'sortcapy' ) }
						</Button>
						<div className="sc:flex sc:gap-2">
							<Button
								type="button"
								variant="outline"
								disabled={ busy !== null }
								onClick={ close }
							>
								{ __( 'Cancel', 'sortcapy' ) }
							</Button>
							<Button
								type="submit"
								disabled={ busy !== null || ! thresholdsValid }
							>
								{ busy === 'save' && (
									<Loader2
										className="sc:animate-spin"
										aria-hidden="true"
									/>
								) }
								{ __( 'Save', 'sortcapy' ) }
							</Button>
						</div>
					</DialogFooter>
				</form>
				{ question }
			</DialogContent>
		</Dialog>
	);
}

/**
 * Categories the Source computes (the terms of the chosen taxonomies), shown
 * read-only with the action they trigger.
 *
 * @param props        Props.
 * @param props.source Source.
 */
function DerivedCategories( { source }: { source: SourceInfo } ) {
	const actions = new Map(
		source.outcomes.map( ( outcome ) => [ outcome.id, outcome.label ] )
	);
	return (
		<section
			className="sc:flex sc:flex-col sc:gap-2"
			aria-labelledby="sortcapy-derived-categories"
			data-testid="sortcapy-derived-categories"
		>
			<h3
				id="sortcapy-derived-categories"
				className="sc:text-sm sc:font-medium"
			>
				{ __( 'Options sent to the model', 'sortcapy' ) }
			</h3>
			<p className="sc:text-sm sc:text-muted-foreground">
				{ __(
					'The terms of the chosen taxonomies, edited in WordPress. Adding or renaming a term changes the questions: accuracy is then measured for the new version. Save to refresh the list.',
					'sortcapy'
				) }
			</p>
			<ul className="sc:flex sc:flex-wrap sc:gap-2">
				{ source.settings.categories.map( ( category ) => (
					<li
						key={ category.id }
						className="sc:rounded-md sc:border sc:px-2 sc:py-1 sc:text-sm"
						title={ category.description }
					>
						{ category.label }
						<span className="sc:text-muted-foreground">
							{ ' · ' }
							{ actions.get( category.action ) ??
								category.action }
						</span>
					</li>
				) ) }
			</ul>
		</section>
	);
}
