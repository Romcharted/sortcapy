import { act, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';

import type { EditorConfig, Suggestion, SuggestResponse } from '@/api/editor';
import { SuggestPanel } from './SuggestPanel';
import {
	estimateNanos,
	hasText,
	plainText,
	readConfig,
	signature,
	type DraftText,
} from './draft';

const CONFIG: EditorConfig = {
	status: 'ready',
	pausedUntil: null,
	settingsUrl: '/wp-admin/admin.php?page=sortcapy-settings',
	billedBy: '',
	images: false,
	taxonomies: [
		{ slug: 'category', restBase: 'categories', label: 'Category' },
	],
	estimate: {
		baseTokens: 100,
		charsPerToken: 4,
		textLimit: 2000,
		nanosPerToken: 42,
		imageTokens: 280,
	},
};

const DRAFT: DraftText = {
	title: 'A night of astronomy',
	excerpt: '',
	content:
		'<!-- wp:paragraph --><p>Jupiter and its moons.</p><!-- /wp:paragraph -->',
	featuredMedia: 0,
};

const ASTRONOMY: Suggestion = {
	term_id: 12,
	taxonomy: 'category',
	taxonomy_label: 'Category',
	rest_base: 'categories',
	name: 'Astronomy',
	path: 'Science › Astronomy',
	probability: 0.72,
	best: true,
};

const RESPONSE: SuggestResponse = {
	suggestions: [
		ASTRONOMY,
		{
			...ASTRONOMY,
			term_id: 13,
			name: 'Travel',
			path: 'Travel',
			probability: 0.18,
			best: false,
		},
	],
	none: false,
	provider: 'openrouter',
	model: 'typesafe/jev-1.14-20261014',
	images_sent: 0,
	cached: false,
	cost_nanos: 13020,
	latency_ms: 420,
};

function setup(
	overrides: Partial< Parameters< typeof SuggestPanel >[ 0 ] > = {}
) {
	const request = vi.fn().mockResolvedValue( RESPONSE );
	const onToggle = vi.fn();
	const checked = new Set< number >();
	const props = {
		config: CONFIG,
		draft: DRAFT,
		isChecked: ( suggestion: Suggestion ) =>
			checked.has( suggestion.term_id ),
		onToggle,
		request,
		...overrides,
	};
	const view = render( <SuggestPanel { ...props } /> );
	return { ...view, props, request, onToggle, checked };
}

describe( 'draft helpers', () => {
	it( 'reads text as the server does', () => {
		expect( plainText( DRAFT.content ) ).toBe( 'Jupiter and its moons.' );
		expect( hasText( { ...DRAFT, title: ' ', content: '<p> </p>' } ) ).toBe(
			false
		);
		expect( hasText( { ...DRAFT, content: '' } ) ).toBe( true );
	} );

	it( 'estimates a suggestion from the text on screen', () => {
		// 100 + ceil(20 / 4) + ceil(22 / 4) = 111 tokens at 42 nanodollars.
		expect( estimateNanos( DRAFT, CONFIG ) ).toBe( 111 * 42 );
		// The featured image adds its tokens only when images are sent.
		const image = { ...DRAFT, featuredMedia: 5 };
		expect( estimateNanos( image, CONFIG ) ).toBe( 111 * 42 );
		expect( estimateNanos( image, { ...CONFIG, images: true } ) ).toBe(
			( 111 + 280 ) * 42
		);
		// The text counts up to the Source's length only.
		const long = { ...DRAFT, content: 'x'.repeat( 10000 ) };
		expect( estimateNanos( long, CONFIG ) ).toBe( ( 100 + 5 + 500 ) * 42 );
		expect(
			estimateNanos( DRAFT, {
				...CONFIG,
				estimate: { ...CONFIG.estimate, nanosPerToken: 0 },
			} )
		).toBeNull();
	} );

	it( 'ignores markup and spaces in the signature', () => {
		expect( signature( DRAFT ) ).toBe(
			signature( {
				...DRAFT,
				content: '<p>Jupiter  and its moons.</p>',
			} )
		);
		expect( signature( DRAFT ) ).not.toBe(
			signature( { ...DRAFT, title: 'Another title' } )
		);
	} );

	it( 'leaves the panel off when its settings are missing or damaged', () => {
		expect( readConfig( undefined ).status ).toBe( 'off' );
		expect( readConfig( { status: 'surprise' } ).status ).toBe( 'off' );
		expect( readConfig( CONFIG ) ).toEqual( CONFIG );
	} );
} );

describe( 'SuggestPanel', () => {
	it( 'shows the estimated cost before any request', () => {
		setup();
		expect(
			screen.getByText( /About \$0\.0000\d per suggestion\./ )
		).toBeVisible();
		expect(
			screen.getByRole( 'button', { name: 'Suggest terms' } )
		).toBeEnabled();
	} );

	it( 'says who bills the requests with the WordPress AI connector', () => {
		setup( { config: { ...CONFIG, billedBy: 'OpenAI' } } );
		expect(
			screen.getByText(
				'Each suggestion is one request, billed by OpenAI.'
			)
		).toBeVisible();
	} );

	it( 'needs a title or some text', () => {
		setup( { draft: { ...DRAFT, title: '', content: '' } } );
		expect(
			screen.getByRole( 'button', { name: 'Suggest terms' } )
		).toBeDisabled();
		expect(
			screen.getByText( 'Write a title or a few sentences first.' )
		).toBeVisible();
	} );

	it( 'lists the terms with their probability and announces them', async () => {
		const user = userEvent.setup();
		const { request } = setup();

		await user.click(
			screen.getByRole( 'button', { name: 'Suggest terms' } )
		);

		expect( request ).toHaveBeenCalledTimes( 1 );
		expect( await screen.findByRole( 'status' ) ).toHaveTextContent(
			'2 terms suggested.'
		);
		const items = screen.getAllByRole( 'listitem' );
		expect( items ).toHaveLength( 2 );
		expect( items[ 0 ] ).toHaveTextContent( 'Science › Astronomy' );
		expect( items[ 0 ] ).toHaveTextContent( '72%' );
		expect( items[ 0 ] ).toHaveTextContent( 'Best match' );
		expect( items[ 1 ] ).not.toHaveTextContent( 'Best match' );
		expect(
			screen.getByText( 'Cost: $0.00001, typesafe/jev-1.14-20261014.' )
		).toBeVisible();
	} );

	it( 'adds and removes a term in the editor, keeping the focus', async () => {
		const user = userEvent.setup();
		const { onToggle, checked, rerender, props } = setup();
		await user.click(
			screen.getByRole( 'button', { name: 'Suggest terms' } )
		);

		const add = await screen.findByRole( 'button', {
			name: 'Add “Science › Astronomy” (Category)',
		} );
		await user.click( add );
		expect( onToggle ).toHaveBeenCalledWith( ASTRONOMY, true );

		checked.add( ASTRONOMY.term_id );
		rerender( <SuggestPanel { ...props } /> );
		const remove = screen.getByRole( 'button', {
			name: 'Remove “Science › Astronomy” (Category)',
		} );
		expect( remove ).toBe( add );
		expect( remove ).toHaveFocus();
		await user.click( remove );
		expect( onToggle ).toHaveBeenLastCalledWith( ASTRONOMY, false );
	} );

	it( 'says when no term fits', async () => {
		const user = userEvent.setup();
		setup( {
			request: vi.fn().mockResolvedValue( {
				...RESPONSE,
				suggestions: [],
				none: true,
			} ),
		} );
		await user.click(
			screen.getByRole( 'button', { name: 'Suggest terms' } )
		);
		expect( await screen.findByRole( 'status' ) ).toHaveTextContent(
			'No term fits this content well yet.'
		);
		expect(
			screen.getByText(
				'The model found that none of the terms fits well.'
			)
		).toBeVisible();
	} );

	it( 'marks the suggestions as outdated once the text changes', async () => {
		const user = userEvent.setup();
		const { rerender, props } = setup();
		await user.click(
			screen.getByRole( 'button', { name: 'Suggest terms' } )
		);
		await screen.findAllByRole( 'listitem' );

		rerender(
			<SuggestPanel
				{ ...props }
				draft={ { ...DRAFT, title: 'A night of cooking' } }
			/>
		);
		expect(
			screen.getByText( 'The text changed since these suggestions.' )
		).toBeVisible();
		expect(
			screen.getByRole( 'button', { name: 'Suggest again' } )
		).toBeEnabled();
	} );

	it( 'notes an answer reused for the same content', async () => {
		const user = userEvent.setup();
		setup( {
			request: vi.fn().mockResolvedValue( {
				...RESPONSE,
				cached: true,
				cost_nanos: 0,
			} ),
		} );
		await user.click(
			screen.getByRole( 'button', { name: 'Suggest terms' } )
		);
		expect(
			await screen.findByText(
				'Same content as a moment ago: no new request.'
			)
		).toBeVisible();
	} );

	it( 'explains why it cannot suggest without a key, with a link for managers', () => {
		const { unmount } = setup( {
			config: { ...CONFIG, status: 'no_key' },
		} );
		expect( screen.getByRole( 'alert' ) ).toHaveTextContent(
			'SortCapy needs an API key to suggest terms.'
		);
		expect(
			screen.getByRole( 'link', { name: 'Open SortCapy settings' } )
		).toHaveAttribute( 'href', CONFIG.settingsUrl );
		expect(
			screen.getByRole( 'button', { name: 'Suggest terms' } )
		).toBeDisabled();
		unmount();

		setup( { config: { ...CONFIG, status: 'no_key', settingsUrl: '' } } );
		expect( screen.getByRole( 'alert' ) ).toHaveTextContent(
			'ask an administrator'
		);
		expect( screen.queryByRole( 'link' ) ).toBeNull();
	} );

	it( 'stays disabled while the breaker is open, then lets the author ask again', () => {
		vi.useFakeTimers();
		try {
			let now = 1_000_000_000_000;
			setup( {
				config: {
					...CONFIG,
					status: 'paused',
					pausedUntil: now / 1000 + 60,
				},
				now: () => now,
			} );
			expect( screen.getByRole( 'alert' ) ).toHaveTextContent(
				/paused its requests until/
			);
			expect(
				screen.getByRole( 'button', { name: 'Suggest terms' } )
			).toBeDisabled();

			now += 61_000;
			act( () => {
				vi.advanceTimersByTime( 15_000 );
			} );
			expect( screen.queryByRole( 'alert' ) ).toBeNull();
			expect(
				screen.getByRole( 'button', { name: 'Suggest terms' } )
			).toBeEnabled();
		} finally {
			vi.useRealTimers();
		}
	} );

	it( 'shows a refused key returned by a request and stops asking', async () => {
		const user = userEvent.setup();
		setup( {
			request: vi.fn().mockRejectedValue( {
				code: 'sortcapy_key_refused',
				message: 'The provider refused the API key.',
				data: { status: 503, until: 2_000_000_000 },
			} ),
		} );
		await user.click(
			screen.getByRole( 'button', { name: 'Suggest terms' } )
		);
		await waitFor( () =>
			expect(
				screen.getByRole( 'button', { name: 'Suggest terms' } )
			).toBeDisabled()
		);
		const alerts = screen.getAllByRole( 'alert' );
		expect( alerts[ 0 ] ).toHaveTextContent( /refused the API key/ );
		expect( alerts[ 1 ] ).toHaveTextContent(
			'The provider refused the API key.'
		);
	} );

	it( 'shows a limit reached without blocking the next try', async () => {
		const user = userEvent.setup();
		setup( {
			request: vi.fn().mockRejectedValue( {
				code: 'sortcapy_rate_limited',
				message:
					'You asked for many suggestions in a short time. Try again in 4 mins.',
				data: { status: 429, retry_after: 240 },
			} ),
		} );
		await user.click(
			screen.getByRole( 'button', { name: 'Suggest terms' } )
		);
		expect( await screen.findByRole( 'alert' ) ).toHaveTextContent(
			/Try again in 4 mins/
		);
		expect(
			screen.getByRole( 'button', { name: 'Suggest terms' } )
		).toBeEnabled();
	} );

	it( 'notes when the featured image goes with it', async () => {
		const user = userEvent.setup();
		setup( {
			config: { ...CONFIG, images: true },
			draft: { ...DRAFT, featuredMedia: 5 },
			request: vi
				.fn()
				.mockResolvedValue( { ...RESPONSE, images_sent: 1 } ),
		} );
		expect(
			screen.getByText( /The featured image goes with it\./ )
		).toBeVisible();
		await user.click(
			screen.getByRole( 'button', { name: 'Suggest terms' } )
		);
		expect(
			await screen.findByText( /Read with the featured image\./ )
		).toBeVisible();
	} );
} );
