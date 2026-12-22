import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import apiFetch from '@wordpress/api-fetch';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import { App } from '@/App';
import { withQuery, type DecisionItem, type ReviewQueue } from '@/api/review';
import { confidenceLevel } from '@/components/ConfidencePill';
import { resultNotice } from '@/screens/ReviewScreen';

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
		sources: [
			{
				id: 'comments',
				label: 'Comments',
				categories: [
					{
						id: 'ham',
						label: 'Legitimate',
						action: 'approve',
						action_label: 'Approve',
					},
					{
						id: 'spam',
						label: 'Spam',
						action: 'spam',
						action_label: 'Mark as spam',
					},
					{
						id: 'toxic',
						label: 'Aggressive',
						action: 'hold',
						action_label: 'Hold for moderation',
					},
				],
			},
		],
	};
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
			return Promise.resolve( {
				action: 'confirm',
				done: options.data?.ids.length ?? 0,
				failed: 0,
				results: [],
			} );
		}
		return Promise.resolve( queue( reviewed ? [] : first ) );
	} ) as typeof apiFetch );
}

describe( 'ReviewScreen', () => {
	beforeEach( () => {
		mockedApiFetch.mockReset();
	} );

	it( 'lists the items waiting for a human', async () => {
		serve( [
			item(),
			item( {
				id: 12,
				object_id: 43,
				status: 'error',
				label: null,
				label_name: null,
				confidence: null,
				object: {
					...item().object!,
					excerpt: 'Posted while the provider was down.',
				},
			} ),
		] );
		render( <App screen="review" /> );

		expect(
			screen.getByRole( 'heading', { level: 1, name: 'To review' } )
		).toBeInTheDocument();
		const table = await screen.findByRole( 'table', {
			name: 'Review queue',
		} );
		const row = within( table )
			.getByText( 'Is this a real offer? http://example.org' )
			.closest( 'tr' )!;
		expect( within( row ).getByText( 'Spam' ) ).toBeInTheDocument();
		expect( within( row ).getByText( '42%' ) ).toBeInTheDocument();
		expect(
			within( row ).getByText( 'Low confidence' )
		).toBeInTheDocument();
		expect(
			within( row ).getByRole( 'link', { name: /Edit/ } )
		).toHaveAttribute( 'href', item().object!.url );
		expect( within( table ).getByText( 'No answer' ) ).toBeInTheDocument();
		// A failed attempt has no label to confirm.
		expect(
			within( table ).getAllByRole( 'button', { name: /^Confirm/ } )
		).toHaveLength( 1 );
		expect( mockedApiFetch ).toHaveBeenCalledWith( {
			path: '/sortcapy/v1/review?page=1&per_page=20',
		} );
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
				return Promise.resolve( {
					action: 'confirm',
					done: 1,
					failed: 0,
					results: [],
				} );
			}
			const page = Number( /page=(\d+)/.exec( options.path )?.[ 1 ] );
			return Promise.resolve( {
				...queue( pages[ page - 1 ] ?? [] ),
				total: pages.flat().length,
				total_pages: pages.length,
			} );
		} ) as typeof apiFetch );
		render( <App screen="review" /> );
		await waitFor( () =>
			expect(
				screen.getAllByRole( 'button', { name: /^Confirm/ } )
			).toHaveLength( 20 )
		);

		await userEvent.click( screen.getByRole( 'button', { name: /Next/ } ) );
		await waitFor( () =>
			expect(
				screen.getAllByRole( 'button', { name: /^Confirm/ } )
			).toHaveLength( 1 )
		);
		await userEvent.click(
			screen.getByRole( 'button', { name: /^Confirm/ } )
		);

		await waitFor( () =>
			expect(
				screen.getAllByRole( 'button', { name: /^Confirm/ } )
			).toHaveLength( 20 )
		);
		expect(
			screen.queryByText( 'No item matches these filters.' )
		).not.toBeInTheDocument();
	} );

	it( 'lists the spam blocked with confidence on request', async () => {
		serve( [
			item( { id: 21, status: 'auto', label: 'spam', confidence: 0.97 } ),
		] );
		render( <App screen="review" /> );
		await screen.findByRole( 'table', { name: 'Review queue' } );

		await userEvent.click( screen.getByLabelText( 'Reason' ) );
		await userEvent.click(
			await screen.findByRole( 'option', { name: 'Blocked as spam' } )
		);

		await waitFor( () =>
			expect( mockedApiFetch ).toHaveBeenCalledWith( {
				path: '/sortcapy/v1/review?page=1&per_page=20&status=blocked',
			} )
		);
		const table = await screen.findByRole( 'table', {
			name: 'Review queue',
		} );
		expect(
			within( table ).getByText( 'Blocked as spam' )
		).toBeInTheDocument();
	} );

	it( 'says when a Source asked for a check, whatever the confidence', async () => {
		serve( [
			item( {
				id: 22,
				status: 'auto',
				label: 'suspicious',
				confidence: 0.94,
				applied_action: 'review',
			} ),
		] );
		render( <App screen="review" /> );
		const table = await screen.findByRole( 'table', {
			name: 'Review queue',
		} );

		expect(
			within( table ).getByText( 'Flagged for a check' )
		).toBeInTheDocument();
		expect(
			within( table ).queryByText( 'Blocked as spam' )
		).not.toBeInTheDocument();
	} );

	it( 'confirms one item and reloads the queue', async () => {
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
		expect(
			await screen.findByTestId( 'sortcapy-review-empty' )
		).toBeInTheDocument();
	} );

	it( 'moves the keyboard to the next item after a review', async () => {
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
				return Promise.resolve( {
					action: 'confirm',
					done: 1,
					failed: 0,
					results: [],
				} );
			}
			return Promise.resolve( queue( [ ...items ] ) );
		} ) as typeof apiFetch );
		render( <App screen="review" /> );

		const buttons = await screen.findAllByRole( 'button', {
			name: /^Confirm/,
		} );
		await userEvent.click( buttons[ 1 ]! );

		await waitFor( () =>
			expect(
				screen.getAllByRole( 'button', { name: /^Confirm/ } )
			).toHaveLength( 2 )
		);
		await waitFor( () =>
			expect(
				screen.getAllByRole( 'button', { name: /^Confirm/ } )[ 1 ]
			).toHaveFocus()
		);
	} );

	it( 'corrects one item from the dialog', async () => {
		serve( [ item() ] );
		render( <App screen="review" /> );

		await userEvent.click(
			await screen.findByRole( 'button', {
				name: 'Correct La vraie recette de la tarte Tatin',
			} )
		);
		const dialog = await screen.findByRole( 'dialog', {
			name: 'Correct the category',
		} );
		expect(
			dialog.closest( '#sortcapy-root' ) ??
				dialog.closest( '[data-slot="portal-container"]' )
		).not.toBeUndefined();
		expect(
			within( dialog ).getByText( '(chosen by the model)' )
		).toBeInTheDocument();

		await userEvent.click(
			within( dialog ).getByRole( 'radio', { name: /Legitimate/ } )
		);
		await userEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Apply' } )
		);

		expect( mockedApiFetch ).toHaveBeenCalledWith( {
			path: '/sortcapy/v1/review',
			method: 'POST',
			data: { action: 'correct', ids: [ 11 ], label: 'ham' },
		} );
		await waitFor( () =>
			expect(
				screen.queryByRole( 'dialog', { name: 'Correct the category' } )
			).toBeNull()
		);
	} );

	it( 'applies a bulk confirmation to the selected rows', async () => {
		serve( [ item(), item( { id: 12, object_id: 43 } ) ] );
		render( <App screen="review" /> );

		await userEvent.click(
			await screen.findByRole( 'checkbox', {
				name: 'Select all rows on this page',
			} )
		);
		const toolbar = screen.getByRole( 'toolbar', { name: 'Bulk actions' } );
		expect(
			within( toolbar ).getByText( '2 selected' )
		).toBeInTheDocument();

		await userEvent.click(
			within( toolbar ).getByRole( 'button', { name: 'Confirm' } )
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
			screen.getByRole( 'button', { name: 'Correct #42' } )
		).toBeDisabled();
	} );

	it( 'shows an empty state', async () => {
		serve( [] );
		render( <App screen="review" /> );

		expect(
			await screen.findByText( 'Nothing to review' )
		).toBeInTheDocument();

		// Spam blocked with confidence is not in the queue: one click away.
		await userEvent.click(
			screen.getByRole( 'button', {
				name: 'See the spam blocked with confidence',
			} )
		);
		await waitFor( () =>
			expect( mockedApiFetch ).toHaveBeenCalledWith( {
				path: '/sortcapy/v1/review?page=1&per_page=20&status=blocked',
			} )
		);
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

	it( 'builds query strings and confidence bands', () => {
		expect(
			withQuery( '/a', { page: 2, source: '', status: undefined } )
		).toBe( '/a?page=2' );
		expect( withQuery( '/a', {} ) ).toBe( '/a' );
		expect( confidenceLevel( 0.9 ) ).toBe( 'high' );
		expect( confidenceLevel( 0.6 ) ).toBe( 'medium' );
		expect( confidenceLevel( 0.59 ) ).toBe( 'low' );
	} );
} );
