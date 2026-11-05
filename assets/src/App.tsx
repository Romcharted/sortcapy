/**
 * Internal dependencies
 */
import { PortalContainer } from '@/components/PortalContainer';
import { SettingsScreen } from '@/screens/SettingsScreen';
import { WelcomeScreen } from '@/screens/WelcomeScreen';

export type Screen = 'home' | 'settings';

export function App( { screen = 'home' }: { screen?: Screen } ) {
	return (
		<PortalContainer>
			{ screen === 'settings' ? <SettingsScreen /> : <WelcomeScreen /> }
		</PortalContainer>
	);
}
