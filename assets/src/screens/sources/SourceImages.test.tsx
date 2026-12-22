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
import { SourceFields, isDisabled } from './SourceFields';

/**
 * The "Send images" group as the REST API describes it.
 *
 * @param reason Why the model gets no image, or null.
 */
function imageFields( reason: string | null ): SourceField[] {
	const base = {
		choices: [],
		depends_on: null,
		min: null,
		max: null,
		disabled_reason: reason,
	};
	return [
		{
			...base,
			id: 'images',
			type: 'toggle',
			label: 'Send images to the model',
			description:
				'Each image adds about 579 input tokens with Clef Flash.',
			default: false,
		},
		{
			...base,
			id: 'images_max',
			type: 'number',
			label: 'Images per item',
			description: 'From 1 to 4.',
			default: 1,
			min: 1,
			max: 4,
		},
		{
			...base,
			id: 'images_side',
			type: 'select',
			label: 'Image size',
			description: 'Longest side.',
			default: '768',
			choices: [
				{ value: '512', label: '512 px' },
				{ value: '768', label: '768 px' },
			],
		},
	];
}

function renderFields(
	fields: SourceField[],
	options: Record< string, boolean | number | string >,
	onChange = vi.fn()
) {
	render(
		<PortalContainer>
			<SourceFields
				fields={ fields }
				options={ options }
				onChange={ onChange }
			/>
		</PortalContainer>
	);
	return onChange;
}

describe( 'Send images', () => {
	it( 'is greyed, with the reason, when the model reads no image', () => {
		const reason =
			'Jev 1.14 on OpenRouter reads images only as a TypeSafe beta, not ready for production: SortCapy sends it text only.';
		renderFields( imageFields( reason ), { images: true } );

		const toggle = screen.getByRole( 'switch', {
			name: 'Send images to the model',
		} );
		expect( toggle ).toBeDisabled();
		// A saved "on" is kept, but shows off while it does not apply.
		expect( toggle ).not.toBeChecked();
		expect( screen.getByRole( 'note' ) ).toHaveTextContent( reason );
		expect( toggle.getAttribute( 'aria-describedby' ) ).toContain(
			'sortcapy-field-images-reason'
		);
		expect(
			screen.getByRole( 'link', { name: 'Change the model' } )
		).toHaveAttribute( 'href', 'admin.php?page=sortcapy-settings' );
		expect( screen.queryByRole( 'spinbutton' ) ).toBeNull();
		expect( screen.queryByRole( 'combobox' ) ).toBeNull();
	} );

	it( 'shows the cost, and the details only once on', async () => {
		const onChange = renderFields( imageFields( null ), {
			images: false,
		} );

		expect( screen.queryByRole( 'note' ) ).not.toBeInTheDocument();
		expect( screen.getByText( /579 input tokens/ ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'spinbutton' ) ).toBeNull();

		await userEvent.click(
			screen.getByRole( 'switch', { name: 'Send images to the model' } )
		);
		expect( onChange ).toHaveBeenCalledWith(
			expect.objectContaining( { images: true } )
		);

		renderFields( imageFields( null ), { images: true } );
		expect(
			screen.getByRole( 'spinbutton', { name: 'Images per item' } )
		).toBeEnabled();
	} );

	it( 'leaves other fields alone', () => {
		const other: SourceField = {
			id: 'images_max',
			type: 'number',
			label: 'Images per item',
			description: '',
			default: 1,
			choices: [],
			depends_on: null,
			min: 1,
			max: 4,
		};
		expect( isDisabled( other, { images: true } ) ).toBe( false );
		expect( isDisabled( { ...other, id: 'text_max' }, {} ) ).toBe( false );
	} );
} );
