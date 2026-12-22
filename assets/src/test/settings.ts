import type {
	AccountDescription,
	KeyDescription,
	ModelInfo,
	ProviderInfo,
	Settings,
} from '@/api/settings';
import { shadowInfo } from './shadow';

/**
 * A key description, missing unless told otherwise.
 *
 * @param overrides Fields to change.
 */
export function key(
	overrides: Partial< KeyDescription > = {}
): KeyDescription {
	return {
		has_key: false,
		source: 'none',
		constant_name: 'SORTCAPY_OPENROUTER_API_KEY',
		constant_defined: false,
		fingerprint: null,
		status: 'missing',
		updated_at: null,
		...overrides,
	};
}

/**
 * A Jev model.
 *
 * @param id    Identifier.
 * @param price Price used for estimates.
 */
export function jev( id: string, price = 0.042 ): ModelInfo {
	return {
		id,
		label: id.includes( '1.13' ) ? 'Jev 1.13' : 'Jev 1.14',
		family: 'jev',
		context_tokens: 32000,
		list_price: 0.042,
		output_price: 0,
		price,
		text_limit: 30000,
		inputs: [ 'text', 'image' ],
		zero_data_retention: true,
	};
}

/**
 * A Gemini Decision model, served without zero data retention.
 *
 * @param id     Identifier.
 * @param inputs What it can read.
 */
export function gemini( id: string, inputs: ModelInfo[ 'inputs' ] ): ModelInfo {
	return {
		id,
		label: 'Gemini Decision 1',
		family: 'gemini_decision',
		context_tokens: 262144,
		list_price: 0.1,
		output_price: 0,
		price: 0.1,
		text_limit: 200000,
		inputs,
		zero_data_retention: false,
	};
}

function clef(
	name: string,
	label: string,
	context: number,
	price: number,
	limit: number
): ModelInfo {
	return {
		id: `@cf/cloudflare/${ name }`,
		label,
		family: 'clef',
		context_tokens: context,
		list_price: price,
		output_price: 0,
		price,
		text_limit: limit,
		inputs: [ 'text', 'image' ],
		zero_data_retention: true,
	};
}

const noAccount: AccountDescription = {
	required: false,
	account_id: null,
	source: 'none',
	constant_name: null,
	constant_defined: false,
};

/**
 * A provider without a key, as the server describes it.
 *
 * @param id        Provider.
 * @param overrides Fields to change.
 */
export function provider(
	id: ProviderInfo[ 'id' ],
	overrides: Partial< ProviderInfo > = {}
): ProviderInfo {
	const base: Record< ProviderInfo[ 'id' ], ProviderInfo > = {
		openrouter: {
			id: 'openrouter',
			label: 'OpenRouter',
			models: [
				jev( 'typesafe/jev-1.14' ),
				jev( 'typesafe/jev-1.13' ),
				gemini( 'google/gemini-decision-1', [
					'text',
					'image',
					'audio',
					'video',
					'pdf',
				] ),
			],
			default_model: 'typesafe/jev-1.14',
			model: 'typesafe/jev-1.14',
			key_url: 'https://openrouter.ai/settings/keys',
			privacy_url:
				'https://openrouter.ai/docs/guides/privacy/data-collection',
			key: key(),
			account: noAccount,
		},
		typesafe: {
			id: 'typesafe',
			label: 'TypeSafe',
			models: [ jev( 'jev-1.14.0' ), jev( 'jev-1.13.0' ) ],
			default_model: 'jev-1.14.0',
			model: 'jev-1.14.0',
			key_url: 'https://console.typesafe.ai/keys',
			privacy_url: 'https://typesafe.ai/legal/privacy-policy',
			key: key( { constant_name: 'SORTCAPY_TYPESAFE_API_KEY' } ),
			account: noAccount,
		},
		vercel: {
			id: 'vercel',
			label: 'Vercel AI Gateway',
			models: [ jev( 'typesafe-ai/jev-1.14.0' ) ],
			default_model: 'typesafe-ai/jev-1.14.0',
			model: 'typesafe-ai/jev-1.14.0',
			key_url:
				'https://vercel.com/docs/ai-gateway/authentication-and-byok',
			privacy_url:
				'https://vercel.com/docs/ai-gateway/security-and-compliance/zdr',
			key: key( { constant_name: 'SORTCAPY_VERCEL_API_KEY' } ),
			account: noAccount,
		},
		cloudflare: {
			id: 'cloudflare',
			label: 'Cloudflare',
			models: [
				jev( 'typesafe/jev-1.14.0' ),
				clef( 'clef-flash', 'Clef Flash', 24576, 0.038, 22000 ),
				clef( 'clef', 'Clef', 65536, 0.24, 58000 ),
				clef( 'clef-omni', 'Clef Omni', 64000, 0.15, 58000 ),
			],
			default_model: 'typesafe/jev-1.14.0',
			model: 'typesafe/jev-1.14.0',
			key_url: 'https://dash.cloudflare.com/profile/api-tokens',
			privacy_url: 'https://www.cloudflare.com/privacypolicy/',
			key: key( { constant_name: 'SORTCAPY_CLOUDFLARE_API_TOKEN' } ),
			account: {
				required: true,
				account_id: null,
				source: 'none',
				constant_name: 'SORTCAPY_CLOUDFLARE_ACCOUNT_ID',
				constant_defined: false,
			},
		},
		google: {
			id: 'google',
			label: 'Google AI Studio',
			models: [
				gemini( 'gemini-decision-1', [
					'text',
					'image',
					'audio',
					'video',
					'pdf',
				] ),
			],
			default_model: 'gemini-decision-1',
			model: 'gemini-decision-1',
			key_url: 'https://aistudio.google.com/apikey',
			privacy_url: 'https://aistudio.google.com/docs/terms',
			key: key( { constant_name: 'SORTCAPY_GOOGLE_API_KEY' } ),
			account: noAccount,
		},
	};
	return { ...base[ id ], ...overrides };
}

/**
 * The settings of a new site.
 *
 * @param providers Providers that differ from the ones without a key.
 */
export function settings( providers: ProviderInfo[] = [] ): Settings {
	const list = [
		'openrouter',
		'typesafe',
		'vercel',
		'cloudflare',
		'google',
	].map(
		( id ) =>
			providers.find( ( item ) => item.id === id ) ??
			provider( id as ProviderInfo[ 'id' ] )
	);
	return {
		provider: 'openrouter',
		model: 'typesafe/jev-1.14',
		privacy: {
			openrouter_zdr: true,
			openrouter_deny_data_collection: true,
			vercel_disallow_prompt_training: true,
			vercel_zero_data_retention: false,
			cloudflare_skip_payload_logs: true,
		},
		price: 0.042,
		text_limit: 30000,
		key: list[ 0 ]!.key,
		providers: list,
		retention: { raw_days: 15, decision_days: 90, feedback_days: 0 },
		demo: false,
		demo_available: true,
		follows_network: false,
		erase_on_uninstall: true,
		breaker: {
			open: false,
			until: null,
			reason: null,
			provider: null,
			key_refused: false,
		},
		shadow: shadowInfo(),
		connector: {
			supported: false,
			available: false,
			in_use: false,
			providers: [],
			acts_alone: false,
			settings_url: '/wp-admin/options-connectors.php',
		},
	};
}

/** A key saved in the database that can be read. */
export const savedKey = key( {
	has_key: true,
	source: 'database',
	fingerprint: '5c195f96',
	status: 'ok',
	updated_at: 1793805710,
} );
