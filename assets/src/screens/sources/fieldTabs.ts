/**
 * Internal dependencies
 */
import type { SourceField, SourceInfo } from '@/api/sources';

/** Settings that choose the terms the model picks from. */
const TERM_FIELDS = [ 'post_type', 'taxonomies', 'term_choice', 'mode' ];

/**
 * The tab where a setting of an integration shows: with the categories when
 * it decides what they are, otherwise under Advanced.
 *
 * @param source Integration.
 * @param field  Setting.
 */
export function tabOf(
	source: SourceInfo,
	field: SourceField
): 'categories' | 'advanced' {
	return ! source.categories_editable && TERM_FIELDS.includes( field.id )
		? 'categories'
		: 'advanced';
}

export function fieldsOf(
	source: SourceInfo,
	tab: 'categories' | 'advanced'
): SourceField[] {
	return source.fields.filter( ( field ) => tabOf( source, field ) === tab );
}
