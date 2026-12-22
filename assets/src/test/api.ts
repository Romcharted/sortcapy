import apiFetch from '@wordpress/api-fetch';
import { vi } from 'vitest';

/** A request, as given to apiFetch. The test file mocks the module. */
export type Call = {
	path: string;
	method?: string;
	data?: Record< string, unknown >;
};

/**
 * Answers the requests by method and path; any other one fails.
 *
 * @param handlers Answers, such as `GET /sortcapy/v1/settings`.
 */
export function routeApi(
	handlers: Record< string, ( call: Call ) => unknown >
) {
	vi.mocked( apiFetch ).mockImplementation( ( options ) => {
		const call = options as Call;
		const handler = handlers[ `${ call.method ?? 'GET' } ${ call.path }` ];
		if ( ! handler ) {
			return Promise.reject(
				new Error( `Unexpected ${ call.method } ${ call.path }` )
			);
		}
		try {
			return Promise.resolve( handler( call ) );
		} catch ( error ) {
			return Promise.reject( error );
		}
	} );
}

/**
 * The requests made to a route.
 *
 * @param method Method.
 * @param path   Path.
 */
export function calls( method: string, path: string ): Call[] {
	return vi
		.mocked( apiFetch )
		.mock.calls.map( ( [ options ] ) => options as Call )
		.filter(
			( call ) =>
				( call.method ?? 'GET' ) === method && call.path === path
		);
}
