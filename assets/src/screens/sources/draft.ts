/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type {
	Category,
	Flag,
	FlagExample,
	SourceInfo,
	SourceUpdate,
	SourceValues,
} from '@/api/sources';
import { formatNumber } from '@/lib/format';
import { tabOf } from './fieldTabs';
import { toPercent, type Thresholds } from './levels';
import { mayBeEmpty, type Options } from './SourceFields';
import { slugify } from './slugify';

/** Limits of src/Sources/SourceSettings.php and Flag.php. */
export const MIN_CATEGORIES = 2;
export const MAX_CATEGORIES = 20;
export const MIN_FLAG_THRESHOLD = 50;
export const MAX_FLAG_THRESHOLD = 99;

/** Threshold of a new label, in percent. */
export const DEFAULT_FLAG_THRESHOLD = 85;

/** A category being edited; `isNew` ones may still change their identifier. */
export type DraftCategory = Category & { key: string; isNew: boolean };

/** A label being edited. */
export type DraftFlag = Omit< Flag, 'threshold' > & {
	key: string;
	isNew: boolean;
	/** Threshold in percent, as typed. */
	threshold: string;
};

/** The settings of an integration while they are edited. */
export interface Draft extends Thresholds {
	/** Category identifier => own automatic threshold in %, '' for none. */
	own: Record< string, string >;
	categories: DraftCategory[];
	options: Options;
	flags: DraftFlag[];
}

export type Tab = 'categories' | 'sensitivity' | 'labels' | 'advanced';

export function draftFrom( values: SourceValues ): Draft {
	return {
		auto: toPercent( values.auto_threshold ),
		floor: toPercent( values.review_floor ),
		own: Object.fromEntries(
			Object.entries( values.category_thresholds ?? {} ).map(
				( [ id, threshold ] ) => [
					id,
					String( toPercent( threshold ) ),
				]
			)
		),
		categories: values.categories.map( ( category ) => ( {
			...category,
			key: category.id,
			isNew: false,
		} ) ),
		options: { ...values.options },
		flags: ( values.flags ?? [] ).map( ( flag ) => ( {
			...flag,
			key: flag.id,
			isNew: false,
			threshold: String( toPercent( flag.threshold ) ),
		} ) ),
	};
}

/**
 * A category to fill in. It holds when the integration can (the cautious
 * choice), else it takes the first action (forms: deliver).
 *
 * @param categories Categories already there (for a unique key).
 * @param outcomes   Actions a category can take.
 */
export function newCategory(
	categories: DraftCategory[],
	outcomes: SourceInfo[ 'outcomes' ]
): DraftCategory {
	return {
		key: `new-${ Date.now() }-${ categories.length }`,
		isNew: true,
		id: '',
		label: '',
		description: '',
		action: outcomes.some( ( outcome ) => outcome.id === 'hold' )
			? 'hold'
			: ( outcomes[ 0 ]?.id ?? 'hold' ),
		options: {},
	};
}

/**
 * A new label, from scratch or from an example: a private note when the
 * integration offers one (orders), otherwise no action. The label still shows
 * where categories do (the subject of a form's e-mail).
 *
 * @param flags   Labels already there (for a unique key).
 * @param example Example to start from.
 * @param actions Actions the integration offers.
 */
export function newFlag(
	flags: DraftFlag[],
	example?: FlagExample,
	actions: Array< { id: string } > = []
): DraftFlag {
	return {
		key: `new-${ Date.now() }-${ flags.length }`,
		isNew: true,
		id: example ? slugify( example.label ) : '',
		label: example?.label ?? '',
		description: example?.description ?? '',
		threshold: String( DEFAULT_FLAG_THRESHOLD ),
		actions: actions.some( ( action ) => action.id === 'note' )
			? [ 'note' ]
			: [],
		options: {},
	};
}

/**
 * The categories that can have a threshold of their own: those being edited,
 * or the terms the integration reads from WordPress.
 *
 * @param source Integration.
 * @param draft  Draft.
 */
export function thresholdCategories(
	source: SourceInfo,
	draft: Draft
): Category[] {
	return (
		source.categories_editable
			? draft.categories
			: source.settings.categories
	).filter( ( category ) => category.id !== '' );
}

const same = ( a: unknown, b: unknown ) =>
	JSON.stringify( a ) === JSON.stringify( b );

function changedItems< T extends { key: string } >(
	before: T[],
	after: T[]
): number {
	const previous = new Map( before.map( ( item ) => [ item.key, item ] ) );
	const kept = after.filter( ( item ) => previous.has( item.key ) );
	return (
		after.length -
		kept.length +
		( before.length - kept.length ) +
		kept.filter( ( item ) => ! same( item, previous.get( item.key ) ) )
			.length
	);
}

/**
 * How many settings changed: each category, label, option and threshold of a
 * category counts for one, and so does the sensitivity.
 *
 * @param before Saved settings.
 * @param after  Draft.
 */
export function countChanges( before: Draft, after: Draft ): number {
	const keys = ( a: object, b: object ) =>
		Array.from( new Set( [ ...Object.keys( a ), ...Object.keys( b ) ] ) );
	return (
		( before.auto !== after.auto || before.floor !== after.floor ? 1 : 0 ) +
		keys( before.own, after.own ).filter(
			( id ) => ( before.own[ id ] ?? '' ) !== ( after.own[ id ] ?? '' )
		).length +
		keys( before.options, after.options ).filter(
			( id ) => ! same( before.options[ id ], after.options[ id ] )
		).length +
		changedItems( before.categories, after.categories ) +
		changedItems( before.flags, after.flags )
	);
}

