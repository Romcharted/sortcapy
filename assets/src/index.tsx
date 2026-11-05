/**
 * WordPress dependencies
 */
import { createRoot } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { App, type Screen } from './App';
import './styles/index.css';

// Enqueued in the footer (see src/Admin/Assets.php): the root already exists.
const root = document.getElementById( 'sortcapy-root' );
if ( root ) {
	const screen: Screen =
		root.dataset.screen === 'settings' ? 'settings' : 'home';
	createRoot( root ).render( <App screen={ screen } /> );
}
