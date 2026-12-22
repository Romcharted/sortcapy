/**
 * External dependencies
 */
import type { ReactNode } from 'react';

/**
 * Internal dependencies
 */
import type { SourceField } from '@/api/sources';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

/**
 * An e-mail or URL field of a category or a label.
 *
 * @param props             Props.
 * @param props.id          Identifier of the input.
 * @param props.field       Field.
 * @param props.placeholder Example address.
 * @param props.value       Current value.
 * @param props.onChange    Called with the new value.
 */
export function AddressField( {
	id,
	field,
	placeholder,
	value,
	onChange,
}: {
	id: string;
	field: SourceField;
	placeholder: string;
	value: string;
	onChange: ( value: string ) => void;
} ) {
	const email = field.type === 'email';
	return (
		<Row id={ id } label={ field.label } help={ field.description }>
			<Input
				id={ id }
				type={ email ? 'text' : 'url' }
				inputMode={ email ? 'email' : 'url' }
				autoComplete="off"
				spellCheck={ false }
				placeholder={ email ? placeholder : 'https://' }
				value={ value }
				aria-describedby={ `${ id }-help` }
				className="sc:max-sm:h-11"
				onChange={ ( event ) => onChange( event.target.value ) }
			/>
		</Row>
	);
}

/**
 * A label, its field, then a line of help.
 *
 * @param props          Props.
 * @param props.id       Identifier of the field.
 * @param props.label    Name of the field.
 * @param props.help     Help, described by `<id>-help`.
 * @param props.children Field.
 */
export function Row( {
	id,
	label,
	help,
	children,
}: {
	id: string;
	label: string;
	help?: ReactNode;
	children: ReactNode;
} ) {
	return (
		<div className="sc:flex sc:flex-col sc:gap-1.5">
			<Label htmlFor={ id }>{ label }</Label>
			{ children }
			{ help && (
				<span
					id={ `${ id }-help` }
					className="sc:text-xs sc:text-muted-foreground"
				>
					{ help }
				</span>
			) }
		</div>
	);
}
