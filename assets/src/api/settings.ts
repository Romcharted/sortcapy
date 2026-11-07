/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

export type ProviderId = 'openrouter' | 'typesafe' | 'vercel';

/** Public description of an API key. The key itself is never sent back. */
export interface KeyDescription {
	has_key: boolean;
	source: 'constant' | 'database' | 'none';
	constant_name: string;
	constant_defined: boolean;
	fingerprint: string | null;
	status: 'ok' | 'undecryptable' | 'missing';
	updated_at: number | null;
}

export interface Privacy {
	openrouter_zdr: boolean;
	openrouter_deny_data_collection: boolean;
	vercel_disallow_prompt_training: boolean;
	vercel_zero_data_retention: boolean;
}

export interface ProviderInfo {
	id: ProviderId;
	label: string;
	models: string[];
	default_model: string;
	model: string;
	key_url: string;
	privacy_url: string;
	key: KeyDescription;
}

/** Response of GET /sortcapy/v1/settings (see src/Rest/SettingsController.php). */
export interface Settings {
	provider: ProviderId;
	model: string;
	privacy: Privacy;
	/** Unit price, USD per million input tokens (bulk estimates). */
	price: number;
	key: KeyDescription;
	providers: ProviderInfo[];
	/** Retention periods in days (feedback_days 0 = without limit). */
	retention: Retention;
	/** Whether the admin shows sample data and simulated results. */
	demo: boolean;
	/** Whether the demo can be turned on: no API key exists. */
	demo_available: boolean;
	/** Whether deleting the plugin erases everything it stored. */
	erase_on_uninstall: boolean;
}

export interface Retention {
	raw_days: number;
	decision_days: number;
	feedback_days: number;
}

export interface SettingsUpdate {
	provider?: ProviderId;
	model?: string;
	privacy?: Partial< Privacy >;
	price?: number;
	/** Write-only: sent once, never returned. */
	api_key?: string;
	retention?: Partial< Retention >;
	demo?: boolean;
	erase_on_uninstall?: boolean;
}

/** Response of POST /sortcapy/v1/settings/test-key. */
export interface KeyTestResult {
	ok: boolean;
	provider: ProviderId;
	model_requested: string;
	model_served: string | null;
	latency_ms: number;
	usage: {
		input_tokens: number;
		output_tokens: number;
		cost: number | null;
	} | null;
	error: {
		code: string;
		message: string;
		upstream_status: number;
	} | null;
}

const PATH = '/sortcapy/v1/settings';

export function fetchSettings(): Promise< Settings > {
	return apiFetch< Settings >( { path: PATH } );
}

export function saveSettings( update: SettingsUpdate ): Promise< Settings > {
	return apiFetch< Settings >( { path: PATH, method: 'POST', data: update } );
}

export function deleteKey( provider: ProviderId ): Promise< Settings > {
	return apiFetch< Settings >( {
		path: `${ PATH }/key?provider=${ encodeURIComponent( provider ) }`,
		method: 'DELETE',
	} );
}

export function testKey( request: {
	provider: ProviderId;
	model?: string;
	api_key?: string;
} ): Promise< KeyTestResult > {
	return apiFetch< KeyTestResult >( {
		path: `${ PATH }/test-key`,
		method: 'POST',
		data: request,
	} );
}
