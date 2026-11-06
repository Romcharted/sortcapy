/**
 * External dependencies
 */
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';

/**
 * Internal dependencies
 */
import type { SourceField } from '@/api/sources';
import { PortalContainer } from '@/components/PortalContainer';
import { SourceFields, changeOption, choicesFor } from './SourceFields';

const fields: SourceField[] = [
	{
		id: 'post_type',
		type: 'select',
		label: 'Content type',
		description: 'Classified when published.',
		default: 'post',
		choices: [
			{ value: 'post', label: 'Posts (post)' },
			{ value: 'recipe', label: 'Recipes (recipe)' },
		],
		depends_on: null,
	},
	{
		id: 'taxonomies',
		type: 'multiselect',
		label: 'Taxonomies',
		description: 'Their terms are the options.',
		default: [ 'category' ],
		choices: [
			{ value: 'category', label: 'Categories', parents: [ 'post' ] },
			{ value: 'post_tag', label: 'Tags', parents: [ 'post' ] },
			{ value: 'cuisine', label: 'Cuisines', parents: [ 'recipe' ] },
		],
		depends_on: 'post_type',
	},
	{
		id: 'hold',
		type: 'toggle',
		label: 'Hold for review',
		description: 'Authors are held when unsure.',
		default: false,
		choices: [],
		depends_on: null,
	},
];

describe( 'SourceFields', () => {
	it( 'filters dependent choices by the parent value', () => {
		expect(
			choicesFor( fields[ 1 ]!, { post_type: 'recipe' } ).map(
				( choice ) => choice.value
			)
		).toEqual( [ 'cuisine' ] );
	} );

	it( 'drops values that no longer apply when the parent changes', () => {
		const next = changeOption(
			fields,
			{ post_type: 'post', taxonomies: [ 'category', 'post_tag' ] },
			'post_type',
			'recipe'
		);
		expect( next ).toEqual( {
			post_type: 'recipe',
			taxonomies: [ 'cuisine' ],
		} );
	} );

	it( 'renders a checkbox per taxonomy and a switch, and reports changes', async () => {
		const onChange = vi.fn();
		render(
			<div id="sortcapy-root">
				<PortalContainer>
					<SourceFields
						fields={ fields }
						options={ {
							post_type: 'post',
							taxonomies: [ 'category' ],
							hold: false,
						} }
						onChange={ onChange }
					/>
				</PortalContainer>
			</div>
		);

		expect(
			screen.getByRole( 'checkbox', { name: 'Categories' } )
		).toBeDisabled();
		expect(
			screen.queryByRole( 'checkbox', { name: 'Cuisines' } )
		).toBeNull();

		await userEvent.click(
			screen.getByRole( 'checkbox', { name: 'Tags' } )
		);
		expect( onChange ).toHaveBeenLastCalledWith(
			expect.objectContaining( {
				taxonomies: [ 'category', 'post_tag' ],
			} )
		);

		await userEvent.click(
			screen.getByRole( 'switch', { name: 'Hold for review' } )
		);
		expect( onChange ).toHaveBeenLastCalledWith(
			expect.objectContaining( { hold: true } )
		);
	} );
} );