/**
 * What is wrong with a category or a label, null when nothing is.
 *
 * @param item             Category or label.
 * @param item.id
 * @param item.label
 * @param item.description
 * @param items            All of them.
 */
export function itemProblem(
	item: { id: string; label: string; description: string },
	items: Array< { id: string } >
): string | null {
	if ( item.label.trim() === '' ) {
		return __( 'Give it a name.', 'sortcapy' );
	}
	if ( item.id === '' ) {
		return __(
			'The name needs a letter from a to z or a digit.',
			'sortcapy'
		);
	}
	if ( items.filter( ( other ) => other.id === item.id ).length > 1 ) {
		return __( 'Another one already has this name.', 'sortcapy' );
	}
	if ( item.description.trim() === '' ) {
		return __( 'Write the sentence the model reads.', 'sortcapy' );
	}
	return null;
}

export function flagThresholdValid( threshold: string ): boolean {
	const value = Number( threshold );
	return (
		threshold !== '' &&
		value >= MIN_FLAG_THRESHOLD &&
		value <= MAX_FLAG_THRESHOLD
	);
}

/**
 * Whether the own threshold of a category can be saved: empty, or between
 * the review threshold and 100.
 *
 * @param value Percentage, as typed.
 * @param floor Review threshold, in percent.
 */
export function ownThresholdValid( value: string, floor: number ): boolean {
	return (
		value === '' || ( Number( value ) >= floor && Number( value ) <= 100 )
	);
}

/**
 * The first thing that prevents saving, and the tab where it is. The server
 * checks everything again.
 *
 * @param source Integration.
 * @param draft  Draft.
 */
export function firstProblem(
	source: SourceInfo,
	draft: Draft
): { tab: Tab; message: string } | null {
	if (
		source.categories_editable &&
		draft.categories.some( ( item ) =>
			itemProblem( item, draft.categories )
		)
	) {
		return {
			tab: 'categories',
			message: __( 'A category is not complete.', 'sortcapy' ),
		};
	}
	if (
		thresholdCategories( source, draft ).some(
			( { id } ) =>
				! ownThresholdValid( draft.own[ id ] ?? '', draft.floor )
		)
	) {
		return {
			tab: 'sensitivity',
			message: __(
				'The threshold of a category is out of range.',
				'sortcapy'
			),
		};
	}
	if (
		draft.flags.some(
			( flag ) =>
				itemProblem( flag, draft.flags ) ||
				! flagThresholdValid( flag.threshold )
		)
	) {
		return {
			tab: 'labels',
			message: __( 'A label is not complete.', 'sortcapy' ),
		};
	}
	const empty = source.fields.find( ( field ) => {
		const value = draft.options[ field.id ];
		return (
			field.type === 'multiselect' &&
			! mayBeEmpty( field ) &&
			field.choices.length > 0 &&
			Array.isArray( value ) &&
			value.length === 0
		);
	} );
	if ( empty ) {
		return {
			tab: tabOf( source, empty ),
			message: sprintf(
				/* translators: %s: name of a setting, e.g. Forms. */
				__( 'Choose at least one item under "%s".', 'sortcapy' ),
				empty.label
			),
		};
	}
	const range = source.fields.find( ( field ) => {
		const value = draft.options[ field.id ];
		return (
			field.type === 'number' &&
			( value === '' ||
				Number( value ) < ( field.min ?? -Infinity ) ||
				Number( value ) > ( field.max ?? Infinity ) )
		);
	} );
	if ( range ) {
		return {
			tab: tabOf( source, range ),
			message: sprintf(
				/* translators: 1: name of a setting, 2: smallest number, 3: largest number. */
				__( '"%1$s" goes from %2$s to %3$s.', 'sortcapy' ),
				range.label,
				formatNumber( range.min ?? 0 ),
				formatNumber( range.max ?? 0 )
			),
		};
	}
	return null;
}

/**
 * The value to send: a threshold saved with more digits than the screen shows
 * stays as it is until it is changed.
 *
 * @param percent Percentage on the screen.
 * @param saved   Saved threshold.
 */
function exact( percent: number, saved: number | undefined ): number {
	return saved !== undefined && toPercent( saved ) === percent
		? saved
		: percent / 100;
}

/**
 * The request that saves a draft.
 *
 * @param source Integration, with its saved settings.
 * @param draft  Draft.
 */
export function updateFrom( source: SourceInfo, draft: Draft ): SourceUpdate {
	const saved = source.settings;
	return {
		auto_threshold: exact( draft.auto, saved.auto_threshold ),
		review_floor: exact( draft.floor, saved.review_floor ),
		category_thresholds: Object.fromEntries(
			thresholdCategories( source, draft ).map( ( { id } ) => {
				const value = draft.own[ id ] ?? '';
				return [
					id,
					value === ''
						? null
						: exact(
								Number( value ),
								saved.category_thresholds?.[ id ]
							),
				];
			} )
		),
		...( source.fields.length > 0 ? { options: draft.options } : {} ),
		...( source.categories_editable
			? {
					categories: draft.categories.map(
						( { id, label, description, action, options } ) => ( {
							id,
							label,
							description,
							action,
							...( source.category_fields.length > 0
								? { options: options ?? {} }
								: {} ),
						} )
					),
				}
			: {} ),
		...( ( source.max_flags ?? 0 ) > 0
			? {
					flags: draft.flags.map(
						( {
							id,
							label,
							description,
							threshold,
							actions,
							options,
						} ) => ( {
							id,
							label,
							description,
							threshold: exact(
								Number( threshold ),
								saved.flags?.find( ( flag ) => flag.id === id )
									?.threshold
							),
							actions,
							options: options ?? {},
						} )
					),
				}
			: {} ),
	};
}
