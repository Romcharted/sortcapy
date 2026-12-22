/**
 * External dependencies
 */
import { useState } from 'react';

/**
 * Internal dependencies
 */
import { DemoBanner } from '@/components/DemoBanner';
import { PortalContainer } from '@/components/PortalContainer';
import { Toaster } from '@/components/Toaster';
import { BillingContext } from '@/lib/billing';
import { BulkScreen } from '@/screens/BulkScreen';
import { CatalogScreen } from '@/screens/CatalogScreen';
import { HomeScreen } from '@/screens/HomeScreen';
import { NetworkScreen } from '@/screens/NetworkScreen';
import { QualityScreen } from '@/screens/QualityScreen';
import { SetupAssistant } from '@/screens/onboarding/SetupAssistant';
import { ReviewScreen } from '@/screens/ReviewScreen';
import { SettingsScreen } from '@/screens/SettingsScreen';
import { SourcesScreen } from '@/screens/SourcesScreen';

export type Screen =
	| 'home'
	| 'review'
	| 'quality'
	| 'sources'
	| 'catalog'
	| 'bulk'
	| 'settings'
	| 'network';

export const SCREENS: readonly Screen[] = [
	'home',
	'review',
	'quality',
	'sources',
	'catalog',
	'bulk',
	'settings',
	'network',
];

/**
 * The SortCapy admin app: one screen per wp-admin page.
 *
 * @param root0            Props.
 * @param root0.screen     Screen to render (data-screen of the root).
 * @param root0.canManage  Whether the user has manage_sortcapy (data-can-manage).
 * @param root0.demo       Whether the demo mode is on (data-demo).
 * @param root0.onboarding Whether to open the setup assistant on the home screen (data-onboarding, or ?setup=1).
 * @param root0.exportUrl  Labelled data download link (data-export-url), Accuracy screen only.
 * @param root0.billedBy   WordPress AI connector that bills the requests (data-billed-by), '' with a SortCapy key.
 */
export function App( {
	screen = 'home',
	canManage = true,
	demo = false,
	onboarding = false,
	exportUrl = '',
	billedBy = '',
}: {
	screen?: Screen;
	canManage?: boolean;
	demo?: boolean;
	onboarding?: boolean;
	exportUrl?: string;
	billedBy?: string;
} ) {
	const [ assistant, setAssistant ] = useState(
		screen === 'home' && canManage && onboarding && ! demo
	);

	let current = <HomeScreen canManage={ canManage } demo={ demo } />;
	if ( assistant ) {
		current = <SetupAssistant onClose={ () => setAssistant( false ) } />;
	} else if ( screen === 'review' ) {
		current = <ReviewScreen />;
	} else if ( screen === 'quality' ) {
		current = (
			<QualityScreen
				canManage={ canManage }
				demo={ demo }
				exportBase={ exportUrl }
			/>
		);
	} else if ( screen === 'sources' ) {
		current = <SourcesScreen />;
	} else if ( screen === 'catalog' ) {
		current = <CatalogScreen />;
	} else if ( screen === 'bulk' ) {
		current = <BulkScreen />;
	} else if ( screen === 'settings' ) {
		current = <SettingsScreen />;
	} else if ( screen === 'network' ) {
		// Network Admin (multisite): no site setting applies there.
		current = <NetworkScreen />;
	}
	return (
		<BillingContext.Provider value={ billedBy }>
			<PortalContainer>
				<Toaster>
					{ demo && <DemoBanner canManage={ canManage } /> }
					{ current }
				</Toaster>
			</PortalContainer>
		</BillingContext.Provider>
	);
}
