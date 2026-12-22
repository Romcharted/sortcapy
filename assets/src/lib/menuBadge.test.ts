import { beforeEach, describe, expect, it } from 'vitest';

import { setReviewCount } from './menuBadge';

describe( 'setReviewCount', () => {
	beforeEach( () => {
		document.body.innerHTML =
			'<a>To review <span class="awaiting-mod sortcapy-review-count"><span aria-hidden="true">3</span><span class="screen-reader-text">3 items to review</span></span></a>';
	} );

	it( 'updates the number and its text for screen readers', () => {
		setReviewCount( 1 );
		const badge = document.querySelector( '.sortcapy-review-count' );
		expect( badge?.children[ 0 ] ).toHaveTextContent( /^1$/ );
		expect( badge?.children[ 1 ] ).toHaveTextContent( '1 item to review' );
	} );

	it( 'removes the badge once nothing waits', () => {
		setReviewCount( 0 );
		expect( document.querySelector( '.sortcapy-review-count' ) ).toBeNull();
		expect( () => setReviewCount( 4 ) ).not.toThrow();
	} );
} );
