/**
 * External dependencies
 */
import { useEffect, type RefObject } from 'react';

/** Where the keys belong to something else: fields, menus, panels. */
const ELSEWHERE =
	'input:not([type="checkbox"]), textarea, select, [contenteditable="true"], [role="dialog"], [role="alertdialog"], [role="menu"], [role="listbox"], [role="combobox"]';

/**
 * Keyboard of a list: J and K move from item to item, Enter acts on the
 * focused one. The keys only work while the focus is on the page itself or
 * inside SortCapy, never in a field, a menu or a panel, and Enter only on
 * the item (its buttons keep their own Enter).
 *
 * @param list    The list; its items carry `data-review-item`.
 * @param onEnter Called with the identifier of the focused item.
 */
export function useListKeys(
	list: RefObject< HTMLElement >,
	onEnter: ( id: number ) => void
): void {
	useEffect( () => {
		const onKeyDown = ( event: KeyboardEvent ) => {
			if (
				event.defaultPrevented ||
				event.ctrlKey ||
				event.metaKey ||
				event.altKey ||
				! list.current
			) {
				return;
			}
			const page = list.current.ownerDocument;
			const focused = page.activeElement;
			if (
				focused &&
				focused !== page.body &&
				( focused.closest( ELSEWHERE ) ||
					! focused.closest(
						'#sortcapy-root, [data-sortcapy-list]'
					) )
			) {
				return;
			}
			const items = Array.from(
				list.current.querySelectorAll< HTMLElement >(
					'[data-review-item]'
				)
			);
			const index = items.findIndex(
				( item ) => focused && item.contains( focused )
			);
			const key = event.key.toLowerCase();
			if ( key === 'j' || key === 'k' ) {
				const next =
					key === 'j'
						? Math.min( index + 1, items.length - 1 )
						: Math.max( index - 1, 0 );
				items[ next ]?.focus();
				items[ next ]?.scrollIntoView?.( { block: 'nearest' } );
				event.preventDefault();
				return;
			}
			const item = items[ index ];
			if (
				event.key === 'Enter' &&
				! event.repeat &&
				item &&
				item === focused
			) {
				event.preventDefault();
				onEnter( Number( item.dataset.reviewItem ) );
			}
		};
		document.addEventListener( 'keydown', onKeyDown );
		return () => document.removeEventListener( 'keydown', onKeyDown );
	}, [ list, onEnter ] );
}
