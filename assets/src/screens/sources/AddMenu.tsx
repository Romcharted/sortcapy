/**
 * External dependencies
 */
import { ChevronDown, Code2, ExternalLink, Plug, Plus } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { CatalogResponse } from '@/api/catalog';
import { Button } from '@/components/ui/button';
import {
	DropdownMenu,
	DropdownMenuContent,
	DropdownMenuItem,
	DropdownMenuSeparator,
	DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { SOURCE_GUIDE_URL } from '../catalog/links';

/**
 * What the catalog holds, in a few words.
 *
 * @param catalog Catalog, null until it is loaded.
 */
export function catalogHint( catalog: CatalogResponse | null ): string {
	const waiting =
		catalog?.installed.filter( ( item ) => item.state === 'inactive' )
			.length ?? 0;
	if ( waiting > 0 ) {
		return sprintf(
			/* translators: %d: number of plugins. */
			_n(
				'%d installed, to activate',
				'%d installed, to activate',
				waiting,
				'sortcapy'
			),
			waiting
		);
	}
	const listed = catalog?.entries.length ?? 0;
	if ( listed > 0 ) {
		return sprintf(
			/* translators: %d: number of plugins. */
			_n(
				'%d on WordPress.org',
				'%d on WordPress.org',
				listed,
				'sortcapy'
			),
			listed
		);
	}
	return __( 'From WordPress.org', 'sortcapy' );
}

function Entry( { title, hint }: { title: string; hint: string } ) {
	return (
		<span className="sc:flex sc:min-w-0 sc:flex-col">
			<span className="sc:font-medium">{ title }</span>
			<span className="sc:text-xs sc:text-muted-foreground">
				{ hint }
			</span>
		</span>
	);
}

/**
 * The "Add" button: every way to get one more integration.
 *
 * @param props          Props.
 * @param props.catalog  Catalog, null until it is loaded.
 * @param props.onCustom Creates a custom integration.
 * @param props.onPlugin Opens the plugins by other developers.
 */
export function AddMenu( {
	catalog,
	onCustom,
	onPlugin,
}: {
	catalog: CatalogResponse | null;
	onCustom: () => void;
	onPlugin: () => void;
} ) {
	return (
		<DropdownMenu>
			<DropdownMenuTrigger asChild>
				<Button
					type="button"
					className="sc:max-sm:h-11"
					data-testid="sortcapy-add"
				>
					<Plus aria-hidden="true" />
					{ __( 'Add', 'sortcapy' ) }
					<ChevronDown aria-hidden="true" />
				</Button>
			</DropdownMenuTrigger>
			<DropdownMenuContent
				align="end"
				className="sc:w-80 sc:max-w-[calc(100vw-2rem)]"
			>
				<DropdownMenuItem onSelect={ onCustom }>
					<Plus aria-hidden="true" />
					<Entry
						title={ __( 'Custom integration', 'sortcapy' ) }
						hint={ __(
							'Sort a text sent by Zapier, Make, n8n or your code',
							'sortcapy'
						) }
					/>
				</DropdownMenuItem>
				<DropdownMenuItem onSelect={ onPlugin }>
					<Plug aria-hidden="true" />
					<Entry
						title={ __(
							'Plugin by another developer',
							'sortcapy'
						) }
						hint={ catalogHint( catalog ) }
					/>
				</DropdownMenuItem>
				<DropdownMenuSeparator />
				<DropdownMenuItem asChild>
					<a
						href={ SOURCE_GUIDE_URL }
						target="_blank"
						rel="noopener noreferrer"
						className="sc:text-foreground sc:no-underline"
					>
						<Code2 aria-hidden="true" />
						<Entry
							title={ __( 'Write your own', 'sortcapy' ) }
							hint={ __(
								'Developer documentation (opens in a new tab)',
								'sortcapy'
							) }
						/>
						<ExternalLink
							className="sc:ml-auto"
							aria-hidden="true"
						/>
					</a>
				</DropdownMenuItem>
			</DropdownMenuContent>
		</DropdownMenu>
	);
}
