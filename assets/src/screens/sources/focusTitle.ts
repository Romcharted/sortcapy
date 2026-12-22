/**
 * Moves the focus to the title of the page: screen readers read it, and Tab
 * goes on from there. For a change of page that does not reload.
 */
export function focusTitle(): void {
	const title = document.querySelector< HTMLElement >( '#sortcapy-root h1' );
	if ( title ) {
		title.tabIndex = -1;
		title.style.outline = 'none';
		title.focus( { preventScroll: true } );
	}
}
