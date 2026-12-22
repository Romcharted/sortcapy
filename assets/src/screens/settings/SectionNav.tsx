/**
 * External dependencies
 */
import type { MouseEvent } from 'react';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { cn } from '@/lib/utils';
import { SECTIONS, sectionName, sectionUrl, type SectionId } from './sections';

/**
 * The sections of the page, on its side (above it on a narrow screen). They
 * are links, so that one opens in a new tab like any other page.
 *
 * @param root0
 * @param root0.current Section shown.
 * @param root0.changed Sections with unsaved changes.
 * @param root0.onOpen
 */
export function SectionNav( {
	current,
	changed,
	onOpen,
}: {
	current: SectionId;
	changed: SectionId[];
	onOpen: ( id: SectionId ) => void;
} ) {
	const open = ( event: MouseEvent, id: SectionId ) => {
		if (
			event.button !== 0 ||
			event.metaKey ||
			event.ctrlKey ||
			event.shiftKey ||
			event.altKey
		) {
			return;
		}
		event.preventDefault();
		onOpen( id );
	};

	return (
		<nav aria-label={ __( 'Settings sections', 'sortcapy' ) }>
			<ul className="sc:m-0 sc:grid sc:list-none sc:grid-cols-2 sc:gap-1 sc:p-0 sc:md:grid-cols-4 sc:lg:grid-cols-1">
				{ SECTIONS.map( ( id ) => (
					<li key={ id } className="sc:m-0 sc:flex">
						<a
							href={ sectionUrl( id ) }
							aria-current={ id === current ? 'page' : undefined }
							onClick={ ( event ) => open( event, id ) }
							className={ cn(
								'sc:flex sc:min-h-11 sc:w-full sc:items-center sc:gap-2 sc:rounded-lg sc:px-3 sc:py-2 sc:text-sm sc:font-medium sc:text-muted-foreground sc:no-underline sc:outline-none sc:hover:bg-accent sc:hover:text-accent-foreground sc:focus-visible:ring-[3px] sc:focus-visible:ring-ring/50',
								id === current &&
									'sc:bg-secondary sc:text-secondary-foreground sc:hover:bg-secondary sc:hover:text-secondary-foreground'
							) }
						>
							{ sectionName( id ) }
							{ changed.includes( id ) && (
								<span className="sc:ml-auto sc:size-2 sc:shrink-0 sc:rounded-full sc:bg-primary">
									<span className="sc:sr-only">
										{ __(
											'(unsaved changes)',
											'sortcapy'
										) }
									</span>
								</span>
							) }
						</a>
					</li>
				) ) }
			</ul>
		</nav>
	);
}
