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
import { errorMessage } from '@/lib/errors';
import { CategoryEditor, type DraftCategory } from './CategoryEditor';

type Draft = {
	auto: string;
	floor: string;
	categories: DraftCategory[];
};

function draftFrom( values: SourceValues ): Draft {
	return {
		auto: String( Math.round( values.auto_threshold * 100 ) ),
		floor: String( Math.round( values.review_floor * 100 ) ),
		categories: values.categories.map( ( category ) => ( {
			...category,
			key: category.id,
			isNew: false,
		} ) ),
	};
}

/**
 * Thresholds and categories of one Source. The server validates everything
 * again and its message is shown as is.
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
	const [ draft, setDraft ] = useState< Draft >( () =>
		draftFrom( source.settings )
	);
	const [ busy, setBusy ] = useState< 'save' | 'reset' | null >( null );
	const [ error, setError ] = useState< string | null >( null );

	const auto = Number( draft.auto ) / 100;
	const floor = Number( draft.floor ) / 100;
	const thresholdsValid =
		draft.auto !== '' &&
		draft.floor !== '' &&
		auto >= 0 &&
		auto <= 1 &&
		floor >= 0 &&
		floor <= auto;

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
				categories: draft.categories.map(
					( { id, label, description, action } ) => ( {
						id,
						label,
						description,
						action,
					} )
				),
			} )
		);

	return (
		<Dialog
			open
			onOpenChange={ ( open ) => {
				if ( ! open && busy === null ) {
					onClose();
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
								'Jev answers with a confidence between 0 and 100%. The two thresholds decide when SortCapy acts on its own and when a human decides.',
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
								'Use numbers from 0 to 100, with the review threshold not above the automatic one.',
								'sortcapy'
							) }
						</p>
					) }

					<CategoryEditor
						categories={ draft.categories }
						outcomes={ source.outcomes }
						onChange={ ( categories ) =>
							setDraft( ( current ) => ( {
								...current,
								categories,
							} ) )
						}
					/>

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
								onClick={ onClose }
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
			</DialogContent>
		</Dialog>
	);
}
