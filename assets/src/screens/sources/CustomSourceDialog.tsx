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
	createCustomSource,
	updateCustomSource,
	type SourceInfo,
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
import { Textarea } from '@/components/ui/textarea';
import { useDiscardGuard } from '@/hooks/useDiscardGuard';
import { errorMessage } from '@/lib/errors';
import { slugify } from './CategoryEditor';

/** Limits of src/Sources/Custom/Definition.php. */
export const NAME_MAX = 60;
export const DESCRIPTION_MAX = 200;
export const INSTRUCTIONS_MAX = 500;
export const PREFIX = 'custom_';

/**
 * The identifier a name gives: the prefix, then the name in lowercase
 * letters, digits and underscores (the server does the same when none is
 * given, and appends _2, _3… when it is taken).
 *
 * @param name Name.
 */
export function customId( name: string ): string {
	const slug = slugify( name ).slice( 0, 25 ).replace( /_+$/, '' );
	return PREFIX + ( slug === '' ? 'source' : slug );
}

/**
 * Creates a custom Source, or changes the name, description and
 * instructions of one. Its categories, e-mails, webhook and
 * labels are set in the Configure dialog, like any Source's.
 *
 * @param props         Props.
 * @param props.source  Source being changed; null to create one.
 * @param props.onClose Called when the dialog closes without saving.
 * @param props.onSaved Called with the saved Source.
 */
export function CustomSourceDialog( {
	source,
	onClose,
	onSaved,
}: {
	source: SourceInfo | null;
	onClose: () => void;
	onSaved: ( source: SourceInfo ) => void;
} ) {
	const [ name, setName ] = useState( source?.label ?? '' );
	const [ description, setDescription ] = useState(
		source?.description ?? ''
	);
	const [ instructions, setInstructions ] = useState(
		source?.custom?.instructions ?? ''
	);
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState< string | null >( null );
	const { close, question } = useDiscardGuard(
		name !== ( source?.label ?? '' ) ||
			description !== ( source?.description ?? '' ) ||
			instructions !== ( source?.custom?.instructions ?? '' ),
		onClose
	);
	const id = source?.id ?? customId( name );
	const valid =
		name.trim() !== '' &&
		name.length <= NAME_MAX &&
		description.length <= DESCRIPTION_MAX &&
		instructions.trim() !== '' &&
		instructions.length <= INSTRUCTIONS_MAX;

	const save = async () => {
		setBusy( true );
		setError( null );
		const definition = {
			name: name.trim(),
			description: description.trim(),
			instructions: instructions.trim(),
		};
		try {
			onSaved(
				source
					? await updateCustomSource( source.id, definition )
					: await createCustomSource( definition )
			);
		} catch ( failure ) {
			setError(
				errorMessage(
					failure,
					__( 'The source could not be saved.', 'sortcapy' )
				)
			);
		} finally {
			setBusy( false );
		}
	};

	return (
		<Dialog
			open
			onOpenChange={ ( open ) => {
				if ( ! open && ! busy ) {
					close();
				}
			} }
		>
			<DialogContent
				className="sc:max-h-[85vh] sc:overflow-y-auto sc:sm:max-w-xl"
				data-testid="sortcapy-custom-source-dialog"
			>
				<form
					className="sc:flex sc:flex-col sc:gap-5"
					onSubmit={ ( event ) => {
						event.preventDefault();
						if ( valid ) {
							void save();
						}
					} }
					aria-busy={ busy }
				>
					<DialogHeader>
						<DialogTitle>
							{ source
								? sprintf(
										/* translators: %s: source name. */
										__( 'Edit %s', 'sortcapy' ),
										source.label
									)
								: __( 'New custom source', 'sortcapy' ) }
						</DialogTitle>
						<DialogDescription>
							{ __(
								'A custom source sorts any text your code, a form or an automation tool sends it. Name it and say what to decide; you set its categories, e-mails, webhook and labels next.',
								'sortcapy'
							) }
						</DialogDescription>
					</DialogHeader>

					<div className="sc:flex sc:flex-col sc:gap-1.5">
						<Label htmlFor="sortcapy-custom-name">
							{ __( 'Name', 'sortcapy' ) }
						</Label>
						<Input
							id="sortcapy-custom-name"
							value={ name }
							maxLength={ NAME_MAX }
							required
							onChange={ ( event ) =>
								setName( event.target.value )
							}
						/>
						<p
							className="sc:text-xs sc:text-muted-foreground"
							data-testid="sortcapy-custom-id"
						>
							{ source
								? sprintf(
										/* translators: %s: source identifier. */
										__(
											'Identifier: %s (it never changes: your code and automations use it).',
											'sortcapy'
										),
										id
									)
								: sprintf(
										/* translators: %s: source identifier. */
										__(
											'Identifier: %s (used by your code and automations; a number is added if it is taken).',
											'sortcapy'
										),
										id
									) }
						</p>
					</div>

					<div className="sc:flex sc:flex-col sc:gap-1.5">
						<Label htmlFor="sortcapy-custom-description">
							{ __( 'Description (optional)', 'sortcapy' ) }
						</Label>
						<Input
							id="sortcapy-custom-description"
							value={ description }
							maxLength={ DESCRIPTION_MAX }
							onChange={ ( event ) =>
								setDescription( event.target.value )
							}
						/>
					</div>

					<div className="sc:flex sc:flex-col sc:gap-1.5">
						<Label htmlFor="sortcapy-custom-instructions">
							{ __( 'What should SortCapy decide?', 'sortcapy' ) }
						</Label>
						<Textarea
							id="sortcapy-custom-instructions"
							value={ instructions }
							maxLength={ INSTRUCTIONS_MAX }
							required
							rows={ 3 }
							placeholder={ __(
								'Sort this support ticket by topic.',
								'sortcapy'
							) }
							aria-describedby="sortcapy-custom-instructions-help"
							onChange={ ( event ) =>
								setInstructions( event.target.value )
							}
						/>
						<p
							id="sortcapy-custom-instructions-help"
							className="sc:text-xs sc:text-muted-foreground"
						>
							{ __(
								'One sentence the model reads, best in English. Each category then gets its own one-sentence description.',
								'sortcapy'
							) }
						</p>
					</div>

					{ error && (
						<Alert variant="destructive">
							<CircleAlert aria-hidden="true" />
							<AlertDescription>{ error }</AlertDescription>
						</Alert>
					) }

					<DialogFooter>
						<Button
							type="button"
							variant="outline"
							disabled={ busy }
							onClick={ close }
						>
							{ __( 'Cancel', 'sortcapy' ) }
						</Button>
						<Button type="submit" disabled={ busy || ! valid }>
							{ busy && (
								<Loader2
									className="sc:animate-spin"
									aria-hidden="true"
								/>
							) }
							{ source
								? __( 'Save', 'sortcapy' )
								: __( 'Create and configure', 'sortcapy' ) }
						</Button>
					</DialogFooter>
				</form>
				{ question }
			</DialogContent>
		</Dialog>
	);
}
