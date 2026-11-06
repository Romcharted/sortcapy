/**
 * WordPress dependencies
 */
import { createRoot } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { App, SCREENS, type Screen } from './App';
import './styles/index.css';

// Enqueued in the footer (see src/Admin/Assets.php): the root already exists.
const root = document.getElementById( 'sortcapy-root' );
if ( root ) {
	const requested = root.dataset.screen as Screen | undefined;
	const screen: Screen =
		requested && SCREENS.includes( requested ) ? requested : 'home';
	createRoot( root ).render(
		<App screen={ screen } canManage={ root.dataset.canManage === '1' } />
	);
}
