import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import apiFetch from '@wordpress/api-fetch';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import { App } from '@/App';
import { withQuery, type DecisionItem, type ReviewQueue } from '@/api/review';
import { resultNotice } from '@/hooks/useReviewActions';

vi.mock( '@wordpress/api-fetch', () => ( { default: vi.fn() } ) );

const mockedApiFetch = vi.mocked( apiFetch );

function item( overrides: Partial< DecisionItem > = {} ): DecisionItem {
	return {
		id: 11,
		source: 'comments',
		source_label: 'Comments',
		object_type: 'comment',
		object_id: 42,
		context: 'realtime',
		label: 'spam',
		label_name: 'Spam',
		confidence: 0.42,
		status: 'pending_review',
		error_code: null,
		applied_action: 'hold',
		provider: 'openrouter',
		model: 'typesafe/jev-1.14-20261014',
		prompt_version: 'abc123def456',
		latency_ms: 210,
		cost_nanos: 12180,
		created_at: '2026-11-05T10:00:00+00:00',
		reviewed_at: null,
		reviewed_by: null,
		can_review: true,
		object: {
			title: 'La vraie recette de la tarte Tatin',
			excerpt: 'Is this a real offer? http://example.org',
			author: 'Visitor',
			url: 'http://localhost/wp-admin/comment.php?action=editcomment&c=42',
			state: 'Pending',
		},
		...overrides,
	};
}

function queue( items: DecisionItem[] ): ReviewQueue {
	return {
		items,
		total: items.length,
		total_pages: 1,
		waiting: items.length,
		sources: [
			{
				id: 'comments',
				label: 'Comments',
				review_floor: 0.6,
				categories: [
					{
						id: 'ham',
						label: 'Legitimate',
						action: 'approve',
						action_label: 'Approve',
						description: 'Real comments.',
						auto_threshold: 0.85,
					},
					{
						id: 'spam',
						label: 'Spam',
						action: 'spam',
						action_label: 'Mark as spam',
						description: 'Advertising.',
						auto_threshold: 0.85,
					},
					{
						id: 'toxic',
						label: 'Aggressive',
						action: 'hold',
						action_label: 'Hold for moderation',
						description: 'Insults.',
						auto_threshold: 0.85,
					},
				],
			},
		],
	};
}

/**
 * Answer of the server when everything was accepted.
 *
 * @param count Number of items.
 */
function done( count: number ) {
	return { action: 'confirm', done: count, failed: 0, results: [] };
}

/** The items of the list on screen. */
async function rows(): Promise< HTMLElement[] > {
	const list = await screen.findByRole( 'list', {
		name: 'Items to review',
	} );
	return within( list ).getAllByRole( 'listitem' );
}

/**
 * Serves the queue, then an empty one after a review.
 *
 * @param first Items before the review.
 */
function serve( first: DecisionItem[] ) {
	let reviewed = false;
	mockedApiFetch.mockImplementation( ( ( options: {
		path: string;
		method?: string;
		data?: { ids: number[] };
	} ) => {
		if ( options.method === 'POST' ) {
			reviewed = true;
			return Promise.resolve( done( options.data?.ids.length ?? 0 ) );
		}
		return Promise.resolve( queue( reviewed ? [] : first ) );
	} ) as typeof apiFetch );
}

