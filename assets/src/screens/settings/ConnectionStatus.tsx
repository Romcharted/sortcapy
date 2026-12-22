/**
 * External dependencies
 */
import type { ReactNode } from 'react';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { CONNECTOR, type ProviderInfo, type Settings } from '@/api/settings';
import { Badge } from '@/components/ui/badge';
import { connectorName } from './ConnectorDetails';

type Variant = 'default' | 'secondary' | 'destructive' | 'outline';

/**
 * Whether a provider has all it needs to be called: a readable key, and its
 * account ID when it takes one.
 *
 * @param provider Provider.
 */
export function isReady( provider: ProviderInfo ): boolean {
	return (
		provider.key.has_key &&
		provider.key.status === 'ok' &&
		( ! provider.account.required || provider.account.account_id !== null )
	);
}

/**
 * Whether the saved connection has all it needs to sort.
 *
 * @param settings Settings.
 */
export function isConnected( settings: Settings ): boolean {
	if ( settings.provider === CONNECTOR ) {
		return true;
	}
	const provider = settings.providers.find(
		( item ) => item.id === settings.provider
	);
	return provider !== undefined && isReady( provider );
}

/**
 * Where the key comes from. A key is never shown, not even its end: its
 * fingerprint tells two keys apart.
 *
 * @param provider Provider.
 */
function keyText( provider: ProviderInfo ): string {
	const fingerprint = provider.key.fingerprint ?? '';
	switch ( provider.key.source ) {
		case 'constant':
			return sprintf(
				/* translators: %s: 8 hexadecimal characters identifying the key. */
				__( 'Key from wp-config.php, fingerprint %s', 'sortcapy' ),
				fingerprint
			);
		case 'network':
			return sprintf(
				/* translators: %s: 8 hexadecimal characters identifying the key. */
				__( 'Key of the network, fingerprint %s', 'sortcapy' ),
				fingerprint
			);
		default:
			return sprintf(
				/* translators: %s: 8 hexadecimal characters identifying the key. */
				__( 'Your key, fingerprint %s', 'sortcapy' ),
				fingerprint
			);
	}
}

function describe(
	settings: Settings,
	tested: boolean
): { variant: Variant; badge: string; title: string; detail: string } {
	if ( settings.provider === CONNECTOR ) {
		return {
			variant: settings.connector.available ? 'default' : 'destructive',
			badge: settings.connector.available
				? __( 'In use', 'sortcapy' )
				: __( 'Unavailable', 'sortcapy' ),
			title: __( 'WordPress AI connector', 'sortcapy' ),
			detail: connectorName( settings ),
		};
	}
	const provider = settings.providers.find(
		( item ) => item.id === settings.provider
	);
	if ( ! provider || ! isReady( provider ) ) {
		return {
			variant: 'outline',
			badge: __( 'Not connected', 'sortcapy' ),
			title: provider?.label ?? '',
			detail: __(
				'SortCapy needs a provider and its key to sort your content.',
				'sortcapy'
			),
		};
	}
	const detail = keyText( provider );
	if ( settings.breaker.key_refused ) {
		return {
			variant: 'destructive',
			badge: __( 'Key refused', 'sortcapy' ),
			title: provider.label,
			detail,
		};
	}
	return {
		variant: tested ? 'default' : 'secondary',
		badge: tested
			? __( 'Connected', 'sortcapy' )
			: __( 'Key saved', 'sortcapy' ),
		title: provider.label,
		detail,
	};
}

/**
 * The saved connection in one line. It says "Connected" only after a test
 * that worked: a saved key was not always tried.
 *
 * @param root0
 * @param root0.settings
 * @param root0.tested   Whether the saved connection just answered a test.
 * @param root0.children Actions, on the right.
 */
export function ConnectionStatus( {
	settings,
	tested,
	children,
}: {
	settings: Settings;
	tested: boolean;
	children?: ReactNode;
} ) {
	const { variant, badge, title, detail } = describe( settings, tested );
	return (
		<div
			className="sc:flex sc:flex-wrap sc:items-center sc:gap-x-4 sc:gap-y-3"
			data-testid="sortcapy-connection-status"
		>
			<div className="sc:flex sc:min-w-0 sc:flex-1 sc:basis-64 sc:flex-wrap sc:items-center sc:gap-x-3 sc:gap-y-1">
				<Badge variant={ variant }>{ badge }</Badge>
				<div className="sc:flex sc:min-w-0 sc:flex-col">
					<span className="sc:font-semibold">{ title }</span>
					<span className="sc:text-sm sc:text-muted-foreground">
						{ detail }
					</span>
				</div>
			</div>
			{ children && (
				<div className="sc:flex sc:flex-wrap sc:gap-2">
					{ children }
				</div>
			) }
		</div>
	);
}
