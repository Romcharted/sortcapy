/**
 * External dependencies
 */
import { useState } from 'react';
import { CircleAlert, ExternalLink } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	CONNECTOR,
	keyProvider,
	saveSettings,
	testKey,
	type KeyTestResult,
	type Settings,
} from '@/api/settings';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
	Card,
	CardContent,
	CardDescription,
	CardHeader,
	CardTitle,
} from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { errorMessage } from '@/lib/errors';
import { TestResult } from './TestResult';

/**
 * Name of the configured connectors, for the sentences below.
 *
 * @param settings Settings.
 */
export function connectorName( settings: Settings ): string {
	return settings.connector.providers.length > 0
		? settings.connector.providers.join( ', ' )
		: __( 'your AI provider', 'sortcapy' );
}

/**
 * Whether the card has something to say: WordPress has the AI Client, and
 * either the connector is in use or no SortCapy key exists (a key always
 * wins).
 *
 * @param settings Settings.
 */
export function showsConnector( settings: Settings ): boolean {
	return (
		settings.connector.supported &&
		( settings.connector.in_use ||
			! settings.providers.some( ( provider ) => provider.key.has_key ) )
	);
}

/**
 * Settings > WordPress AI connector (lot 18): use the AI provider set up in
 * Settings > Connectors instead of a SortCapy key. Turned on by a click only,
 * and explicit about the model, the cost and where the data goes.
 *
 * @param root0          Props.
 * @param root0.settings Settings.
 * @param root0.onSaved  Called with the settings after a change.
 */
