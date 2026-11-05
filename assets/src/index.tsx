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
	const requested = root.dataset.screen;
	const screen: Screen =
		requested === 'settings' || requested === 'sources'
			? requested
			: 'home';
	createRoot( root ).render( <App screen={ screen } /> );
}
