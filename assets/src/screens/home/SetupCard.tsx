/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { Illustration } from '@/components/brand/Illustration';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { SETUP_URL } from './links';

/**
 * The only thing to do on a site without a key: set SortCapy up.
 *
 * @param root0
 * @param root0.canManage Whether the user may do it.
 */
export function SetupCard( { canManage }: { canManage: boolean } ) {
	return (
		<Card
			className="sc:flex-row sc:items-center sc:gap-6 sc:px-6 sc:max-sm:flex-col sc:max-sm:items-start sc:max-sm:px-4"
			data-testid="sortcapy-welcome"
		>
			<Illustration name="welcome" className="sc:size-28" />
			<div className="sc:flex sc:max-w-xl sc:flex-col sc:items-start sc:gap-3 sc:max-sm:w-full">
				<h2 className="sc:text-lg sc:font-semibold">
					{ __( 'Welcome to SortCapy', 'sortcapy' ) }
				</h2>
				<p className="sc:text-muted-foreground">
					{ canManage
						? __(
								'Choose a provider, add your API key and pick what to protect: it takes two minutes.',
								'sortcapy'
							)
						: __(
								'SortCapy is not connected to a provider yet: ask an administrator to add an API key in SortCapy > Settings.',
								'sortcapy'
							) }
				</p>
				{ canManage && (
					<Button asChild className="sc:max-sm:h-11 sc:max-sm:w-full">
						<a href={ SETUP_URL }>
							{ __( 'Open the setup assistant', 'sortcapy' ) }
						</a>
					</Button>
				) }
			</div>
		</Card>
	);
}
