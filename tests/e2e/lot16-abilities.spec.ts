/**
 * Lot 16: the SortCapy abilities over the Abilities REST API and over MCP,
 * through MCP Adapter 0.7.1 (installed on the wp-env sites only, never shipped
 * with the plugin). No screen: requests only, as an AI agent would send them.
 * The provider answers come from the E2E Jev mock.
 */
import { execFileSync } from 'node:child_process';
import { resolve } from 'node:path';
import type { APIRequestContext, Page } from '@playwright/test';
import type { RequestUtils } from '@wordpress/e2e-test-utils-playwright';

import { test, expect } from './fixtures';

const VALID_KEY = 'sk-e2e-valid-key-for-playwright-0001';

/**
 * Whether WordPress lets a plugin explain a refused ability input
 * (`wp_ability_validate_input`, WordPress 7.1+). Before, the input schema
 * refuses `enabled` with WordPress' own code.
 */
function explainsInput(): boolean {
	const version = execFileSync(
		process.execPath,
		[
			resolve( 'node_modules/@wordpress/env/bin/wp-env' ),
			'--config=.wp-env.test.json',
			'run',
			'cli',
			'wp',
			'core',
			'version',
		],
		{ encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'ignore' ] }
	).trim();
	const [ major = 0, minor = 0 ] = version.split( '.' ).map( Number );
	return major > 7 || ( 7 === major && minor >= 1 );
}
const MCP = '/wp-json/mcp/mcp-adapter-default-server';
const RUN = '/wp-json/wp-abilities/v1/abilities';
const PROTOCOL = '2025-11-25';

/**
 * A REST nonce of the logged-in administrator.
 *
 * @param page Page.
 */
async function restNonce( page: Page ): Promise< string > {
	const nonce = await (
		await page.request.get( '/wp-admin/admin-ajax.php?action=rest-nonce', {
			timeout: 30_000,
		} )
	).text();
	expect( nonce ).toMatch( /^[0-9a-f]{10}$/ );
	return nonce;
}

/**
 * A JSON-RPC client of MCP Adapter's default server, over HTTP.
 *
 * @param request Request context of the logged-in administrator.
 * @param nonce   REST nonce.
 */
async function mcpSession( request: APIRequestContext, nonce: string ) {
	let id = 0;
	const headers: Record< string, string > = {
		'X-WP-Nonce': nonce,
		Accept: 'application/json, text/event-stream',
	};

	const init = await request.post( MCP, {
		headers,
		data: {
			jsonrpc: '2.0',
			id: ++id,
			method: 'initialize',
			params: {
				protocolVersion: PROTOCOL,
				capabilities: {},
				clientInfo: { name: 'sortcapy-e2e', version: '1.0.0' },
			},
		},
	} );
	expect( init.status() ).toBe( 200 );
	const session = init.headers()[ 'mcp-session-id' ] ?? '';
	expect( session ).toBeTruthy();
	headers[ 'Mcp-Session-Id' ] = session;
	headers[ 'MCP-Protocol-Version' ] = PROTOCOL;

	await request.post( MCP, {
		headers,
		data: { jsonrpc: '2.0', method: 'notifications/initialized' },
	} );

	return {
		async call( method: string, params: Record< string, unknown > ) {
			const response = await request.post( MCP, {
				headers,
				data: { jsonrpc: '2.0', id: ++id, method, params },
			} );
			expect( response.status(), method ).toBe( 200 );
			const body = await response.json();
			expect( body.error, method ).toBeUndefined();
			return body.result;
		},
		/**
		 * Calls a tool and returns its structured result.
		 *
		 * @param name      Tool name.
		 * @param argumentz Arguments.
		 */
		async tool( name: string, argumentz: Record< string, unknown > ) {
			const result = await this.call( 'tools/call', {
				name,
				arguments: argumentz,
			} );
			return (
				result.structuredContent ??
				JSON.parse( result.content[ 0 ].text )
			);
		},
	};
}

async function resetComments( requestUtils: RequestUtils ) {
	await requestUtils.rest( {
		method: 'POST',
		path: '/sortcapy/v1/sources/comments/reset',
	} );
}

