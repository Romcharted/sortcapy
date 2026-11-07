/**
 * Internal dependencies
 */
import { PortalContainer } from '@/components/PortalContainer';
import { BulkScreen } from '@/screens/BulkScreen';
import { HomeScreen } from '@/screens/HomeScreen';
import { ReviewScreen } from '@/screens/ReviewScreen';
import { SettingsScreen } from '@/screens/SettingsScreen';
import { SourcesScreen } from '@/screens/SourcesScreen';

export type Screen = 'home' | 'review' | 'sources' | 'bulk' | 'settings';

export const SCREENS: readonly Screen[] = [
	'home',
	'review',
	'sources',
	'bulk',
	'settings',
];

/**
 * The SortCapy admin app: one screen per wp-admin page.
 *
 * @param root0           Props.
 * @param root0.screen    Screen to render (data-screen of the root).
 * @param root0.canManage Whether the user has manage_sortcapy (data-can-manage).
 */
export function App( {
	screen = 'home',
	canManage = true,
}: {
	screen?: Screen;
	canManage?: boolean;
} ) {
	let current = <HomeScreen canManage={ canManage } />;
	if ( screen === 'review' ) {
		current = <ReviewScreen />;
	} else if ( screen === 'sources' ) {
		current = <SourcesScreen />;
	} else if ( screen === 'bulk' ) {
		current = <BulkScreen />;
	} else if ( screen === 'settings' ) {
		current = <SettingsScreen />;
	}
	return <PortalContainer>{ current }</PortalContainer>;
}
