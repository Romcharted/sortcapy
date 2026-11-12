/**
 * Internal dependencies
 */
import type { ShadowInfo } from '@/api/settings';

/**
 * The shadow model as GET /settings returns it when it was never set (lot
 * 20.2), with optional changes.
 *
 * @param overrides Fields to change.
 */
export function shadowInfo(
	overrides: Partial< ShadowInfo > = {}
): ShadowInfo {
	return {
		enabled: false,
		provider: null,
		model: null,
		sample_rate: 10,
		monthly_cap: 1,
		provider_label: null,
		model_label: null,
		price: null,
		output_price: null,
		text_limit: null,
		state: 'off',
		has_key: false,
		month: '202611',
		spent_nanos: 0,
		cap_nanos: 1_000_000_000,
		estimate_nanos: null,
		breaker: {
			open: false,
			until: null,
			until_label: null,
			reason: null,
			provider: null,
			key_refused: false,
		},
		...overrides,
	};
}
