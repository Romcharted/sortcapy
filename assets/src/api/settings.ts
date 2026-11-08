/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

export type ProviderId = 'openrouter' | 'typesafe' | 'vercel' | 'cloudflare';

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
	cloudflare_skip_payload_logs: boolean;
}

/** A pinned model of a provider. */
export interface ModelInfo {
	id: string;
	label: string;
	family: 'jev' | 'clef';
	context_tokens: number;
	/** List price, USD per million input tokens. */
	list_price: number;
	/** Price used by SortCapy (the list price unless changed). */
	price: number;
	/** Most characters of text the model reads in every language. */
	text_limit: number;
}

/** Account ID of a provider that puts one in its URL (not a secret). */
export interface AccountDescription {
	required: boolean;
	account_id: string | null;
	source: 'constant' | 'database' | 'none';
	constant_name: string | null;
	constant_defined: boolean;
}

export interface ProviderInfo {
	id: ProviderId;
	label: string;
	models: ModelInfo[];
	default_model: string;
	model: string;
	key_url: string;
	privacy_url: string;
	key: KeyDescription;
	account: AccountDescription;
}

/** Response of GET /sortcapy/v1/settings (see src/Rest/SettingsController.php). */
export interface Settings {
	provider: ProviderId;
	model: string;
	privacy: Privacy;
	/** Price of the selected model, USD per million input tokens. */
	price: number;
	/** Most characters of text the selected model reads. */
	text_limit: number;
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
	/** Account ID of the provider ('' removes it). */
	account_id?: string;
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
	account_id?: string;
} ): Promise< KeyTestResult > {
	return apiFetch< KeyTestResult >( {
		path: `${ PATH }/test-key`,
		method: 'POST',
		data: request,
	} );
}

/**
 * Whether a typed value is a Cloudflare account ID: 32 hexadecimal characters.
 *
 * @param value Typed value.
 */
export function isAccountId( value: string ): boolean {
	return /^[0-9a-f]{32}$/i.test( value.trim() );
}
