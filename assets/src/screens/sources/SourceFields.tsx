/**
 * External dependencies
 */
import { Info } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { OptionValue, SourceField } from '@/api/sources';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
	Select,
	SelectContent,
	SelectItem,
	SelectTrigger,
	SelectValue,
} from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';

export type Options = Record< string, OptionValue >;

/**
 * The "Send images" group every Source with images gets (lot 20.3,
 * src/Sources/Images/SourceImages.php): the switch, then how many and how
 * large.
 */
export const IMAGES_FIELD = 'images';
const IMAGE_DETAILS = [ 'images_max', 'images_side' ];

/**
 * Whether a field cannot be changed now: the model reads no image
 * (`disabled_reason`), or images are off for the details of the group.
 *
 * @param field   Field.
 * @param options Current values.
 */
export function isDisabled( field: SourceField, options: Options ) {
	if ( field.disabled_reason ) {
		return true;
	}
	return (
		IMAGE_DETAILS.includes( field.id ) && options[ IMAGES_FIELD ] !== true
	);
}

/**
 * Choices of a field that apply to the current value of its parent field.
 *
 * @param field   Field.
 * @param options Current values.
 */
export function choicesFor( field: SourceField, options: Options ) {
	const parent = field.depends_on ? options[ field.depends_on ] : undefined;
	if ( typeof parent !== 'string' ) {
		return field.choices;
	}
	return field.choices.filter(
		( choice ) => ! choice.parents || choice.parents.includes( parent )
	);
}

/**
 * Whether a multiselect may have no value (`min: 0`, Source API 1.6).
 *
 * @param field Field.
 */
export function mayBeEmpty( field: SourceField ) {
	return field.type === 'multiselect' && field.min === 0;
}

/**
 * New values after one field changed: values of dependent fields that no
 * longer apply are dropped, and an emptied multiselect gets its first choice
 * unless it may be empty (the server applies the same rules).
 *
 * @param fields  Fields, parents first.
 * @param options Current values.
 * @param id      Changed field.
 * @param value   Its new value.
 */
export function changeOption(
	fields: SourceField[],
	options: Options,
	id: string,
	value: OptionValue
): Options {
	const next: Options = { ...options, [ id ]: value };
	for ( const field of fields ) {
		if ( ! field.depends_on ) {
			continue;
		}
		const allowed = choicesFor( field, next ).map(
			( choice ) => choice.value
		);
		const current = next[ field.id ];
		const first = allowed[ 0 ];
		if ( field.type === 'multiselect' ) {
			const kept = Array.isArray( current )
				? current.filter( ( item ) => allowed.includes( item ) )
				: [];
			next[ field.id ] =
				kept.length > 0 || first === undefined || mayBeEmpty( field )
					? kept
					: [ first ];
		} else if (
			field.type === 'select' &&
			typeof current === 'string' &&
			! allowed.includes( current ) &&
			first !== undefined
		) {
			next[ field.id ] = first;
		}
	}
	return next;
}

/**
 * The Source's own settings (Source API 1.2), rendered from their
 * description: a Select, a list of checkboxes, a Switch or a number Input.
 *
 * @param props          Props.
 * @param props.fields   Fields declared by the Source.
 * @param props.options  Current values.
 * @param props.onChange Called with the new values.
 */
