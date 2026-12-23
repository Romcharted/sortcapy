/**
 * External dependencies
 */
import type { ReactNode } from 'react';

/**
 * Internal dependencies
 */
import {
	Illustration,
	type IllustrationName,
} from '@/components/brand/Illustration';
import { Card, CardContent } from '@/components/ui/card';

/**
 * One step: its heading, which takes the focus when the step opens, one
 * sentence, its content, and Capy beside it where it has something to say.
 *
 * @param root0
 * @param root0.title
 * @param root0.description
 * @param root0.illustration
 * @param root0.children
 */
export function StepCard( {
	title,
	description,
	illustration,
	children,
}: {
	title: string;
	description?: ReactNode;
	illustration?: IllustrationName;
	children: ReactNode;
} ) {
	return (
		<Card>
			<CardContent className="sc:flex sc:items-center sc:gap-8">
				<div className="sc:flex sc:min-w-0 sc:grow sc:flex-col sc:gap-5">
					<div className="sc:flex sc:flex-col sc:gap-2">
						<h2
							tabIndex={ -1 }
							data-step-heading
							className="sc:text-xl sc:font-semibold sc:outline-none"
							data-testid="sortcapy-setup-heading"
						>
							{ title }
						</h2>
						{ description && <p>{ description }</p> }
					</div>
					{ children }
				</div>
				{ illustration && (
					<Illustration
						name={ illustration }
						className="sc:hidden sc:size-36 sc:shrink-0 sc:sm:block"
					/>
				) }
			</CardContent>
		</Card>
	);
}