test.describe( 'Lot 16: abilities for AI agents', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: { provider: 'openrouter', api_key: VALID_KEY, demo: false },
		} );
		await resetComments( requestUtils );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await resetComments( requestUtils );
	} );

	test( 'the abilities run over the REST API with the right verb', async ( {
		page,
	} ) => {
		const headers = { 'X-WP-Nonce': await restNonce( page ) };

		const listed = await page.request.get( `${ RUN }?category=sortcapy`, {
			headers,
		} );
		expect( listed.status() ).toBe( 200 );
		const names = ( ( await listed.json() ) as { name: string }[] )
			.map( ( ability ) => ability.name )
			.sort();
		expect( names ).toEqual( [
			'sortcapy/classify',
			'sortcapy/get-rules',
			'sortcapy/stats',
			// Lot 18 bis: items for custom sources.
			'sortcapy/submit',
			'sortcapy/update-rules',
		] );

		// Readonly: GET, the input in the URL.
		const stats = await page.request.get(
			`${ RUN }/sortcapy/stats/run?input[days]=7`,
			{ headers }
		);
		expect( stats.status() ).toBe( 200 );
		expect( ( await stats.json() ).period.days ).toBe( 7 );

		// The text to classify travels in the body of a POST, never in a URL.
		// The mock answers "spam" for words such as "casino".
		const text = 'Best online casino bonus, sign up now!';
		const classify = await page.request.post(
			`${ RUN }/sortcapy/classify/run`,
			{ headers, data: { input: { text, source: 'comments' } } }
		);
		expect( classify.status() ).toBe( 200 );
		const answer = await classify.json();
		expect( answer.label ).toBe( 'spam' );
		expect( answer.action ).toBe( 'spam' );
		expect( answer.confidence ).toBeGreaterThan( 0.5 );

		const asGet = await page.request.get(
			`${ RUN }/sortcapy/classify/run?input[text]=x`,
			{ headers }
		);
		expect( asGet.status() ).toBe( 405 );

		// Rules: read with GET, changed with POST, `enabled` refused.
		const rules = await page.request.get(
			`${ RUN }/sortcapy/get-rules/run?input[source]=comments`,
			{ headers }
		);
		expect( rules.status() ).toBe( 200 );
		expect( ( await rules.json() ).sources[ 0 ].rules.auto_threshold ).toBe(
			0.85
		);

		const updated = await page.request.post(
			`${ RUN }/sortcapy/update-rules/run`,
			{
				headers,
				data: { input: { source: 'comments', auto_threshold: 0.9 } },
			}
		);
		expect( updated.status() ).toBe( 200 );
		expect( ( await updated.json() ).rules.auto_threshold ).toBe( 0.9 );

		const enabled = await page.request.post(
			`${ RUN }/sortcapy/update-rules/run`,
			{
				headers,
				data: { input: { source: 'comments', enabled: false } },
			}
		);
		expect( enabled.status() ).toBe( 400 );
		expect( ( await enabled.json() ).code ).toBe(
			explainsInput()
				? 'sortcapy_enabled_not_allowed'
				: 'ability_invalid_input'
		);
	} );

	test( 'an agent finds and runs the abilities through MCP Adapter', async ( {
		page,
	} ) => {
		const mcp = await mcpSession( page.request, await restNonce( page ) );

		const tools = await mcp.call( 'tools/list', {} );
		const toolNames = ( tools.tools as { name: string }[] ).map(
			( tool ) => tool.name
		);
		expect( toolNames ).toEqual(
			expect.arrayContaining( [
				'mcp-adapter-discover-abilities',
				'mcp-adapter-get-ability-info',
				'mcp-adapter-execute-ability',
			] )
		);

		const discovered = await mcp.tool(
			'mcp-adapter-discover-abilities',
			{}
		);
		const abilities = ( discovered.abilities as { name: string }[] ).map(
			( ability ) => ability.name
		);
		expect( abilities ).toEqual(
			expect.arrayContaining( [
				'sortcapy/classify',
				'sortcapy/stats',
				'sortcapy/get-rules',
				'sortcapy/update-rules',
			] )
		);

		const info = await mcp.tool( 'mcp-adapter-get-ability-info', {
			ability_name: 'sortcapy/update-rules',
		} );
		expect( JSON.stringify( info ) ).toContain( '"destructive":true' );

		// "How much spam did my contact forms stop this week?"
		const stats = await mcp.tool( 'mcp-adapter-execute-ability', {
			ability_name: 'sortcapy/stats',
			parameters: { days: 7 },
		} );
		expect( stats.success ).toBe( true );
		expect( stats.data.period.days ).toBe( 7 );
		expect( Array.isArray( stats.data.sources ) ).toBe( true );

		const classified = await mcp.tool( 'mcp-adapter-execute-ability', {
			ability_name: 'sortcapy/classify',
			parameters: {
				text: 'Where can I find the opening hours?',
				categories: [
					{
						id: 'question',
						description: 'The visitor asks something.',
					},
					{ id: 'spam', description: 'Unsolicited advertising.' },
				],
			},
		} );
		expect( classified.success ).toBe( true );
		expect( [ 'question', 'spam' ] ).toContain( classified.data.label );
	} );
} );
