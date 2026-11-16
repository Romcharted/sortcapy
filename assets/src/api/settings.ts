/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

export type ProviderId =
	'openrouter' | 'typesafe' | 'vercel' | 'cloudflare' | 'google';

/** The site's WordPress AI connector (WordPress 7.0+): no SortCapy key. */
export const CONNECTOR = 'wp_ai_client';

/** Every provider SortCapy can use: one with a key, or the connector. */
export type SelectedProvider = ProviderId | typeof CONNECTOR;

/**
 * The provider whose key the settings edit: the selected one, or the first
 * one while the WordPress AI connector is in use.
 *
 * @param settings Settings.
 */
export function keyProvider(
	settings: Pick< Settings, 'provider' | 'providers' >
): ProviderId {
	return settings.provider === CONNECTOR
		? ( settings.providers[ 0 ]?.id ?? 'openrouter' )
		: settings.provider;
}

/** The WordPress AI connector (src/Rest/SettingsController.php). */
export interface ConnectorInfo {
	/** WordPress has the AI Client (7.0+). */
	supported: boolean;
	/** A connector set up in Settings > Connectors can generate text. */
	available: boolean;
	/** SortCapy uses it instead of a key of its own. */
	in_use: boolean;
	/** Names of the configured connectors (OpenAI, Anthropic…). */
	providers: string[];
	/** Its decisions may act on their own (otherwise: suggestions only). */
	acts_alone: boolean;
	/** Settings > Connectors. */
	settings_url: string;
}

/** Public description of an API key. The key itself is never sent back. */
export interface KeyDescription {
	has_key: boolean;
	source: 'constant' | 'database' | 'network' | 'none';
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

/** Kinds of input a model reads (src/Jev/InputType.php). */
export type InputType = 'text' | 'image' | 'audio' | 'video' | 'pdf';

/** Decision model families (src/Jev/ModelFamily.php). */
export type ModelFamily = 'jev' | 'clef' | 'gemini_decision' | 'connector';

/** A pinned model of a provider. */
export interface ModelInfo {
	id: string;
	label: string;
	family: ModelFamily;
	context_tokens: number;
	/** List price, USD per million input tokens. */
	list_price: number;
	/** List price, USD per million output tokens (0: answers are probabilities). */
	output_price: number;
	/** Price used by SortCapy (the list price unless changed). */
	price: number;
	/** Most characters of text the model reads in every language. */
	text_limit: number;
	/** Kinds of input the provider documents for this model. */
	inputs: InputType[];
	/** Served under the gateway's zero data retention routing. */
	zero_data_retention: boolean;
	/** What SortCapy sends this model in images. */
	images?: ModelImages;
}

/** Images SortCapy sends a model (src/Jev/ImageSupport.php). */
export interface ModelImages {
	/** Whether the Sources' images go to this model. */
	sent: boolean;
	/** Why not: text_only, beta (a maker's beta) or undocumented. */
	reason: 'text_only' | 'beta' | 'undocumented' | null;
	beta: boolean;
	max_count: number;
	max_side: number;
	tokens_per_image: number | null;
}

/** Calls paused after failures or a refused key (src/Jev/CircuitBreaker.php). */
export interface BreakerState {
	open: boolean;
	/** Unix time at which calls resume. */
	until: number | null;
	/** The same, in the site's time zone and time format. */
	until_label?: string | null;
	/** ErrorKind that opened it. */
	reason: string | null;
	/** Label of the provider that failed. */
	provider: string | null;
	/** Opened by a 401, 402 or 403. */
	key_refused: boolean;
}

/** Account ID of a provider that puts one in its URL (not a secret). */
export interface AccountDescription {
	required: boolean;
	account_id: string | null;
	source: 'constant' | 'database' | 'network' | 'none';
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

/** State of the shadow model (src/Pipeline/Shadow.php). */
export type ShadowState =
	'off' | 'active' | 'same_model' | 'no_key' | 'cap_reached' | 'paused';

/**
 * The shadow model: a second model that classifies a sample of
 * the traffic again, in the background, and decides nothing.
 */
export interface ShadowInfo {
	enabled: boolean;
	provider: ProviderId | null;
	model: string | null;
	/** Share of the traffic, 1 to 100 %. */
	sample_rate: number;
	/** Most it may spend in a calendar month, USD. */
	monthly_cap: number;
	provider_label: string | null;
	model_label: string | null;
	/** USD per million input tokens. */
	price: number | null;
	output_price: number | null;
	text_limit: number | null;
	state: ShadowState;
	has_key: boolean;
	/** YYYYMM, in the site's time zone. */
	month: string;
	spent_nanos: number;
	cap_nanos: number;
	/** What the saved setting would spend in 30 days, from the last 30 days' traffic. */
	estimate_nanos: number | null;
	breaker: BreakerState;
}

export interface ShadowUpdate {
	enabled?: boolean;
	provider?: ProviderId;
	model?: string;
	sample_rate?: number;
	monthly_cap?: number;
}

/** Response of GET /sortcapy/v1/settings (see src/Rest/SettingsController.php). */
export interface Settings {
	provider: SelectedProvider;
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
	/**
	 * The site stores no key of its own and uses the network key, with the
	 * provider and model a network administrator chose (multisite).
	 */
	follows_network: boolean;
	/** Whether deleting the plugin erases everything it stored. */
	erase_on_uninstall: boolean;
	/** Calls paused after failures or a refused key. */
	breaker: BreakerState;
	/** The shadow model. */
	shadow: ShadowInfo;
	connector: ConnectorInfo;
}

export interface Retention {
	raw_days: number;
	decision_days: number;
	feedback_days: number;
}

export interface SettingsUpdate {
	provider?: SelectedProvider;
	model?: string;
	privacy?: Partial< Privacy >;
	price?: number;
	/** Write-only: sent once, never returned. */
	api_key?: string;
	/** Provider the api_key belongs to, when not the active one (the shadow model's). */
	key_provider?: ProviderId;
	shadow?: ShadowUpdate;
	/** Account ID of the provider ('' removes it). */
	account_id?: string;
	retention?: Partial< Retention >;
	demo?: boolean;
	erase_on_uninstall?: boolean;
	connector_acts_alone?: boolean;
}

/** Response of POST /sortcapy/v1/settings/test-key. */
export interface KeyTestResult {
	ok: boolean;
	provider: SelectedProvider;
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

/**
 * "Switch to this model": the shadow model becomes the active one, and the
 * active one the shadow model, with the same share and cap.
 */
export function switchModel(): Promise< Settings > {
	return apiFetch< Settings >( {
		path: `${ PATH }/switch-model`,
		method: 'POST',
	} );
}

export function deleteKey( provider: ProviderId ): Promise< Settings > {
	return apiFetch< Settings >( {
		path: `${ PATH }/key?provider=${ encodeURIComponent( provider ) }`,
		method: 'DELETE',
	} );
}

export function testKey( request: {
	provider: SelectedProvider;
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