export function ConnectorCard( {
	settings,
	onSaved,
}: {
	settings: Settings;
	onSaved: ( settings: Settings ) => void;
} ) {
	const [ busy, setBusy ] = useState<
		'use' | 'stop' | 'alone' | 'test' | null
	>( null );
	const [ error, setError ] = useState< string | null >( null );
	const [ result, setResult ] = useState< KeyTestResult | null >( null );
	if ( ! showsConnector( settings ) ) {
		return null;
	}
	const { connector } = settings;
	const name = connectorName( settings );

	const run = async (
		kind: 'use' | 'stop' | 'alone',
		update: Parameters< typeof saveSettings >[ 0 ]
	) => {
		setBusy( kind );
		setError( null );
		setResult( null );
		try {
			onSaved( await saveSettings( update ) );
		} catch ( caught ) {
			setError(
				errorMessage(
					caught,
					__( 'The settings could not be saved.', 'sortcapy' )
				)
			);
		} finally {
			setBusy( null );
		}
	};

	const test = async () => {
		setBusy( 'test' );
		setError( null );
		try {
			setResult( await testKey( { provider: CONNECTOR } ) );
		} catch ( caught ) {
			setError(
				errorMessage(
					caught,
					__( 'The connection test could not run.', 'sortcapy' )
				)
			);
		} finally {
			setBusy( null );
		}
	};

	return (
		<Card data-testid="sortcapy-connector">
			<CardHeader>
				<CardTitle className="sc:flex sc:items-center sc:gap-2">
					{ __( 'WordPress AI connector', 'sortcapy' ) }
					{ connector.in_use && (
						<Badge variant="secondary">
							{ __( 'In use', 'sortcapy' ) }
						</Badge>
					) }
				</CardTitle>
				<CardDescription>
					{ __(
						'WordPress lets you set up an AI provider once, in Settings > Connectors. SortCapy can use it instead of a key of its own.',
						'sortcapy'
					) }
				</CardDescription>
			</CardHeader>
			<CardContent className="sc:flex sc:flex-col sc:gap-4">
				{ ! connector.available && ! connector.in_use ? (
					<p className="sc:text-sm sc:text-muted-foreground">
						{ __(
							'No connector can generate text on this site yet.',
							'sortcapy'
						) }{ ' ' }
						<a
							href={ connector.settings_url }
							className="sc:inline-flex sc:items-center sc:gap-1"
						>
							{ __( 'Open Settings > Connectors', 'sortcapy' ) }
							<ExternalLink
								aria-hidden="true"
								className="sc:size-3.5"
							/>
						</a>
					</p>
				) : (
					<>
						<dl className="sc:grid sc:gap-3 sc:text-sm sc:sm:grid-cols-[8rem_1fr]">
							<dt className="sc:font-medium">
								{ __( 'Model', 'sortcapy' ) }
							</dt>
							<dd className="sc:text-muted-foreground">
								{ sprintf(
									/* translators: %s: connector names, such as OpenAI. */
									__(
										'The default text model of %s. SortCapy records the model that answered with each decision.',
										'sortcapy'
									),
									name
								) }
							</dd>
							<dt className="sc:font-medium">
								{ __( 'Cost', 'sortcapy' ) }
							</dt>
							<dd className="sc:text-muted-foreground">
								{ sprintf(
									/* translators: %s: connector names, such as OpenAI. */
									__(
										'Billed by %s on your account. SortCapy counts the tokens but cannot show a price.',
										'sortcapy'
									),
									name
								) }
							</dd>
							<dt className="sc:font-medium">
								{ __( 'Data', 'sortcapy' ) }
							</dt>
							<dd className="sc:text-muted-foreground">
								{ sprintf(
									/* translators: %s: connector names, such as OpenAI. */
									__(
										'Each item SortCapy sorts goes to %s, under its own terms: the same text SortCapy would send to Jev.',
										'sortcapy'
									),
									name
								) }
							</dd>
							<dt className="sc:font-medium">
								{ __( 'Decisions', 'sortcapy' ) }
							</dt>
							<dd className="sc:text-muted-foreground">
								{ __(
									'A general model only says how sure it is, without Jev’s measured probabilities. Its decisions stay suggestions for the review queue until you let it act on its own.',
									'sortcapy'
								) }
							</dd>
						</dl>

						{ connector.in_use ? (
							<>
								<div className="sc:flex sc:items-start sc:gap-3">
									<Checkbox
										id="sortcapy-connector-alone"
										checked={ connector.acts_alone }
										disabled={ busy !== null }
										onCheckedChange={ ( checked ) =>
											void run( 'alone', {
												connector_acts_alone:
													checked === true,
											} )
										}
									/>
									<div className="sc:flex sc:flex-col sc:gap-1">
										<Label htmlFor="sortcapy-connector-alone">
											{ __(
												'Let the connector act on its own',
												'sortcapy'
											) }
										</Label>
										<p className="sc:text-sm sc:text-muted-foreground">
											{ __(
												'When its confidence reaches a Source’s automatic threshold, it marks spam, moves to the trash, blocks or labels without a human. Off: everything it decides waits as a suggestion.',
												'sortcapy'
											) }
										</p>
									</div>
								</div>
								<div className="sc:flex sc:flex-wrap sc:gap-2">
									<Button
										type="button"
										variant="outline"
										disabled={ busy !== null }
										onClick={ () => void test() }
									>
										{ busy === 'test'
											? __( 'Testing…', 'sortcapy' )
											: __(
													'Test the connector',
													'sortcapy'
												) }
									</Button>
									<Button
										type="button"
										variant="ghost"
										disabled={ busy !== null }
										onClick={ () =>
											void run( 'stop', {
												provider:
													keyProvider( settings ),
											} )
										}
									>
										{ __(
											'Stop using the connector',
											'sortcapy'
										) }
									</Button>
								</div>
							</>
						) : (
							<div>
								<Button
									type="button"
									disabled={ busy !== null }
									onClick={ () =>
										void run( 'use', {
											provider: CONNECTOR,
										} )
									}
								>
									{ busy === 'use'
										? __( 'Saving…', 'sortcapy' )
										: __(
												'Use the WordPress AI connector',
												'sortcapy'
											) }
								</Button>
							</div>
						) }
						{ connector.in_use && ! connector.available && (
							<Alert variant="destructive">
								<CircleAlert aria-hidden="true" />
								<AlertDescription>
									{ __(
										'The connector cannot generate text right now: SortCapy sorts nothing until it can, or until you add a key.',
										'sortcapy'
									) }
								</AlertDescription>
							</Alert>
						) }
					</>
				) }
				{ result && <TestResult result={ result } /> }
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
