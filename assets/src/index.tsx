/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { createRoot } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { createDemoMiddleware } from './api/demo/middleware';
import { App, SCREENS, type Screen } from './App';
import './styles/index.css';

// Enqueued in the footer (see src/Admin/Assets.php): the root already exists.
const root = document.getElementById( 'sortcapy-root' );
if ( root ) {
	const requested = root.dataset.screen as Screen | undefined;
	const screen: Screen =
		requested && SCREENS.includes( requested ) ? requested : 'home';
	const demo = root.dataset.demo === '1';
	if ( demo ) {
		// Before the first render: no request of the demo routes may leave.
		apiFetch.use( createDemoMiddleware() );
	}
	const onboarding =
		root.dataset.onboarding === '1' ||
		new URLSearchParams( window.location.search ).get( 'setup' ) === '1';
	createRoot( root ).render(
		<App
			screen={ screen }
			canManage={ root.dataset.canManage === '1' }
			demo={ demo }
			onboarding={ onboarding }
			exportUrl={ root.dataset.exportUrl ?? '' }
			billedBy={ root.dataset.billedBy ?? '' }
		/>
	);
}
