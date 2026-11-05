/**
 * External dependencies
 */
import { useId, useState } from 'react';
import { CircleAlert, Loader2, PlugZap, Settings2 } from 'lucide-react';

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
import { SourceSettingsDialog } from './SourceSettingsDialog';
import { percent } from './percent';

export function SourceCard( {
	source,
	onChange,
}: {
	source: SourceInfo;
	onChange: ( source: SourceInfo ) => void;
} ) {
	const switchId = useId();
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState< string | null >( null );
	const [ configuring, setConfiguring ] = useState( false );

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
					<div>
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
		</Card>
	);
}
