/**
 * External dependencies
 */
import { CircleAlert, ExternalLink } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { Settings } from '@/api/settings';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';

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
 * Whether the connector is a choice: WordPress has the AI Client, and either
 * the connector is in use or no SortCapy key exists (a key always wins).
 *
 * @param settings Settings.
 */
export function offersConnector( settings: Settings ): boolean {
	return (
		settings.connector.supported &&
		( settings.connector.in_use ||
			! settings.providers.some( ( provider ) => provider.key.has_key ) )
	);
}

/**
 * The AI provider set up in WordPress, under Settings > Connectors, used
 * instead of a SortCapy key: what it changes for the model, the cost, the
 * data and the decisions, and whether it may act on its own.
 *
 * @param root0
 * @param root0.settings
 * @param root0.actsAlone Choice on screen.
 * @param root0.onChange
 */
export function ConnectorDetails( {
	settings,
	actsAlone,
	onChange,
}: {
	settings: Settings;
	actsAlone: boolean;
	onChange: ( actsAlone: boolean ) => void;
} ) {
	const { connector } = settings;
	const name = connectorName( settings );
	const facts = [
		{
			term: __( 'Model', 'sortcapy' ),
			text: sprintf(
				/* translators: %s: connector names, such as OpenAI. */
				__(
					'The default text model of %s. SortCapy records the model that answered with each decision.',
					'sortcapy'
				),
				name
			),
		},
		{
			term: __( 'Cost', 'sortcapy' ),
			text: sprintf(
				/* translators: %s: connector names, such as OpenAI. */
				__(
					'Billed by %s on your account. SortCapy counts the tokens but cannot show a price.',
					'sortcapy'
				),
				name
			),
		},
		{
			term: __( 'Data', 'sortcapy' ),
			text: sprintf(
				/* translators: %s: connector names, such as OpenAI. */
				__(
					'Each item SortCapy sorts goes to %s, under its own terms: the same text SortCapy would send to Jev.',
					'sortcapy'
				),
				name
			),
		},
		{
			term: __( 'Decisions', 'sortcapy' ),
			text: __(
				'A general model only says how sure it is, without Jev’s measured probabilities. Its decisions stay suggestions for the review queue until you let it act on its own.',
				'sortcapy'
			),
		},
	];

	return (
		<div
			className="sc:flex sc:flex-col sc:gap-4"
			data-testid="sortcapy-connector"
		>
			{ ! connector.available && (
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
			<dl className="sc:m-0 sc:grid sc:gap-x-3 sc:gap-y-2 sc:text-sm sc:sm:grid-cols-[7rem_1fr]">
				{ facts.map( ( { term, text } ) => (
					<div key={ term } className="sc:contents">
						<dt className="sc:font-medium">{ term }</dt>
						<dd className="sc:m-0 sc:text-muted-foreground">
							{ text }
						</dd>
					</div>
				) ) }
			</dl>
			<div className="sc:flex sc:items-start sc:gap-3">
				<Checkbox
					id="sortcapy-connector-alone"
					checked={ actsAlone }
					onCheckedChange={ ( checked ) =>
						onChange( checked === true )
					}
					aria-describedby="sortcapy-connector-alone-help"
				/>
				<div className="sc:flex sc:flex-col sc:gap-1">
					<Label htmlFor="sortcapy-connector-alone">
						{ __( 'Let the connector act on its own', 'sortcapy' ) }
					</Label>
					<p
						id="sortcapy-connector-alone-help"
						className="sc:text-sm sc:text-muted-foreground"
					>
						{ __(
							'When its confidence reaches the automatic threshold of an integration, it marks spam, moves to the trash, blocks or labels without a human. Off: everything it decides waits as a suggestion.',
							'sortcapy'
						) }
					</p>
				</div>
			</div>
		</div>
	);
}

/**
 * Where to set up a connector, while none can generate text.
 *
 * @param root0
 * @param root0.url Settings > Connectors.
 */
export function ConnectorMissing( { url }: { url: string } ) {
	return (
		<p className="sc:text-sm sc:text-muted-foreground">
			{ __(
				'SortCapy can also use the AI provider of WordPress, but no connector can generate text on this site yet.',
				'sortcapy'
			) }{ ' ' }
			<a href={ url } className="sc:inline-flex sc:items-center sc:gap-1">
				{ __( 'Open Settings > Connectors', 'sortcapy' ) }
				<ExternalLink aria-hidden="true" className="sc:size-3.5" />
			</a>
		</p>
	);
}
