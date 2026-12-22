/**
 * External dependencies
 */
import { ExternalLink } from 'lucide-react';
import type { ReactNode } from 'react';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

const REPOSITORY = 'https://github.com/Romcharted/sortcapy';

/** The Source guide (contract, example plugin). */
export const SOURCE_GUIDE_URL = `${ REPOSITORY }/blob/main/docs/sources.md`;

/** How a Source joins the catalog: conditions and review checklist. */
export const CATALOG_GUIDE_URL = `${ REPOSITORY }/blob/main/docs/catalog.md`;

/** The GitHub issue form of a catalog submission. */
export const SUBMIT_URL = `${ REPOSITORY }/issues/new?template=source-submission.yml`;

export const SOURCES_URL = 'admin.php?page=sortcapy-sources';

/**
 * The page of an integration.
 *
 * @param id Identifier.
 */
export function integrationUrl( id: string ): string {
	return `${ SOURCES_URL }&source=${ encodeURIComponent( id ) }`;
}

/**
 * A link that opens in a new tab and says so to screen readers. Nothing is
 * sent with it: no referrer, no tracking parameter.
 *
 * @param root0          Props.
 * @param root0.href     Address.
 * @param root0.children Link text.
 * @param root0.testId   data-testid.
 */
export function ExternalAnchor( {
	href,
	children,
	testId,
}: {
	href: string;
	children: ReactNode;
	testId?: string;
} ) {
	return (
		<a
			href={ href }
			target="_blank"
			rel="noopener noreferrer"
			data-testid={ testId }
			className="sc:inline-flex sc:items-center sc:gap-1 sc:font-medium sc:text-primary sc:underline sc:underline-offset-4"
		>
			{ children }
			<ExternalLink className="sc:size-3" aria-hidden="true" />
			<span className="sc:sr-only">
				{ __( '(opens in a new tab)', 'sortcapy' ) }
			</span>
		</a>
	);
}
