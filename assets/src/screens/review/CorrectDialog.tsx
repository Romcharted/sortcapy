/**
 * External dependencies
 */
import { useEffect, useState } from 'react';
import { Loader2 } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { DecisionItem, ReviewCategory } from '@/api/review';
import { Button } from '@/components/ui/button';
import {
	Dialog,
	DialogContent,
	DialogDescription,
	DialogFooter,
	DialogHeader,
	DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';

/**
 * Asks which category is right for one decision. The category's action
 * (approve, spam…) is shown next to its name: choosing it applies it.
 *
 * @param root0            Props.
 * @param root0.item       Decision being corrected, null when closed.
 * @param root0.categories Categories of its Source.
 * @param root0.busy       Whether the correction is being saved.
 * @param root0.onClose    Closes the dialog.
 * @param root0.onSubmit   Applies the chosen category.
 */
export function CorrectDialog( {
	item,
	categories,
	busy,
	onClose,
	onSubmit,
}: {
	item: DecisionItem | null;
	categories: ReviewCategory[];
	busy: boolean;
	onClose: () => void;
	onSubmit: ( label: string ) => void;
} ) {
	const [ label, setLabel ] = useState( '' );

	useEffect( () => {
		if ( item ) {
			const other = categories.find(
				( category ) => category.id !== item.label
			);
			setLabel( other?.id ?? '' );
		}
	}, [ item, categories ] );

	return (
		<Dialog
			open={ item !== null }
			onOpenChange={ ( open ) => {
				if ( ! open ) {
					onClose();
				}
			} }
		>
			<DialogContent data-testid="sortcapy-correct-dialog">
				<form
					className="sc:flex sc:flex-col sc:gap-4"
					onSubmit={ ( event ) => {
						event.preventDefault();
						if ( label ) {
							onSubmit( label );
						}
					} }
				>
					<DialogHeader>
						<DialogTitle>
							{ __( 'Correct the category', 'sortcapy' ) }
						</DialogTitle>
						<DialogDescription>
							{ item?.label_name
								? sprintf(
										/* translators: %s: category chosen by the model. */
										__(
											'The model chose “%s”. Choose the right category: its action is applied to the item and the correction is recorded.',
											'sortcapy'
										),
										item.label_name
									)
								: __(
										'The model could not classify this item. Choose its category: its action is applied and your choice is recorded.',
										'sortcapy'
									) }
						</DialogDescription>
					</DialogHeader>

					<RadioGroup
						value={ label }
						onValueChange={ setLabel }
						aria-label={ __( 'Category', 'sortcapy' ) }
					>
						{ categories.map( ( category ) => {
							const id = `sortcapy-correct-${ category.id }`;
							return (
								<div
									key={ category.id }
									className="sc:flex sc:items-center sc:gap-3"
								>
									<RadioGroupItem
										id={ id }
										value={ category.id }
									/>
									<Label
										htmlFor={ id }
										className="sc:flex sc:flex-wrap sc:items-baseline sc:gap-x-2"
									>
										<span>{ category.label }</span>
										<span className="sc:text-xs sc:font-normal sc:text-muted-foreground">
											{ category.action_label }
										</span>
										{ category.id === item?.label && (
											<span className="sc:text-xs sc:font-normal sc:text-muted-foreground">
												{ __(
													'(chosen by the model)',
													'sortcapy'
												) }
											</span>
										) }
									</Label>
								</div>
							);
						} ) }
					</RadioGroup>

					<DialogFooter>
						<Button
							type="button"
							variant="outline"
							onClick={ onClose }
							disabled={ busy }
						>
							{ __( 'Cancel', 'sortcapy' ) }
						</Button>
						<Button type="submit" disabled={ busy || ! label }>
							{ busy && (
								<Loader2
									className="sc:animate-spin"
									aria-hidden="true"
								/>
							) }
							{ __( 'Apply', 'sortcapy' ) }
						</Button>
					</DialogFooter>
				</form>
			</DialogContent>
		</Dialog>
	);
}
