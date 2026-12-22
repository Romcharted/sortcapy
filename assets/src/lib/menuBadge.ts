/**
 * WordPress dependencies
 */
import { _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { formatNumber } from '@/lib/format';

/**
 * Keeps the number next to "To review" in the admin menu (printed by
 * src/Admin/Menu.php) in step with the queue on screen, without a reload.
 *
 * @param count Items waiting for a person.
 */
export function setReviewCount( count: number ): void {
	const badge = document.querySelector( '.sortcapy-review-count' );
	if ( ! badge ) {
		return;
	}
	if ( count === 0 ) {
		badge.remove();
		return;
	}
	const [ visible, spoken ] = badge.children;
	if ( visible && spoken ) {
		visible.textContent = formatNumber( count );
		spoken.textContent = sprintf(
			/* translators: %s: number of items. */
			_n( '%s item to review', '%s items to review', count, 'sortcapy' ),
			formatNumber( count )
		);
	}
}
