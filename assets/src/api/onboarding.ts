/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

/** Response of /sortcapy/v1/onboarding (see src/Rest/OnboardingController.php). */
export interface OnboardingState {
	status: 'pending' | 'done' | 'skipped';
	needed: boolean;
}

/** Response of GET /sortcapy/v1/onboarding/estimate. */
export interface MonthlyEstimate {
	days: number;
	sources: Array< { id: string; label: string; count: number | null } >;
	total: number;
	/** Mean input tokens per request. */
	tokens: number;
	/** Whether the mean comes from real decisions (else a typical value). */
	tokens_measured: boolean;
	/** USD per million input tokens. */
	price: number;
	provider: string;
	model: string;
	/** Items per request assumed by the estimate. */
	per_request: number;
	low_nanos: number;
	high_nanos: number;
}

export function finishOnboarding(
	status: OnboardingState[ 'status' ]
): Promise< OnboardingState > {
	return apiFetch< OnboardingState >( {
		path: '/sortcapy/v1/onboarding',
		method: 'POST',
		data: { status },
	} );
}

export function fetchMonthlyEstimate(): Promise< MonthlyEstimate > {
	return apiFetch< MonthlyEstimate >( {
		path: '/sortcapy/v1/onboarding/estimate',
	} );
}
