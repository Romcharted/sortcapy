/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import type { SourceGroup } from './sources';

/** Response of /sortcapy/v1/onboarding (see src/Rest/OnboardingController.php). */
export interface OnboardingState {
	status: 'pending' | 'done' | 'skipped';
	needed: boolean;
}

/** An integration found on the site. */
export interface FoundSource {
	id: string;
	label: string;
	group: SourceGroup;
	enabled: boolean;
	/** Items received over `days`, null when the plugin keeps no history. */
	count: number | null;
	/** Items that already wait for moderation, null when it has no such state. */
	waiting: number | null;
}

/** Response of GET /sortcapy/v1/onboarding/estimate. */
export interface SiteEstimate {
	days: number;
	sources: FoundSource[];
	/** The most one item should cost, in nanodollars. */
	item_nanos: number;
}

/**
 * Ends the assistant.
 *
 * @param status  How.
 * @param sources Integrations to turn on, the others being turned off;
 *                without it, nothing changes.
 */
export function finishOnboarding(
	status: OnboardingState[ 'status' ],
	sources?: string[]
): Promise< OnboardingState > {
	return apiFetch< OnboardingState >( {
		path: '/sortcapy/v1/onboarding',
		method: 'POST',
		data: { status, ...( sources ? { sources } : {} ) },
	} );
}

export function fetchSiteEstimate(): Promise< SiteEstimate > {
	return apiFetch< SiteEstimate >( {
		path: '/sortcapy/v1/onboarding/estimate',
	} );
}
