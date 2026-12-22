/**
 * External dependencies
 */
import { useId } from 'react';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { ReviewSource } from '@/api/review';
import { Label } from '@/components/ui/label';
import {
	Select,
	SelectContent,
	SelectItem,
	SelectTrigger,
	SelectValue,
} from '@/components/ui/select';

/** Radix refuses an empty value: this one stands for "no filter". */
const ALL = 'all';

/**
 * A filter: a list whose first choice is "everything".
 *
 * @param root0
 * @param root0.label    Name of the filter.
 * @param root0.all      Text of the first choice; none when missing.
 * @param root0.value    Current value, '' for everything.
 * @param root0.options
 * @param root0.testId
 * @param root0.onChange
 */
export function FilterSelect( {
	label,
	all,
	value,
	options,
	testId,
	onChange,
}: {
	label: string;
	all?: string;
	value: string;
	options: Array< { value: string; label: string } >;
	testId?: string;
	onChange: ( value: string ) => void;
} ) {
	const id = useId();
	return (
		<div className="sc:flex sc:flex-col sc:min-w-0 sc:gap-1.5">
			<Label htmlFor={ id }>{ label }</Label>
			<Select
				value={ value || ALL }
				onValueChange={ ( next ) =>
					onChange( next === ALL ? '' : next )
				}
			>
				<SelectTrigger
					id={ id }
					data-testid={ testId }
					className="sc:w-52 sc:max-sm:w-full sc:max-sm:data-[size=default]:h-11 sc:*:data-[slot=select-value]:block! sc:*:data-[slot=select-value]:truncate"
				>
					<SelectValue />
				</SelectTrigger>
				<SelectContent>
					{ all && <SelectItem value={ ALL }>{ all }</SelectItem> }
					{ options.map( ( option ) => (
						<SelectItem key={ option.value } value={ option.value }>
							{ option.label }
						</SelectItem>
					) ) }
				</SelectContent>
			</Select>
		</div>
	);
}

/**
 * Filter on one integration.
 *
 * @param root0
 * @param root0.sources
 * @param root0.value
 * @param root0.onChange
 */
export function SourceFilter( {
	sources,
	value,
	onChange,
}: {
	sources: ReviewSource[];
	value: string;
	onChange: ( value: string ) => void;
} ) {
	return (
		<FilterSelect
			label={ __( 'Integration', 'sortcapy' ) }
			all={ __( 'All integrations', 'sortcapy' ) }
			value={ value }
			options={ sources.map( ( source ) => ( {
				value: source.id,
				label: source.label,
			} ) ) }
			testId="sortcapy-review-source"
			onChange={ onChange }
		/>
	);
}

/**
 * The categories of one integration, or of all of them. Integrations share
 * identifiers (spam, ham): each is listed once, with its different names.
 *
 * @param sources Integrations.
 * @param source  Chosen integration, '' for all.
 */
export function categoryOptions(
	sources: ReviewSource[],
	source: string
): Array< { value: string; label: string } > {
	const names = new Map< string, Set< string > >();
	for ( const entry of sources ) {
		if ( source && entry.id !== source ) {
			continue;
		}
		for ( const category of entry.categories ) {
			const known = names.get( category.id ) ?? new Set< string >();
			names.set( category.id, known.add( category.label ) );
		}
	}
	return Array.from( names, ( [ value, labels ] ) => ( {
		value,
		label: Array.from( labels ).slice( 0, 2 ).join( ' / ' ),
	} ) );
}
