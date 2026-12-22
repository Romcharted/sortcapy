/**
 * External dependencies
 */
import { useState } from 'react';
import { CircleAlert, Copy, Loader2 } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { saveSettings, type Settings } from '@/api/settings';
import { useToast } from '@/components/Toaster';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
	Card,
	CardContent,
	CardDescription,
	CardHeader,
	CardTitle,
} from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import { useHealth } from '@/hooks/useHealth';
import { errorMessage } from '@/lib/errors';
import { page } from '@/lib/page';
import { healthRows } from '../healthRows';
import { SystemStatus } from '../home/SystemStatus';

const SETUP_URL = 'admin.php?page=sortcapy&setup=1';

/**
 * SortCapy > Settings > System: the version, whether everything works, the
 * setup assistant and the demo mode. Works without the settings: this is
 * where to look when they do not load.
 *
 * @param root0
 * @param root0.settings Settings from the server, null until they load.
 * @param root0.onSaved  Called with the settings returned after a save.
 */
export function SystemSection( {
	settings,
	onSaved,
}: {
	settings: Settings | null;
	onSaved: ( settings: Settings ) => void;
} ) {
	const [ attempt, setAttempt ] = useState( 0 );
	return (
		<>
			<Status
				key={ attempt }
				onRetry={ () => setAttempt( ( value ) => value + 1 ) }
			/>
			<Card>
				<CardContent className="sc:flex sc:flex-wrap sc:items-center sc:justify-between sc:gap-3">
					<div className="sc:flex sc:flex-col sc:gap-1">
						<span className="sc:font-semibold">
							{ __( 'Setup assistant', 'sortcapy' ) }
						</span>
						<span className="sc:text-sm sc:text-muted-foreground">
							{ __(
								'Go through the first steps again. Your settings stay as they are until you change them.',
								'sortcapy'
							) }
						</span>
					</div>
					<Button
						asChild
						variant="outline"
						className="sc:max-sm:h-11"
					>
						<a href={ SETUP_URL }>
							{ __(
								'Run the setup assistant again',
								'sortcapy'
							) }
						</a>
					</Button>
				</CardContent>
			</Card>
			{ settings && (
				<DemoCard settings={ settings } onSaved={ onSaved } />
			) }
		</>
	);
}

/**
 * The version and the requirements, with a copy for a support request.
 *
 * @param root0
 * @param root0.onRetry
 */
function Status( { onRetry }: { onRetry: () => void } ) {
	const toast = useToast();
	const health = useHealth();

	const copy = async () => {
		if ( health.status !== 'success' ) {
			return;
		}
		const text = healthRows( health.health )
			.map( ( row ) => `${ row.name }: ${ row.value }` )
			.join( '\n' );
		try {
			await navigator.clipboard.writeText( text );
			toast( { title: __( 'Diagnostics copied.', 'sortcapy' ) } );
		} catch {
			toast( {
				title: __(
					'Your browser refused the copy: select the table instead.',
					'sortcapy'
				),
			} );
		}
	};

	return (
		<div className="sc:flex sc:flex-col sc:gap-4">
			<div className="sc:flex sc:min-h-9 sc:flex-wrap sc:items-center sc:justify-between sc:gap-3">
				<p className="sc:m-0" data-testid="sortcapy-version">
					{ health.status === 'success' &&
						sprintf(
							/* translators: %s: version number. */
							__( 'SortCapy %s', 'sortcapy' ),
							health.health.plugin_version
						) }
				</p>
				{ health.status === 'success' &&
					// Browsers have no clipboard on a page without HTTPS.
					navigator.clipboard !== undefined && (
						<Button
							type="button"
							variant="outline"
							className="sc:max-sm:h-11"
							onClick={ () => void copy() }
						>
							<Copy aria-hidden="true" />
							{ __( 'Copy the diagnostics', 'sortcapy' ) }
						</Button>
					) }
				{ health.status === 'error' && (
					<Button type="button" variant="outline" onClick={ onRetry }>
						{ __( 'Try again', 'sortcapy' ) }
					</Button>
				) }
			</div>
			<SystemStatus state={ health } />
		</div>
	);
}

/**
 * The demo mode acts at once: the page loads again with sample data.
 *
 * @param root0
 * @param root0.settings
 * @param root0.onSaved
 */
function DemoCard( {
	settings,
	onSaved,
}: {
	settings: Settings;
	onSaved: ( settings: Settings ) => void;
} ) {
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState< string | null >( null );

	const toggle = async ( demo: boolean ) => {
		setBusy( true );
		setError( null );
		try {
			onSaved( await saveSettings( { demo } ) );
			// The demo answers are installed when the screen loads.
			page.reload();
		} catch ( caught ) {
			setError(
				errorMessage(
					caught,
					__( 'The demo mode could not be changed.', 'sortcapy' )
				)
			);
		}
		// The page stays when the user keeps unsaved changes instead.
		setBusy( false );
	};

	return (
		<Card data-testid="sortcapy-demo-card">
			<CardHeader>
				<CardTitle>{ __( 'Demo mode', 'sortcapy' ) }</CardTitle>
				<CardDescription>
					{ __(
						'Look around SortCapy with sample data and pre-computed results. Nothing is sent to a provider and nothing on your site changes.',
						'sortcapy'
					) }
				</CardDescription>
			</CardHeader>
			<CardContent className="sc:flex sc:flex-col sc:gap-2">
				<div className="sc:flex sc:items-center sc:gap-3">
					<Switch
						id="sortcapy-demo"
						checked={ settings.demo }
						disabled={
							busy ||
							( ! settings.demo && ! settings.demo_available )
						}
						onCheckedChange={ ( checked ) =>
							void toggle( checked )
						}
						aria-describedby="sortcapy-demo-help"
					/>
					<Label htmlFor="sortcapy-demo">
						{ __( 'Show sample data', 'sortcapy' ) }
					</Label>
					{ busy && (
						<Loader2
							className="sc:size-4 sc:animate-spin"
							aria-hidden="true"
						/>
					) }
				</div>
				<p
					id="sortcapy-demo-help"
					className="sc:text-sm sc:text-muted-foreground"
				>
					{ settings.demo_available || settings.demo
						? __(
								'Available while no API key is set. Saving a key turns it off.',
								'sortcapy'
							)
						: __(
								'Not available: an API key is set, so SortCapy shows real results only.',
								'sortcapy'
							) }
				</p>
				{ error && (
					<Alert variant="destructive">
						<CircleAlert aria-hidden="true" />
						<AlertDescription>{ error }</AlertDescription>
					</Alert>
				) }
			</CardContent>
		</Card>
	);
}
