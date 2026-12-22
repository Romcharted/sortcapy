/**
 * Identifier derived from a name: lowercase letters, digits and underscores,
 * at most 32 characters (the rule the server enforces).
 *
 * @param label Name.
 */
export function slugify( label: string ): string {
	return label
		.normalize( 'NFD' )
		.replace( /[\u0300-\u036f]/g, '' )
		.toLowerCase()
		.replace( /[^a-z0-9]+/g, '_' )
		.replace( /^_+|_+$/g, '' )
		.slice( 0, 32 );
}
