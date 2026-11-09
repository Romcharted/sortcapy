/**
 * External dependencies
 */
import { Plus, Trash2 } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { Flag, FlagExample, SourceField } from '@/api/sources';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { slugify } from './CategoryEditor';

/** Default threshold of a new label, in percent. */
export const DEFAULT_THRESHOLD = 85;

/** A label being edited; `isNew` ones may still change their identifier. */
export type DraftFlag = Omit< Flag, 'threshold' > & {
	key: string;
	isNew: boolean;
	/** Threshold in percent, as typed. */
	threshold: string;
};

/** The action a label field belongs to: its input shows when it is checked. */
const FIELD_ACTION: Record< string, string > = {
	notify_to: 'email',
	webhook: 'webhook',
};

/**
 * A new label, from scratch or from an example.
 *
 * A private note when the Source offers one (orders), otherwise no action:
 * the label still shows where categories do (a form's e-mail subject).
 *
 * @param flags   Labels already there (for a unique key).
 * @param example Example to start from.
 * @param actions Actions the Source offers.
 */
export function newFlag(
	flags: DraftFlag[],
	example?: FlagExample,
	actions: Array< { id: string } > = [ { id: 'note' } ]
): DraftFlag {
	return {
		key: `new-${ Date.now() }-${ flags.length }`,
		isNew: true,
		id: example ? slugify( example.label ) : '',
		label: example?.label ?? '',
		description: example?.description ?? '',
		threshold: String( DEFAULT_THRESHOLD ),
		actions: actions.some( ( action ) => action.id === 'note' )
			? [ 'note' ]
			: [],
		options: {},
	};
}

/**
 * Labels the owner defines (Source API 1.8): each one is a yes/no question
 * asked about every item in the same request, set from its own threshold,
 * with the actions the Source offers. Examples are added in one click.
 *
 * @param props          Props.
 * @param props.flags    Labels being edited.
 * @param props.actions  Actions a label can take.
 * @param props.fields   Label fields, e-mail or URL.
 * @param props.examples Labels to add in one click.
 * @param props.max      Most labels.
 * @param props.onChange Called with the new list.
 */
