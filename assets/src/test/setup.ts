import '@testing-library/jest-dom/vitest';
import { cleanup } from '@testing-library/react';
import { afterEach } from 'vitest';

// jsdom has no ResizeObserver; Radix (Switch, RadioGroup) measures elements
// with it. A no-op is enough: layout does not exist in jsdom anyway.
if ( typeof globalThis.ResizeObserver === 'undefined' ) {
	globalThis.ResizeObserver = class {
		observe() {}
		unobserve() {}
		disconnect() {}
	};
}

// Radix Select opens on pointer events and scrolls the selected option into
// view; jsdom implements neither (the Node tests of tools/ have no DOM).
if ( typeof Element !== 'undefined' ) {
	if ( ! Element.prototype.hasPointerCapture ) {
		Element.prototype.hasPointerCapture = () => false;
		Element.prototype.releasePointerCapture = () => {};
	}
	if ( ! Element.prototype.scrollIntoView ) {
		Element.prototype.scrollIntoView = () => {};
	}
}

afterEach( () => {
	cleanup();
} );
