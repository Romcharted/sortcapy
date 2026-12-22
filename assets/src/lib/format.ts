/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { locale } from './locale';

/**
 * A share between 0 and 1 as a percentage, or a dash when there is no data.
 *
 * @param value    Share.
 * @param decimals Fraction digits.
 */
export function formatPercent( value: number | null, decimals = 0 ): string {
	if ( value === null || Number.isNaN( value ) ) {
		return '—';
	}
	return new Intl.NumberFormat( locale(), {
		style: 'percent',
		maximumFractionDigits: decimals,
		minimumFractionDigits: decimals,
	} ).format( value );
}

/**
 * A cost in billionths of a dollar, in dollars with enough digits to be
 * meaningful (a call costs about $0.00002).
 *
 * @param nanos Cost in nano-dollars.
 */
export function formatCost( nanos: number ): string {
	const dollars = nanos / 1e9;
	let digits = 2;
	if ( dollars > 0 && dollars < 0.01 ) {
		digits = 5;
	} else if ( dollars > 0 && dollars < 1 ) {
		digits = 4;
	}
	return new Intl.NumberFormat( locale(), {
		style: 'currency',
		currency: 'USD',
		minimumFractionDigits: digits,
		maximumFractionDigits: digits,
	} ).format( dollars );
}

/**
 * A list price per million tokens, in dollars with up to three decimals
 * ($0.042, $0.10), or "Free" at zero.
 *
 * @param dollars Price, USD per million tokens.
 */
export function formatPricePerMillion( dollars: number ): string {
	if ( dollars === 0 ) {
		return __( 'Free', 'sortcapy' );
	}
	return new Intl.NumberFormat( locale(), {
		style: 'currency',
		currency: 'USD',
		minimumFractionDigits: 2,
		maximumFractionDigits: 3,
	} ).format( dollars );
}

/**
 * A whole number with the locale's grouping.
 *
 * @param value Number.
 */
export function formatNumber( value: number ): string {
	return new Intl.NumberFormat( locale() ).format( value );
}

/**
 * A duration in milliseconds, or a dash.
 *
 * @param ms Milliseconds.
 */
export function formatMs( ms: number | null ): string {
	if ( ms === null ) {
		return '—';
	}
	return sprintf(
		/* translators: %s: number of milliseconds. */
		__( '%s ms', 'sortcapy' ),
		formatNumber( ms )
	);
}

/**
 * How long ago a date was, in the largest whole unit.
 *
 * @param iso ISO 8601 date with its offset.
 * @param now Current time in milliseconds.
 */
export function formatAge( iso: string, now: number = Date.now() ): string {
	const seconds = Math.max(
		0,
		Math.round( ( now - new Date( iso ).getTime() ) / 1000 )
	);
	const days = Math.floor( seconds / 86400 );
	if ( days > 0 ) {
		/* translators: %d: number of days. */
		return sprintf( _n( '%d day', '%d days', days, 'sortcapy' ), days );
	}
	const hours = Math.floor( seconds / 3600 );
	if ( hours > 0 ) {
		/* translators: %d: number of hours. */
		return sprintf( _n( '%d hour', '%d hours', hours, 'sortcapy' ), hours );
	}
	const minutes = Math.max( 1, Math.floor( seconds / 60 ) );
	return sprintf(
		/* translators: %d: number of minutes. */
		_n( '%d minute', '%d minutes', minutes, 'sortcapy' ),
		minutes
	);
}

/**
 * A date and time in the admin's locale.
 *
 * @param iso ISO 8601 date.
 */
export function formatDateTime( iso: string ): string {
	return new Intl.DateTimeFormat( locale(), {
		dateStyle: 'medium',
		timeStyle: 'short',
	} ).format( new Date( iso ) );
}

/**
 * A calendar day (YYYY-MM-DD) as a short date, read as a local day.
 *
 * @param day Date without time.
 */
export function formatDay( day: string ): string {
	const [ year = 1970, month = 1, date = 1 ] = day.split( '-' ).map( Number );
	return new Intl.DateTimeFormat( locale(), {
		day: 'numeric',
		month: 'short',
	} ).format( new Date( year, month - 1, date ) );
}

/**
 * A calendar day (YYYY-MM-DD) with its year, read as a local day.
 *
 * @param day Date without time.
 */
export function formatFullDay( day: string ): string {
	const [ year = 1970, month = 1, date = 1 ] = day.split( '-' ).map( Number );
	return new Intl.DateTimeFormat( locale(), { dateStyle: 'medium' } ).format(
		new Date( year, month - 1, date )
	);
}

/**
 * A remaining time, rounded: "less than a minute", "12 minutes", "3 hours".
 *
 * @param seconds Duration in seconds.
 */
export function formatDuration( seconds: number ): string {
	if ( seconds < 60 ) {
		return __( 'less than a minute', 'sortcapy' );
	}
	const minutes = Math.round( seconds / 60 );
	if ( minutes < 90 ) {
		return sprintf(
			/* translators: %d: number of minutes. */
			_n( '%d minute', '%d minutes', minutes, 'sortcapy' ),
			minutes
		);
	}
	const hours = Math.round( minutes / 60 );
	return sprintf(
		/* translators: %d: number of hours. */
		_n( '%d hour', '%d hours', hours, 'sortcapy' ),
		hours
	);
}
