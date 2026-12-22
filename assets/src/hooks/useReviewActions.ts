/**
 * External dependencies
 */
import { useCallback, useState } from 'react';

/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	review,
	type DecisionItem,
	type ReviewAction,
	type ReviewResult,
} from '@/api/review';
import { useToast } from '@/components/Toaster';
import { errorMessage } from '@/lib/errors';

export interface Notice {
	kind: 'success' | 'error';
	text: string;
	detail?: string;
}

/**
 * Readable result of a review action.
 *
 * @param action Action applied.
 * @param result Server answer.
 */
export function resultNotice(
	action: ReviewAction,
	result: ReviewResult
): Notice {
	const failure = result.results.find( ( entry ) => ! entry.ok );
	if ( result.done === 0 ) {
		return {
			kind: 'error',
			text: __( 'Nothing was changed.', 'sortcapy' ),
			detail: failure?.message ?? undefined,
		};
	}
	let text: string;
	if ( action === 'confirm' ) {
		text = sprintf(
			/* translators: %d: number of items. */
			_n(
				'%d label confirmed.',
				'%d labels confirmed.',
				result.done,
				'sortcapy'
			),
			result.done
		);
	} else if ( action === 'correct' ) {
		text = sprintf(
			/* translators: %d: number of items. */
			_n(
				'%d label corrected.',
				'%d labels corrected.',
				result.done,
				'sortcapy'
			),
			result.done
		);
	} else {
		text = sprintf(
			/* translators: %d: number of items. */
			_n(
				'%d item queued to be checked again.',
				'%d items queued to be checked again.',
				result.done,
				'sortcapy'
			),
			result.done
		);
	}
	return {
		kind: 'success',
		text,
		detail:
			result.failed > 0
				? sprintf(
						/* translators: 1: number of items, 2: reason. */
						_n(
							'%1$d item could not be reviewed: %2$s',
							'%1$d items could not be reviewed: %2$s',
							result.failed,
							'sortcapy'
						),
						result.failed,
						failure?.message ?? ''
					)
				: undefined,
	};
}

/** Confirms, corrects or checks items again. */
export type RunReview = (
	action: ReviewAction,
	items: DecisionItem[],
	label?: string
) => Promise< void >;

/**
 * The review actions of a tab. A success shows a short message and calls
 * `onDone` with the items that left the list; a failure stays on the page.
 *
 * @param onDone Called with the identifiers of the reviewed items.
 */
export function useReviewActions(
	onDone: ( action: ReviewAction, ids: number[] ) => void
): { busy: boolean; failure: Notice | null; run: RunReview } {
	const [ busy, setBusy ] = useState( false );
	const [ failure, setFailure ] = useState< Notice | null >( null );
	const toast = useToast();

	const run = useCallback< RunReview >(
		async ( action, items, label ) => {
			const ids = items.map( ( item ) => item.id );
			setBusy( true );
			setFailure( null );
			try {
				const result = await review( action, ids, label );
				const outcome = resultNotice( action, result );
				if ( outcome.kind === 'error' ) {
					setFailure( outcome );
					onDone( action, [] );
					return;
				}
				toast( { title: outcome.text, detail: outcome.detail } );
				const refused = result.results
					.filter( ( entry ) => ! entry.ok )
					.map( ( entry ) => entry.id );
				onDone(
					action,
					ids.filter( ( id ) => ! refused.includes( id ) )
				);
			} catch ( error ) {
				setFailure( {
					kind: 'error',
					text: errorMessage(
						error,
						__( 'The review could not be saved.', 'sortcapy' )
					),
				} );
			} finally {
				setBusy( false );
			}
		},
		[ onDone, toast ]
	);

	return { busy, failure, run };
}
