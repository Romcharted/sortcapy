/**
 * External dependencies
 */
import { Network } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { Settings } from '@/api/settings';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';

/**
 * A site of a network that stores no key of its own uses the network key,
 * with the provider and model a network administrator chose. Saving a key of
 * its own puts the site's choices back in charge.
 *
 * @param root0          Props.
 * @param root0.settings Settings of the site.
 */
export function NetworkKeyNotice( { settings }: { settings: Settings } ) {
	const provider = settings.providers.find(
		( item ) => item.id === settings.provider
	);
	if ( ! provider ) {
		return null;
	}
	const model =
		provider.models.find( ( item ) => item.id === settings.model )?.label ??
		settings.model;

	return (
		<Alert data-testid="sortcapy-network-key-notice">
			<Network aria-hidden="true" />
			<AlertTitle>
				{ __( 'This site uses the network key', 'sortcapy' ) }
			</AlertTitle>
			<AlertDescription>
				<p>
					{ sprintf(
						/* translators: 1: provider name, 2: model name. */
						__(
							'Your network administrator provides the API key: %1$s, with %2$s. Save a key of your own to use it instead, and to choose another provider or model.',
							'sortcapy'
						),
						provider.label,
						model
					) }
				</p>
			</AlertDescription>
		</Alert>
	);
}
