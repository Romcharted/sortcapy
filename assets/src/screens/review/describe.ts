/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { DecisionItem, ReviewCategory, ReviewSource } from '@/api/review';

/**
 * Short name of an item, for the labels of its buttons.
 *
 * @param item Decision.
 */
export function itemName( item: DecisionItem ): string {
	return item.object?.title || `#${ item.object_id }`;
}

/**
 * Where the item comes from: integration, post or form, author.
 *
 * @param item Decision.
 */
export function itemOrigin( item: DecisionItem ): string {
	const parts = item.object
		? [ item.source_label, item.object.author, item.object.title ]
		: [ item.source_label, `#${ item.object_id }` ];
	return Array.from(
		new Set( parts.filter( ( part ) => part && ! isMasked( part ) ) )
	).join( ' · ' );
}

/**
 * Whether a text only says that a personal detail was removed, like
 * "[provided]" for the sender of a form.
 *
 * @param text Text of the preview.
 */
export function isMasked( text: string ): boolean {
	return /^\[[^\]]*\]$/.test( text );
}

/**
 * Text of the item, or why it cannot be shown.
 *
 * @param item Decision.
 */
export function itemText( item: DecisionItem ): {
	text: string;
	missing: boolean;
} {
	if ( item.object ) {
		return {
			text: item.object.excerpt || item.object.title,
			missing: false,
		};
	}
	return {
		text: item.can_review
			? __( 'This item no longer exists.', 'sortcapy' )
			: __( 'You are not allowed to see this item.', 'sortcapy' ),
		missing: true,
	};
}

/**
 * Whether a person still has to look at the item.
 *
 * @param item Decision.
 */
export function isWaiting( item: DecisionItem ): boolean {
	return (
		! item.reviewed_at &&
		( item.status === 'pending_review' ||
			item.status === 'error' ||
			item.applied_action === 'review' )
	);
}

/**
 * Whether the item was blocked as spam without anyone looking at it.
 *
 * @param item Decision.
 */
export function isBlocked( item: DecisionItem ): boolean {
	return (
		! item.reviewed_at &&
		item.status === 'auto' &&
		item.applied_action === 'spam'
	);
}

/**
 * What happened to an item, in a few words.
 *
 * @param item Decision.
 */
export function outcomeText( item: DecisionItem ): string {
	if ( item.reviewed_at ) {
		if ( item.reviewer?.you ) {
			return __( 'Checked by you', 'sortcapy' );
		}
		return item.reviewer?.name
			? sprintf(
					/* translators: %s: name of a user. */
					__( 'Checked by %s', 'sortcapy' ),
					item.reviewer.name
				)
			: __( 'Checked by a person', 'sortcapy' );
	}
	if ( isWaiting( item ) ) {
		return __( 'Waiting for a check', 'sortcapy' );
	}
	return item.action_label || __( 'Sorted, nothing to do', 'sortcapy' );
}

/**
 * Category of the item now: the one a person chose, else the model's.
 *
 * @param item Decision.
 */
export function finalCategory( item: DecisionItem ): string {
	return (
		( item.answer
			? item.answer_name || item.answer
			: item.label_name || item.label ) ?? '—'
	);
}

/**
 * The categories a reviewer can choose for an item.
 *
 * @param sources Integrations.
 * @param id      Integration of the item.
 */
export function categoriesOf(
	sources: ReviewSource[],
	id: string
): ReviewCategory[] {
	return sources.find( ( source ) => source.id === id )?.categories ?? [];
}

/**
 * The categories that do not send an item to the spam.
 *
 * @param categories Categories.
 */
export function notSpam( categories: ReviewCategory[] ): ReviewCategory[] {
	return categories.filter( ( category ) => category.action !== 'spam' );
}