export function SourceFields( {
	fields,
	options,
	onChange,
}: {
	fields: SourceField[];
	options: Options;
	onChange: ( options: Options ) => void;
} ) {
	if ( fields.length === 0 ) {
		return null;
	}
	const set = ( id: string, value: OptionValue ) =>
		onChange( changeOption( fields, options, id, value ) );

	return (
		<div
			className="sc:flex sc:flex-col sc:gap-4"
			data-testid="sortcapy-source-fields"
		>
			{ fields.map( ( field ) => {
				const id = `sortcapy-field-${ field.id }`;
				const value = options[ field.id ] ?? field.default;
				const disabled = isDisabled( field, options );
				const help = (
					<p
						id={ `${ id }-help` }
						className="sc:text-xs sc:text-muted-foreground"
					>
						{ field.description }
					</p>
				);

				if ( field.type === 'toggle' ) {
					const reason =
						field.id === IMAGES_FIELD && field.disabled_reason ? (
							<p
								id={ `${ id }-reason` }
								role="note"
								className="sc:flex sc:items-start sc:gap-1.5 sc:rounded-md sc:bg-muted sc:px-2 sc:py-1.5 sc:text-xs sc:text-foreground"
							>
								<Info
									aria-hidden="true"
									className="sc:mt-px sc:size-3.5 sc:shrink-0"
								/>
								{ field.disabled_reason }
							</p>
						) : null;
					return (
						<div
							key={ field.id }
							className={
								field.id === IMAGES_FIELD
									? 'sc:flex sc:flex-col sc:gap-3 sc:border-t sc:border-border sc:pt-4'
									: undefined
							}
						>
							{ field.id === IMAGES_FIELD && (
								<h4 className="sc:m-0 sc:text-sm sc:font-semibold">
									{ __( 'Images', 'sortcapy' ) }
								</h4>
							) }
							<div className="sc:flex sc:items-start sc:gap-3">
								<Switch
									id={ id }
									checked={ value === true && ! disabled }
									disabled={ disabled }
									onCheckedChange={ ( checked ) =>
										set( field.id, checked )
									}
									aria-describedby={
										reason
											? `${ id }-help ${ id }-reason`
											: `${ id }-help`
									}
									className="sc:mt-0.5"
								/>
								<div className="sc:flex sc:flex-col sc:gap-1">
									<Label htmlFor={ id }>
										{ field.label }
									</Label>
									{ help }
									{ reason }
								</div>
							</div>
						</div>
					);
				}

				if ( field.type === 'number' ) {
					return (
						<div
							key={ field.id }
							className="sc:flex sc:flex-col sc:gap-1.5"
						>
							<Label htmlFor={ id }>{ field.label }</Label>
							<Input
								id={ id }
								type="number"
								inputMode="numeric"
								disabled={ disabled }
								step={ 1 }
								min={ field.min ?? undefined }
								max={ field.max ?? undefined }
								value={
									typeof value === 'number' ||
									typeof value === 'string'
										? String( value )
										: ''
								}
								onChange={ ( event ) => {
									const raw = event.target.value;
									// The server validates the range.
									set(
										field.id,
										/^\d+$/.test( raw )
											? Number( raw )
											: raw
									);
								} }
								aria-describedby={ `${ id }-help` }
								className="sc:w-full sc:sm:w-40"
							/>
							{ help }
						</div>
					);
				}

				// A webhook or addresses for the whole Source (lot 18 bis).
				if ( field.type === 'url' || field.type === 'email' ) {
					return (
						<div
							key={ field.id }
							className="sc:flex sc:flex-col sc:gap-1.5"
						>
							<Label htmlFor={ id }>{ field.label }</Label>
							<Input
								id={ id }
								type={ field.type === 'url' ? 'url' : 'text' }
								inputMode={
									field.type === 'url' ? 'url' : 'email'
								}
								placeholder={
									field.type === 'url'
										? 'https://'
										: 'team@example.com'
								}
								value={ typeof value === 'string' ? value : '' }
								onChange={ ( event ) =>
									set( field.id, event.target.value.trim() )
								}
								aria-describedby={ `${ id }-help` }
								className="sc:w-full"
							/>
							{ help }
						</div>
					);
				}

				const choices = choicesFor( field, options );

				if ( field.type === 'multiselect' ) {
					const selected = Array.isArray( value ) ? value : [];
					return (
						<fieldset
							key={ field.id }
							className="sc:flex sc:flex-col sc:gap-2"
							aria-describedby={ `${ id }-help` }
						>
							<legend className="sc:mb-1 sc:text-sm sc:font-medium">
								{ field.label }
							</legend>
							{ choices.length === 0 && (
								<p className="sc:text-sm sc:text-muted-foreground">
									{ __(
										'Nothing to choose from.',
										'sortcapy'
									) }
								</p>
							) }
							<div className="sc:grid sc:gap-2 sc:sm:grid-cols-2">
								{ choices.map( ( choice ) => {
									const choiceId = `${ id }-${ choice.value }`;
									const checked = selected.includes(
										choice.value
									);
									return (
										<div
											key={ choice.value }
											className="sc:flex sc:items-center sc:gap-2"
										>
											<Checkbox
												id={ choiceId }
												checked={ checked }
												disabled={
													checked &&
													selected.length === 1 &&
													! mayBeEmpty( field )
												}
												onCheckedChange={ ( state ) =>
													set(
														field.id,
														state === true
															? [
																	...selected,
																	choice.value,
																]
															: selected.filter(
																	( item ) =>
																		item !==
																		choice.value
																)
													)
												}
											/>
											<Label
												htmlFor={ choiceId }
												className="sc:font-normal"
											>
												{ choice.label }
											</Label>
										</div>
									);
								} ) }
							</div>
							{ help }
						</fieldset>
					);
				}

				return (
					<div
						key={ field.id }
						className="sc:flex sc:flex-col sc:gap-1.5"
					>
						<Label htmlFor={ id }>{ field.label }</Label>
						<Select
							value={ typeof value === 'string' ? value : '' }
							onValueChange={ ( next ) => set( field.id, next ) }
							disabled={ disabled }
						>
							<SelectTrigger
								id={ id }
								className="sc:w-full sc:sm:w-80"
								aria-describedby={ `${ id }-help` }
							>
								<SelectValue />
							</SelectTrigger>
							<SelectContent>
								{ choices.map( ( choice ) => (
									<SelectItem
										key={ choice.value }
										value={ choice.value }
									>
										{ choice.label }
									</SelectItem>
								) ) }
							</SelectContent>
						</Select>
						{ help }
					</div>
				);
			} ) }
		</div>
	);
}
