/**
 * External dependencies
 */
import { useId, useState } from 'react';
import {
	CircleAlert,
	Code2,
	Loader2,
	Pencil,
	PlugZap,
	Settings2,
	Trash2,
} from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { updateSource, type SourceInfo } from '@/api/sources';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
	Card,
	CardAction,
	CardContent,
	CardDescription,
	CardHeader,
	CardTitle,
} from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import { errorMessage } from '@/lib/errors';
import { cn } from '@/lib/utils';
import { CustomSourceDialog } from './CustomSourceDialog';
import { DeleteCustomSourceDialog } from './DeleteCustomSourceDialog';
import { SendItemsDialog } from './SendItemsDialog';
import { SourceSettingsDialog } from './SourceSettingsDialog';
import { percent } from './percent';

/**
 * One Source: on/off, thresholds, categories and the Configure dialog. A
 * custom Source (lot 18 bis) can also be edited, deleted, and shows how to
 * send it items.
 *
 * @param props                  Props.
 * @param props.source           Source.
 * @param props.onChange         Called with the Source once saved.
 * @param props.onDelete         Called once a custom Source is deleted.
 * @param props.configureOnMount Opens the Configure dialog at once (a custom Source just created).
 */
export function SourceCard( {
	source,
	onChange,
	onDelete,
	configureOnMount = false,
}: {
	source: SourceInfo;
	onChange: ( source: SourceInfo ) => void;
	onDelete?: ( id: string ) => void;
	configureOnMount?: boolean;
} ) {
	const switchId = useId();
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState< string | null >( null );
	const [ configuring, setConfiguring ] = useState( configureOnMount );
	const [ dialog, setDialog ] = useState< 'edit' | 'send' | 'delete' | null >(
		null
	);
	const custom = Boolean( source.custom );

	const outcome = ( id: string ) =>
		source.outcomes.find( ( item ) => item.id === id )?.label ?? id;

	const toggle = async ( enabled: boolean ) => {
		setBusy( true );
		setError( null );
		try {
			onChange( await updateSource( source.id, { enabled } ) );
		} catch ( failure ) {
			setError(
				errorMessage(
					failure,
					__( 'The source could not be updated.', 'sortcapy' )
				)
			);
		} finally {
			setBusy( false );
		}
	};

	let status: string = __( 'Off', 'sortcapy' );
	if ( ! source.available ) {
		status = __( 'Unavailable', 'sortcapy' );
	} else if ( source.enabled ) {
		status = __( 'On', 'sortcapy' );
	}

	return (
		<Card
			data-testid={ `sortcapy-source-${ source.id }` }
			data-available={ source.available ? 'yes' : 'no' }
			className={ cn( ! source.available && 'sc:bg-muted/40' ) }
		>
			<CardHeader>
				<CardTitle className="sc:flex sc:items-center sc:gap-2">
					{ source.label }
					<Badge
						variant={
							source.enabled && source.available
								? 'default'
								: 'secondary'
						}
					>
						{ status }
					</Badge>
				</CardTitle>
				<CardDescription>{ source.description }</CardDescription>
				<CardAction className="sc:flex sc:items-center sc:gap-2">
					<Label
						htmlFor={ switchId }
						className={ cn(
							! source.available && 'sc:text-muted-foreground'
						) }
					>
						{ __( 'Sort new items', 'sortcapy' ) }
					</Label>
					<Switch
						id={ switchId }
						checked={ source.enabled && source.available }
						disabled={ busy || ! source.available }
						onCheckedChange={ ( checked ) =>
							void toggle( checked )
						}
					/>
					{ busy && (
						<Loader2
							className="sc:size-4 sc:animate-spin"
							aria-label={ __( 'Saving…', 'sortcapy' ) }
						/>
					) }
				</CardAction>
			</CardHeader>

			<CardContent className="sc:flex sc:flex-col sc:gap-4">
				{ ! source.available && (
					<Alert>
						<PlugZap aria-hidden="true" />
						<AlertDescription>
							{ source.missing.map( ( item ) => (
								<p key={ item.plugin }>{ item.message }</p>
							) ) }
						</AlertDescription>
					</Alert>
				) }

				<div
					className={ cn(
						'sc:flex sc:flex-col sc:gap-3',
						! source.available && 'sc:opacity-60'
					) }
				>
					<p className="sc:text-sm sc:text-muted-foreground">
						{ sprintf(
							/* translators: 1: confidence percentage, e.g. 85%, 2: confidence percentage, e.g. 60%. */
							__(
								'Acts on its own from %1$s confidence, applies a cautious action from %2$s, and holds anything less certain for a human.',
								'sortcapy'
							),
							percent( source.settings.auto_threshold ),
							percent( source.settings.review_floor )
						) }
					</p>
					<ul
						className="sc:flex sc:flex-wrap sc:gap-2"
						aria-label={ __( 'Categories', 'sortcapy' ) }
					>
						{ source.settings.categories.map( ( category ) => (
							<li key={ category.id }>
								<Badge variant="outline">
									{ sprintf(
										/* translators: 1: category name, 2: action name. */
										__( '%1$s → %2$s', 'sortcapy' ),
										category.label,
										outcome( category.action )
									) }
								</Badge>
							</li>
						) ) }
					</ul>
					{ custom && (
						<dl
							className="sc:m-0 sc:grid sc:grid-cols-[auto_1fr] sc:gap-x-3 sc:gap-y-1 sc:text-sm"
							data-testid="sortcapy-custom-summary"
						>
							<dt className="sc:text-muted-foreground">
								{ __( 'Identifier', 'sortcapy' ) }
							</dt>
							<dd className="sc:m-0">
								<code>{ source.id }</code>
							</dd>
							<dt className="sc:text-muted-foreground">
								{ __( 'Decides', 'sortcapy' ) }
							</dt>
							<dd className="sc:m-0">
								{ source.custom?.instructions }
							</dd>
						</dl>
					) }
					<div className="sc:flex sc:flex-wrap sc:gap-2">
						<Button
							type="button"
							variant="outline"
							size="sm"
							disabled={ ! source.available }
							onClick={ () => setConfiguring( true ) }
						>
							<Settings2 aria-hidden="true" />
							{ __( 'Configure', 'sortcapy' ) }
						</Button>
						{ custom && (
							<>
								<Button
									type="button"
									variant="outline"
									size="sm"
									onClick={ () => setDialog( 'send' ) }
								>
									<Code2 aria-hidden="true" />
									{ __( 'How to send items', 'sortcapy' ) }
								</Button>
								<Button
									type="button"
									variant="outline"
									size="sm"
									onClick={ () => setDialog( 'edit' ) }
								>
									<Pencil aria-hidden="true" />
									{ __( 'Edit', 'sortcapy' ) }
								</Button>
								<Button
									type="button"
									variant="ghost"
									size="sm"
									className="sc:text-destructive"
									onClick={ () => setDialog( 'delete' ) }
								>
									<Trash2 aria-hidden="true" />
									{ __( 'Delete', 'sortcapy' ) }
								</Button>
							</>
						) }
					</div>
				</div>

				{ error && (
					<Alert variant="destructive">
						<CircleAlert aria-hidden="true" />
						<AlertDescription>{ error }</AlertDescription>
					</Alert>
				) }
			</CardContent>

			{ configuring && (
				<SourceSettingsDialog
					source={ source }
					onClose={ () => setConfiguring( false ) }
					onSaved={ ( saved ) => {
						onChange( saved );
						setConfiguring( false );
					} }
				/>
			) }
			{ dialog === 'edit' && (
				<CustomSourceDialog
					source={ source }
					onClose={ () => setDialog( null ) }
					onSaved={ ( saved ) => {
						onChange( saved );
						setDialog( null );
					} }
				/>
			) }
			{ dialog === 'send' && (
				<SendItemsDialog
					source={ source }
					onClose={ () => setDialog( null ) }
				/>
			) }
			{ dialog === 'delete' && (
				<DeleteCustomSourceDialog
					source={ source }
					onClose={ () => setDialog( null ) }
					onDeleted={ ( id ) => {
						setDialog( null );
						onDelete?.( id );
					} }
				/>
			) }
		</Card>
	);
}
