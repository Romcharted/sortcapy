/**
 * Internal dependencies
 */
import { PortalContainer } from '@/components/PortalContainer';
import { SettingsScreen } from '@/screens/SettingsScreen';
import { SourcesScreen } from '@/screens/SourcesScreen';
import { WelcomeScreen } from '@/screens/WelcomeScreen';

export type Screen = 'home' | 'sources' | 'settings';

const screens: Record< Screen, () => JSX.Element > = {
	home: WelcomeScreen,
	sources: SourcesScreen,
	settings: SettingsScreen,
};

export function App( { screen = 'home' }: { screen?: Screen } ) {
	const Current = screens[ screen ];
	return (
		<PortalContainer>
			<Current />
		</PortalContainer>
	);
}
