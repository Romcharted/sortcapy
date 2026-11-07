/**
 * External dependencies
 */
import { fireEvent, render, screen } from '@testing-library/react';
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
		min: null,
		max: null,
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
		min: null,
		max: null,
	},
	{
		id: 'hold',
		type: 'toggle',
		label: 'Hold for review',
		description: 'Authors are held when unsure.',
		default: false,
		choices: [],
		depends_on: null,
		min: null,
		max: null,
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

	it( 'renders a number field with its range and reports whole numbers', () => {
		const onChange = vi.fn();
		render(
			<SourceFields
				fields={ [
					{
						id: 'text_max',
						type: 'number',
						label: 'Maximum text length',
						description: 'Characters of each text sent to Jev.',
						default: 2000,
						choices: [],
						depends_on: null,
						min: 200,
						max: 30000,
					},
				] }
				options={ { text_max: 4000 } }
				onChange={ onChange }
			/>
		);

		const input = screen.getByRole( 'spinbutton', {
			name: 'Maximum text length',
		} );
		expect( input ).toHaveValue( 4000 );
		expect( input ).toHaveAttribute( 'min', '200' );
		expect( input ).toHaveAttribute( 'max', '30000' );
		expect( input ).toHaveAccessibleDescription(
			'Characters of each text sent to Jev.'
		);

		fireEvent.change( input, { target: { value: '500' } } );
		expect( onChange ).toHaveBeenLastCalledWith( { text_max: 500 } );
		// Left for the server to refuse, with its message.
		fireEvent.change( input, { target: { value: '' } } );
		expect( onChange ).toHaveBeenLastCalledWith( { text_max: '' } );
	} );
} );