describe( 'ReviewScreen', () => {
	beforeEach( () => {
		mockedApiFetch.mockReset();
		window.history.replaceState( null, '', window.location.pathname );
	} );

	it( 'lists the items waiting for a human with what the model proposes', async () => {
		serve( [
			item(),
			item( {
				id: 12,
				object_id: 43,
				status: 'error',
				label: null,
				label_name: null,
				confidence: null,
			} ),
			item( {
				id: 13,
				object_id: 44,
				status: 'auto',
				confidence: 0.94,
				applied_action: 'review',
			} ),
		] );
		render( <App screen="review" /> );

		expect(
			screen.getByRole( 'heading', { level: 1, name: 'To review' } )
		).toBeInTheDocument();
		const [ first, second, third ] = await rows();
		expect( first ).toHaveTextContent(
			'Is this a real offer? http://example.org'
		);
		expect( first ).toHaveTextContent( 'Suggestion: Spam, 42% sure' );
		// A failed attempt has no suggestion to accept.
		expect( second ).toHaveTextContent( 'No answer: choose the category' );
		expect(
			within( second! ).queryByRole( 'button', { name: /^Confirm/ } )
		).not.toBeInTheDocument();
		// The integration asked for a check, whatever the confidence.
		expect( third ).toHaveTextContent( 'Flagged for a check' );
		expect( mockedApiFetch ).toHaveBeenCalledWith( {
			path: '/sortcapy/v1/review?page=1&per_page=20&order=asc',
		} );
		expect( screen.getByTestId( 'sortcapy-waiting' ) ).toHaveTextContent(
			'3'
		);
	} );

	it( 'goes back a page once the last page is reviewed', async () => {
		const pages = [
			Array.from( { length: 20 }, ( _, index ) =>
				item( { id: 100 + index, object_id: 100 + index } )
			),
			[ item( { id: 200, object_id: 200 } ) ],
		];
		mockedApiFetch.mockImplementation( ( ( options: {
			path: string;
			method?: string;
		} ) => {
			if ( options.method === 'POST' ) {
				pages.pop();
				return Promise.resolve( done( 1 ) );
			}
			const page = Number( /page=(\d+)/.exec( options.path )?.[ 1 ] );
			return Promise.resolve( {
				...queue( pages[ page - 1 ] ?? [] ),
				total: pages.flat().length,
				total_pages: pages.length,
			} );
		} ) as typeof apiFetch );
		render( <App screen="review" /> );
		expect( await rows() ).toHaveLength( 20 );

		await userEvent.click( screen.getByRole( 'button', { name: 'Next' } ) );
		await waitFor( async () => expect( await rows() ).toHaveLength( 1 ) );
		await userEvent.click(
			screen.getByRole( 'button', { name: /^Confirm/ } )
		);

		await waitFor( async () => expect( await rows() ).toHaveLength( 20 ) );
		expect(
			screen.queryByText( 'No item matches these filters.' )
		).not.toBeInTheDocument();
	} );

	it( 'accepts a suggestion: the item leaves and the queue reloads', async () => {
		serve( [ item() ] );
		render( <App screen="review" /> );

		await userEvent.click(
			await screen.findByRole( 'button', {
				name: 'Confirm “Spam” for La vraie recette de la tarte Tatin',
			} )
		);

		expect( mockedApiFetch ).toHaveBeenCalledWith( {
			path: '/sortcapy/v1/review',
			method: 'POST',
			data: { action: 'confirm', ids: [ 11 ] },
		} );
		expect(
			await screen.findByText( '1 label confirmed.' )
		).toBeInTheDocument();
		const empty = await screen.findByTestId( 'sortcapy-review-empty' );
		await waitFor( () => expect( empty.parentElement ).toHaveFocus() );
	} );

	it( 'is used with the keyboard: J, K and Enter', async () => {
		const items = [
			item(),
			item( { id: 12, object_id: 43 } ),
			item( { id: 13, object_id: 44 } ),
		];
		mockedApiFetch.mockImplementation( ( ( options: {
			method?: string;
			data?: { ids: number[] };
		} ) => {
			if ( options.method === 'POST' ) {
				const id = options.data?.ids[ 0 ];
				items.splice(
					items.findIndex( ( entry ) => entry.id === id ),
					1
				);
				return Promise.resolve( done( 1 ) );
			}
			return Promise.resolve( queue( [ ...items ] ) );
		} ) as typeof apiFetch );
		render( <App screen="review" /> );
		await rows();

		await userEvent.keyboard( 'jj' );
		expect( ( await rows() )[ 1 ] ).toHaveFocus();
		await userEvent.keyboard( 'k' );
		expect( ( await rows() )[ 0 ] ).toHaveFocus();
		await userEvent.keyboard( 'j{Enter}' );

		expect( mockedApiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( {
				data: { action: 'confirm', ids: [ 12 ] },
			} )
		);
		await waitFor( async () => {
			const left = await rows();
			expect( left ).toHaveLength( 2 );
			expect( left[ 1 ] ).toHaveAttribute( 'data-review-item', '13' );
			expect( left[ 1 ] ).toHaveFocus();
		} );
	} );

	it( 'leaves J and K to the menus and the fields', async () => {
		serve( [ item(), item( { id: 12, object_id: 43 } ) ] );
		render( <App screen="review" /> );
		const [ first ] = await rows();
		await userEvent.click(
			within( first! ).getByRole( 'button', { name: /^Other category/ } )
		);
		await screen.findByRole( 'menu' );
		await userEvent.keyboard( 'j' );
		expect( screen.getByRole( 'menu' ) ).toBeInTheDocument();
		expect( first ).not.toHaveFocus();
	} );

	it( 'corrects one item from the menu, which says what happens', async () => {
		serve( [ item() ] );
		render( <App screen="review" /> );

		await userEvent.click(
			await screen.findByRole( 'button', {
				name: 'Other category for La vraie recette de la tarte Tatin',
			} )
		);
		const choices = await screen.findAllByRole( 'menuitem' );
		expect( choices.map( ( choice ) => choice.textContent ) ).toEqual( [
			'LegitimateApprove',
			'AggressiveHold for moderation',
		] );
		await userEvent.click( choices[ 0 ]! );

		expect( mockedApiFetch ).toHaveBeenCalledWith( {
			path: '/sortcapy/v1/review',
			method: 'POST',
			data: { action: 'correct', ids: [ 11 ], label: 'ham' },
		} );
	} );

	it( 'accepts the suggestions of the selected items', async () => {
		serve( [
			item(),
			item( { id: 12, object_id: 43, source: 'cf7' } ),
			item( { id: 13, object_id: 44, label: null, confidence: null } ),
		] );
		render( <App screen="review" /> );

		await userEvent.click(
			await screen.findByRole( 'checkbox', {
				name: 'Select all the items of this page',
			} )
		);
		const toolbar = screen.getByRole( 'toolbar', { name: 'Bulk actions' } );
		expect(
			within( toolbar ).getByText( '3 selected' )
		).toBeInTheDocument();
		// Two integrations: no category fits both.
		expect(
			within( toolbar ).getByRole( 'button', {
				name: 'Change the category',
			} )
		).toBeDisabled();

		await userEvent.click(
			within( toolbar ).getByRole( 'button', {
				name: 'Accept the suggestions',
			} )
		);

		expect( mockedApiFetch ).toHaveBeenCalledWith( {
			path: '/sortcapy/v1/review',
			method: 'POST',
			data: { action: 'confirm', ids: [ 11, 12 ] },
		} );
		expect(
			await screen.findByText( '2 labels confirmed.' )
		).toBeInTheDocument();
	} );

	it( 'hides the preview of an item the user cannot edit', async () => {
		serve( [ item( { can_review: false, object: null } ) ] );
		render( <App screen="review" /> );

		expect(
			await screen.findByText( 'You are not allowed to see this item.' )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'Other category for #42' } )
		).toBeDisabled();
	} );

	it( 'leads from the empty queue to the blocked spam', async () => {
		serve( [] );
		render( <App screen="review" /> );
		expect(
			await screen.findByText( 'Nothing to review' )
		).toBeInTheDocument();

		serve( [
			item( {
				id: 21,
				status: 'auto',
				confidence: 0.97,
				applied_action: 'spam',
			} ),
		] );
		await userEvent.click(
			screen.getByRole( 'button', { name: 'See the blocked spam' } )
		);
		await waitFor( () =>
			expect( mockedApiFetch ).toHaveBeenCalledWith( {
				path: '/sortcapy/v1/review?page=1&per_page=20&status=blocked&order=desc',
			} )
		);
		expect( window.location.search ).toContain( 'tab=blocked' );

		// Bringing it back asks for its category, among those that are not spam.
		await userEvent.click(
			await screen.findByRole( 'button', { name: /^Not spam/ } )
		);
		expect( await screen.findAllByRole( 'menuitem' ) ).toHaveLength( 2 );
	} );

	it( 'says why an item was blocked, from the history', async () => {
		window.history.replaceState(
			null,
			'',
			'?tab=history&result=automatic'
		);
		serve( [
			item( {
				id: 31,
				status: 'auto',
				confidence: 0.99,
				applied_action: 'spam',
				action_label: 'Mark as spam',
			} ),
		] );
		render( <App screen="review" /> );

		const table = await screen.findByRole( 'table', { name: 'History' } );
		expect( mockedApiFetch ).toHaveBeenCalledWith( {
			path: '/sortcapy/v1/review?view=history&page=1&per_page=20&status=automatic',
		} );
		expect( within( table ).getByText( 'Mark as spam' ) ).toBeVisible();
		await userEvent.click(
			within( table ).getByRole( 'button', { name: /real offer/ } )
		);

		const panel = await screen.findByRole( 'dialog' );
		expect( panel ).toHaveTextContent(
			'SortCapy chose “Spam” and is 99% sure. From 85% on, it acts alone.'
		);
		expect( panel ).toHaveTextContent( '“Spam” means: Advertising.' );
		expect(
			within( panel ).getByRole( 'img', {
				name: 'Confidence: 99%. To review below 60%, alone from 85%.',
			} )
		).toBeInTheDocument();
	} );

	it( 'shows who corrected an item, and what the model had chosen', async () => {
		window.history.replaceState( null, '', '?tab=history' );
		serve( [
			item( {
				reviewed_at: '2026-11-05T11:00:00+00:00',
				reviewed_by: 1,
				reviewer: { name: 'admin', you: false },
				answer: 'ham',
				answer_name: 'Legitimate',
			} ),
		] );
		render( <App screen="review" /> );

		const table = await screen.findByRole( 'table', { name: 'History' } );
		expect( within( table ).getByText( 'Legitimate' ) ).toBeVisible();
		expect( within( table ).getByText( 'instead of Spam' ) ).toBeVisible();
		expect( within( table ).getByText( 'Checked by admin' ) ).toBeVisible();
	} );

	it( 'shows an error with a way to try again, never next to a list', async () => {
		mockedApiFetch.mockRejectedValueOnce( { message: 'Server asleep.' } );
		render( <App screen="review" /> );
		const error = await screen.findByTestId( 'sortcapy-load-error' );
		expect( error ).toHaveTextContent( 'Server asleep.' );
		expect(
			screen.queryByRole( 'list', { name: 'Items to review' } )
		).not.toBeInTheDocument();

		serve( [ item() ] );
		await userEvent.click(
			within( error ).getByRole( 'button', { name: 'Try again' } )
		);
		expect( await rows() ).toHaveLength( 1 );
	} );

	it( 'describes partial failures', () => {
		expect(
			resultNotice( 'correct', {
				action: 'correct',
				done: 1,
				failed: 1,
				results: [
					{
						id: 1,
						ok: true,
						code: null,
						message: null,
						applied: 'approve',
					},
					{
						id: 2,
						ok: false,
						code: 'sortcapy_decision_outdated',
						message: 'Reload the page.',
						applied: null,
					},
				],
			} )
		).toEqual( {
			kind: 'success',
			text: '1 label corrected.',
			detail: '1 item could not be reviewed: Reload the page.',
		} );
		expect(
			resultNotice( 'confirm', {
				action: 'confirm',
				done: 0,
				failed: 1,
				results: [
					{
						id: 1,
						ok: false,
						code: 'x',
						message: 'No.',
						applied: null,
					},
				],
			} ).kind
		).toBe( 'error' );
	} );

	it( 'builds query strings', () => {
		expect(
			withQuery( '/a', { page: 2, source: '', status: undefined } )
		).toBe( '/a?page=2' );
		expect( withQuery( '/a', {} ) ).toBe( '/a' );
	} );
} );
