/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

/** An account that may receive the weekly summary. */
export interface DigestCandidate {
	id: number;
	name: string;
	/** The person looking at the screen. */
	current: boolean;
}

/** The last send, or why a week was skipped. */
export interface DigestLastSend {
	/** First local day of the week (YYYY-MM-DD). */
	week: string;
	/** ISO 8601, UTC. */
	sent_at: string;
	/** Date and time in the site's time zone. */
	sent_label: string;
	sent: number;
	failed: number;
	/** '', 'late', 'demo' or 'sending'. */
	skipped: string;
}

/** The weekly summary setting (src/Rest/DigestController.php). */
export interface DigestSettings {
	enabled: boolean;
	/** Day of the week, 1 (Monday) to 7 (Sunday). */
	day: number;
	/** Local hour of the send, in the site's time zone. */
	hour: number;
	recipients: number[];
	candidates: DigestCandidate[];
	/** Most recipients. */
	max: number;
	/** Demo mode: the preview shows sample figures, no test is sent. */
	demo: boolean;
	/** Next send, ISO 8601, or null when off. */
	next: string | null;
	/** Next send in the site's time zone (the one the send follows). */
	next_label: string | null;
	last: DigestLastSend | null;
}

export interface DigestUpdate {
	enabled?: boolean;
	day?: number;
	recipients?: number[];
}

/** The e-mail of last week, as the current user would get it. */
export interface DigestPreview {
	subject: string;
	preheader: string;
	html: string;
	text: string;
	/** Sample figures (demo mode). */
	sample: boolean;
}

export function fetchDigest(): Promise< DigestSettings > {
	return apiFetch< DigestSettings >( { path: '/sortcapy/v1/digest' } );
}

export function saveDigest( data: DigestUpdate ): Promise< DigestSettings > {
	return apiFetch< DigestSettings >( {
		path: '/sortcapy/v1/digest',
		method: 'POST',
		data,
	} );
}

export function fetchDigestPreview(): Promise< DigestPreview > {
	return apiFetch< DigestPreview >( {
		path: '/sortcapy/v1/digest/preview',
	} );
}

export function sendDigestTest(): Promise< { sent: boolean; to: string } > {
	return apiFetch< { sent: boolean; to: string } >( {
		path: '/sortcapy/v1/digest/test',
		method: 'POST',
	} );
}
