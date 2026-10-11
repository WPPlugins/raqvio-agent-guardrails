import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';

const NS = '/raqvio-ag/v1';

/**
 * Call the raqvio-ag/v1 REST API. Cookie auth + the wp_rest nonce are handled by
 * the apiFetch middleware core registers on admin pages.
 *
 * @param {string} path            Route under the namespace.
 * @param {Object} options         apiFetch options (method, data).
 * @param {Object} [options.query] Query args appended to the path.
 * @return {Promise<*>} Response body.
 */
export function api( path, { query, ...options } = {} ) {
	return apiFetch( {
		path: addQueryArgs( NS + path, query || {} ),
		...options,
	} );
}

/**
 * Same as api() but also returns pagination headers.
 *
 * @param {string} path  Route.
 * @param {Object} query Query args.
 * @return {Promise<{items: Array, total: number, totalPages: number}>} Page.
 */
export async function apiPaged( path, query = {} ) {
	const response = await apiFetch( {
		path: addQueryArgs( NS + path, query ),
		parse: false,
	} );
	const items = await response.json();
	return {
		items,
		total: parseInt( response.headers.get( 'X-WP-Total' ) || '0', 10 ),
		totalPages: parseInt(
			response.headers.get( 'X-WP-TotalPages' ) || '1',
			10
		),
	};
}

export const config = window.raqvioAgAdmin || {};
