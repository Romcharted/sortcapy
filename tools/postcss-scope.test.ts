// @vitest-environment node
import postcss from 'postcss';
import { describe, expect, it } from 'vitest';

import scope from './postcss-scope';

async function run( css: string, options = {} ): Promise< string > {
	const result = await postcss( [ scope( options ) ] ).process( css, {
		from: undefined,
	} );
	return result.css;
}

describe( 'postcss-scope', () => {
	it( 'prefixes top-level selectors with the scope', async () => {
		expect( await run( '.sc\\:flex { display: flex; }' ) ).toBe(
			'#sortcapy-root .sc\\:flex { display: flex; }'
		);
	} );

	it( 'prefixes every selector of a list', async () => {
		expect( await run( 'h1, .a > .b { margin: 0; }' ) ).toBe(
			'#sortcapy-root h1, #sortcapy-root .a > .b { margin: 0; }'
		);
	} );

	it( 'turns :root and :host into the scope, without duplicates', async () => {
		expect( await run( ':root, :host { --background: #fff; }' ) ).toBe(
			'#sortcapy-root { --background: #fff; }'
		);
	} );

	it( 'turns html and body into the scope', async () => {
		expect(
			await run( 'html { color: red; } body .x { color: blue; }' )
		).toBe(
			'#sortcapy-root { color: red; } #sortcapy-root .x { color: blue; }'
		);
	} );

	it( 'leaves rules already scoped to the root untouched', async () => {
		const css =
			'#sortcapy-root { color: red; } #sortcapy-root .x, .y #sortcapy-root .z { color: blue; }';
		expect( await run( css ) ).toBe( css );
	} );

	it( 'does not mistake a longer id for the scope', async () => {
		expect( await run( '#sortcapy-root-other { color: red; }' ) ).toBe(
			'#sortcapy-root #sortcapy-root-other { color: red; }'
		);
	} );

	it( 'leaves @keyframes untouched', async () => {
		const css =
			'@keyframes enter { from { opacity: 0; } 50% { opacity: .5; } to { opacity: 1; } }';
		expect( await run( css ) ).toBe( css );
	} );

	it( 'leaves @property untouched', async () => {
		const css =
			'@property --tw-enter-opacity { syntax: "*"; inherits: false; initial-value: 1; }';
		expect( await run( css ) ).toBe( css );
	} );

	it( 'prefixes rules inside @media and @supports', async () => {
		expect(
			await run(
				'@media (min-width: 40rem) { .sc\\:sm\\:flex { display: flex; } }'
			)
		).toBe(
			'@media (min-width: 40rem) { #sortcapy-root .sc\\:sm\\:flex { display: flex; } }'
		);
		expect(
			await run( '@supports (color: red) { *, ::before { --tw-x: 0; } }' )
		).toBe(
			'@supports (color: red) { #sortcapy-root *, #sortcapy-root ::before { --tw-x: 0; } }'
		);
	} );

	it( 'leaves nested rules relative to their parent', async () => {
		expect(
			await run( '.a { color: red; &:hover { color: blue; } }' )
		).toBe( '#sortcapy-root .a { color: red; &:hover { color: blue; } }' );
	} );

	it( 'unwraps @layer blocks and removes layer statements', async () => {
		expect(
			await run(
				'@layer theme, utilities; @layer theme { :root { --x: 1; } } @layer utilities { .p { padding: 0; } }'
			)
		).toBe(
			'#sortcapy-root { --x: 1; } #sortcapy-root .p { padding: 0; }'
		);
	} );

	it( 'can keep layers when asked to', async () => {
		expect(
			await run( '@layer utilities { .p { padding: 0; } }', {
				unwrapLayers: false,
			} )
		).toBe( '@layer utilities { #sortcapy-root .p { padding: 0; } }' );
	} );

	it( 'accepts a custom scope', async () => {
		expect(
			await run( ':root { --x: 1; } .a { b: c; }', { scope: '.app' } )
		).toBe( '.app { --x: 1; } .app .a { b: c; }' );
	} );
} );
