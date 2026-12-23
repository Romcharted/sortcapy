/**
 * Internal dependencies
 */
import { locale } from '@/lib/locale';

/**
 * An amount rounded up to the next cent, never zero.
 *
 * @param nanos Amount in nanodollars.
 */
export function centsAbove( nanos: number ): string {
	return new Intl.NumberFormat( locale(), {
		style: 'currency',
		currency: 'USD',
	} ).format( Math.max( 1, Math.ceil( nanos / 1e7 ) ) / 100 );
}