export function FlagEditor( {
	flags,
	actions,
	fields = [],
	examples = [],
	max,
	onChange,
}: {
	flags: DraftFlag[];
	actions: Array< { id: string; label: string } >;
	fields?: SourceField[];
	examples?: FlagExample[];
	max: number;
	onChange: ( flags: DraftFlag[] ) => void;
} ) {
	const update = ( key: string, changes: Partial< DraftFlag > ) =>
		onChange(
			flags.map( ( flag ) =>
				flag.key === key ? { ...flag, ...changes } : flag
			)
		);
	const full = flags.length >= max;
	const taken = new Set( flags.map( ( flag ) => flag.id ) );

	return (
		<fieldset
			className="sc:flex sc:flex-col sc:gap-3"
			data-testid="sortcapy-flags"
		>
			<legend className="sc:mb-1 sc:text-sm sc:font-medium">
				{ __( 'Labels', 'sortcapy' ) }
			</legend>
			<p className="sc:text-sm sc:text-muted-foreground">
				{ __(
					'Labels are independent of the categories and of each other: a message or an order can get several at once, whatever its category. The sentence is what the model reads, in plain English; a label is set when the model says yes with at least its threshold. Below it, nothing happens.',
					'sortcapy'
				) }
			</p>
			<p
				className="sc:text-sm sc:text-muted-foreground"
				data-testid="sortcapy-flags-cost"
			>
				{ sprintf(
					/* translators: 1: number of labels, 2: most labels. */
					_n(
						'%1$d label of %2$d.',
						'%1$d labels of %2$d.',
						flags.length,
						'sortcapy'
					),
					flags.length,
					max
				) }{ ' ' }
				{ __(
					'Each label is one more yes/no question for every item checked, in the same request: about 30 more input tokens, depending on its sentence. Cost estimates include them.',
					'sortcapy'
				) }
			</p>

			{ examples.length > 0 && (
				<div className="sc:flex sc:flex-wrap sc:items-center sc:gap-2">
					<span className="sc:text-sm">
						{ __( 'Examples:', 'sortcapy' ) }
					</span>
					{ examples.map( ( example ) => (
						<Button
							key={ example.label }
							type="button"
							variant="outline"
							size="sm"
							disabled={
								full || taken.has( slugify( example.label ) )
							}
							onClick={ () =>
								onChange( [
									...flags,
									newFlag( flags, example, actions ),
								] )
							}
						>
							<Plus aria-hidden="true" />
							{ example.label }
						</Button>
					) ) }
				</div>
			) }

			{ flags.map( ( flag, index ) => {
				const prefix = `sortcapy-flag-${ flag.key }`;
				return (
					<div
						key={ flag.key }
						className="sc:grid sc:gap-3 sc:rounded-md sc:border sc:p-3 sc:sm:grid-cols-[1fr_8rem]"
						data-testid="sortcapy-flag"
					>
						<div className="sc:flex sc:flex-col sc:gap-1.5">
							<Label htmlFor={ `${ prefix }-label` }>
								{ __( 'Name', 'sortcapy' ) }
							</Label>
							<Input
								id={ `${ prefix }-label` }
								value={ flag.label }
								maxLength={ 60 }
								onChange={ ( event ) =>
									update( flag.key, {
										label: event.target.value,
										...( flag.isNew
											? {
													id: slugify(
														event.target.value
													),
												}
											: {} ),
									} )
								}
							/>
							<span className="sc:text-xs sc:text-muted-foreground">
								{ sprintf(
									/* translators: %s: label identifier, e.g. gift. */
									__( 'Identifier: %s', 'sortcapy' ),
									flag.id || '—'
								) }
							</span>
						</div>
						<div className="sc:flex sc:flex-col sc:gap-1.5">
							<Label htmlFor={ `${ prefix }-threshold` }>
								{ __( 'Threshold (%)', 'sortcapy' ) }
							</Label>
							<Input
								id={ `${ prefix }-threshold` }
								type="number"
								inputMode="numeric"
								min={ 50 }
								max={ 99 }
								value={ flag.threshold }
								onChange={ ( event ) =>
									update( flag.key, {
										threshold: event.target.value,
									} )
								}
							/>
						</div>
						<div className="sc:flex sc:flex-col sc:gap-1.5 sc:sm:col-span-2">
							<Label htmlFor={ `${ prefix }-description` }>
								{ __( 'Sentence the model reads', 'sortcapy' ) }
							</Label>
							<Textarea
								id={ `${ prefix }-description` }
								value={ flag.description }
								maxLength={ 300 }
								rows={ 2 }
								placeholder="The customer says the order is a gift."
								onChange={ ( event ) =>
									update( flag.key, {
										description: event.target.value,
									} )
								}
							/>
						</div>
						<fieldset className="sc:flex sc:flex-col sc:gap-2 sc:sm:col-span-2">
							<legend className="sc:mb-1 sc:text-sm sc:font-medium">
								{ __( 'When it is set', 'sortcapy' ) }
							</legend>
							{ actions.map( ( action ) => {
								const id = `${ prefix }-action-${ action.id }`;
								const checked = flag.actions.includes(
									action.id
								);
								return (
									<div
										key={ action.id }
										className="sc:flex sc:items-center sc:gap-2"
									>
										<Checkbox
											id={ id }
											checked={ checked }
											onCheckedChange={ ( value ) =>
												update( flag.key, {
													actions:
														true === value
															? [
																	...flag.actions,
																	action.id,
																]
															: flag.actions.filter(
																	( item ) =>
																		item !==
																		action.id
																),
												} )
											}
										/>
										<Label htmlFor={ id }>
											{ action.label }
										</Label>
									</div>
								);
							} ) }
						</fieldset>
						{ fields
							.filter( ( field ) =>
								flag.actions.includes(
									FIELD_ACTION[ field.id ] ?? field.id
								)
							)
							.map( ( field ) => {
								const id = `${ prefix }-${ field.id }`;
								return (
									<div
										key={ field.id }
										className="sc:flex sc:flex-col sc:gap-1.5 sc:sm:col-span-2"
									>
										<Label htmlFor={ id }>
											{ field.label }
										</Label>
										<Input
											id={ id }
											type={
												'email' === field.type
													? 'text'
													: 'url'
											}
											inputMode={
												'email' === field.type
													? 'email'
													: 'url'
											}
											autoComplete="off"
											spellCheck={ false }
											placeholder={
												'email' === field.type
													? 'shop@example.com'
													: 'https://'
											}
											value={
												flag.options?.[ field.id ] ?? ''
											}
											aria-describedby={ `${ id }-help` }
											onChange={ ( event ) =>
												update( flag.key, {
													options: {
														...flag.options,
														[ field.id ]:
															event.target.value,
													},
												} )
											}
										/>
										<span
											id={ `${ id }-help` }
											className="sc:text-xs sc:text-muted-foreground"
										>
											{ field.description }
										</span>
									</div>
								);
							} ) }
						<div className="sc:sm:col-span-2">
							<Button
								type="button"
								variant="ghost"
								size="sm"
								onClick={ () =>
									onChange(
										flags.filter(
											( item ) => item.key !== flag.key
										)
									)
								}
							>
								<Trash2 aria-hidden="true" />
								{ sprintf(
									/* translators: %s: label name or number. */
									__( 'Remove %s', 'sortcapy' ),
									flag.label || String( index + 1 )
								) }
							</Button>
						</div>
					</div>
				);
			} ) }

			<div>
				<Button
					type="button"
					variant="outline"
					size="sm"
					disabled={ full }
					onClick={ () =>
						onChange( [
							...flags,
							newFlag( flags, undefined, actions ),
						] )
					}
				>
					<Plus aria-hidden="true" />
					{ __( 'Add a label', 'sortcapy' ) }
				</Button>
			</div>
		</fieldset>
	);
}
