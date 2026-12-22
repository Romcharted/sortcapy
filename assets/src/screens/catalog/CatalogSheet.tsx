/**
 * External dependencies
 */
import { Info, Search } from 'lucide-react';
import { useId, useMemo, useState } from 'react';

/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type {
	CatalogEntry,
	CatalogPermissions,
	CatalogResponse,
} from '@/api/catalog';
import { WithIllustration } from '@/components/brand/Illustration';
import { LoadError, Loading } from '@/components/Page';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
	Sheet,
	SheetContent,
	SheetDescription,
	SheetHeader,
	SheetTitle,
} from '@/components/ui/sheet';
import type { CatalogState } from '@/hooks/useCatalog';
import { EntryCard } from './EntryCard';
import { InstalledPluginCard } from './InstalledPluginCard';
import {
	CATALOG_GUIDE_URL,
	ExternalAnchor,
	SOURCE_GUIDE_URL,
	SUBMIT_URL,
} from './links';

/**
 * Whether an entry matches every word of a search, in its name, slug,
 * description, author, tags or the plugins it works with.
 *
 * @param entry Entry.
 * @param query Search, as typed.
 */
export function matches( entry: CatalogEntry, query: string ): boolean {
	const haystack = [
		entry.name,
		entry.slug,
		entry.description,
		entry.author,
		...entry.tags,
		...entry.integrates_with.map( ( integration ) => integration.name ),
	]
		.join( ' ' )
		.toLocaleLowerCase();
	return query
		.toLocaleLowerCase()
		.split( /\s+/ )
		.filter( ( word ) => word !== '' )
		.every( ( word ) => haystack.includes( word ) );
}

/**
 * Why the user cannot install plugins, or null when they can.
 *
 * @param permissions What the user may do.
 */
export function permissionNote(
	permissions: CatalogPermissions
): string | null {
	if ( permissions.can_install ) {
		return null;
	}
	if ( ! permissions.file_mods_allowed ) {
		return __(
			'Plugin installation is turned off on this site (DISALLOW_FILE_MODS). Add a plugin the way your site is deployed.',
			'sortcapy'
		);
	}
	if ( permissions.multisite ) {
		return __(
			'Only a network administrator can install plugins on this network. Ask yours to install the plugin you need.',
			'sortcapy'
		);
	}
	return __(
		'Your account cannot install plugins. Ask an administrator to install the plugin you need.',
		'sortcapy'
	);
}

/**
 * Integrations by other developers, on the side of the list. SortCapy
 * contacts nothing by itself: the list ships with it, and WordPress downloads
 * a plugin only when the user clicks Install (wordpress.org guidelines 7, 8
 * and 11; docs/catalog.md).
 *
 * @param props           Props.
 * @param props.state     Catalog.
 * @param props.onReload  Loads it again after an error.
 * @param props.onChanged Called after an install or an activation.
 * @param props.onClose   Called when the panel closes.
 * @param props.onCreate  Creates a custom integration instead.
 */
export function CatalogSheet( {
	state,
	onReload,
	onChanged,
	onClose,
	onCreate,
}: {
	state: CatalogState;
	onReload: () => Promise< void >;
	onChanged: () => Promise< void >;
	onClose: () => void;
	onCreate: () => void;
} ) {
	return (
		<Sheet open onOpenChange={ ( open ) => ! open && onClose() }>
			<SheetContent
				className="sc:sm:max-w-xl"
				data-testid="sortcapy-catalog"
			>
				<SheetHeader>
					<SheetTitle>
						{ __( 'Plugins by other developers', 'sortcapy' ) }
					</SheetTitle>
					<SheetDescription>
						{ __(
							'They add integrations to SortCapy and come from WordPress.org. Nothing is installed or activated without your click.',
							'sortcapy'
						) }
					</SheetDescription>
				</SheetHeader>
				{ state.status === 'loading' && (
					<Loading
						label={ __( 'Loading the plugins…', 'sortcapy' ) }
						rows={ 2 }
					/>
				) }
				{ state.status === 'error' && (
					<LoadError
						title={ __(
							'The plugins could not be loaded',
							'sortcapy'
						) }
						message={ state.message }
						onRetry={ () => void onReload() }
					/>
				) }
				{ state.status === 'success' && (
					<CatalogContent
						data={ state.data }
						reload={ onChanged }
						onCreate={ onCreate }
					/>
				) }
			</SheetContent>
		</Sheet>
	);
}

function CatalogContent( {
	data,
	reload,
	onCreate,
}: {
	data: CatalogResponse;
	reload: () => Promise< void >;
	onCreate: () => void;
} ) {
	const [ query, setQuery ] = useState( '' );
	const searchId = useId();
	const shown = useMemo(
		() => data.entries.filter( ( entry ) => matches( entry, query ) ),
		[ data, query ]
	);
	const note = permissionNote( data.permissions );

	return (
		<>
			{ data.installed.length > 0 && (
				<section
					aria-labelledby="sortcapy-catalog-installed"
					className="sc:flex sc:flex-col sc:gap-3"
					data-testid="sortcapy-catalog-installed"
				>
					<h2
						id="sortcapy-catalog-installed"
						className="sc:m-0 sc:text-base sc:font-semibold sc:text-foreground"
					>
						{ __( 'Installed', 'sortcapy' ) }
					</h2>
					<ul className="sc:m-0 sc:flex sc:flex-col sc:gap-4">
						{ data.installed.map( ( item ) => (
							<li key={ item.plugin } className="sc:m-0">
								<InstalledPluginCard
									item={ item }
									permissions={ data.permissions }
									onChanged={ reload }
								/>
							</li>
						) ) }
					</ul>
				</section>
			) }

			<section
				aria-labelledby="sortcapy-catalog-available"
				className="sc:flex sc:flex-col sc:gap-3"
				data-testid="sortcapy-catalog-available"
			>
				<h2
					id="sortcapy-catalog-available"
					className="sc:m-0 sc:text-base sc:font-semibold sc:text-foreground"
				>
					{ __( 'Available on WordPress.org', 'sortcapy' ) }
				</h2>

				{ data.entries.length === 0 ? (
					<EmptyCatalog onCreate={ onCreate } />
				) : (
					<>
						{ note && (
							<Alert data-testid="sortcapy-catalog-permission">
								<Info aria-hidden="true" />
								<AlertDescription>{ note }</AlertDescription>
							</Alert>
						) }
						<div className="sc:flex sc:max-w-md sc:flex-col sc:gap-1.5">
							<Label htmlFor={ searchId }>
								{ __( 'Search a plugin', 'sortcapy' ) }
							</Label>
							<div className="sc:relative">
								<Search
									className="sc:pointer-events-none sc:absolute sc:top-1/2 sc:left-2.5 sc:size-4 sc:-translate-y-1/2 sc:text-muted-foreground"
									aria-hidden="true"
								/>
								<Input
									id={ searchId }
									type="search"
									value={ query }
									onChange={ ( event ) =>
										setQuery( event.target.value )
									}
									placeholder={ __(
										'Name, plugin or feature',
										'sortcapy'
									) }
									className="sc:ps-8"
									data-testid="sortcapy-catalog-search"
								/>
							</div>
						</div>
						<p
							className="sc:m-0 sc:text-sm sc:text-muted-foreground"
							aria-live="polite"
						>
							{ sprintf(
								/* translators: %d: number of plugins shown. */
								_n(
									'%d plugin',
									'%d plugins',
									shown.length,
									'sortcapy'
								),
								shown.length
							) }
						</p>
						{ shown.length === 0 ? (
							<p
								className="sc:m-0"
								data-testid="sortcapy-catalog-no-match"
							>
								{ __(
									'No plugin matches this search.',
									'sortcapy'
								) }
							</p>
						) : (
							<ul className="sc:m-0 sc:flex sc:flex-col sc:gap-4">
								{ shown.map( ( entry ) => (
									<li key={ entry.slug } className="sc:m-0">
										<EntryCard
											entry={ entry }
											permissions={ data.permissions }
											apiVersion={ data.api_version }
											onChanged={ reload }
										/>
									</li>
								) ) }
							</ul>
						) }
						<p className="sc:m-0 sc:text-sm sc:text-muted-foreground">
							{ __( 'Wrote an integration?', 'sortcapy' ) }{ ' ' }
							<ExternalAnchor href={ CATALOG_GUIDE_URL }>
								{ __( 'How to get it listed', 'sortcapy' ) }
							</ExternalAnchor>
						</p>
					</>
				) }
			</section>
		</>
	);
}

/**
 * The catalog has no entry yet (the case at launch): say so, and offer what
 * already works.
 *
 * @param props          Props.
 * @param props.onCreate Creates a custom integration.
 */
function EmptyCatalog( { onCreate }: { onCreate: () => void } ) {
	return (
		<WithIllustration name="welcome">
			<div
				className="sc:flex sc:flex-col sc:items-start sc:gap-3 sc:text-sm"
				data-testid="sortcapy-catalog-empty"
			>
				<p className="sc:m-0">
					{ __(
						'No plugin is listed yet. A custom integration already sorts any text your code or an automation tool sends.',
						'sortcapy'
					) }
				</p>
				<Button
					type="button"
					size="sm"
					variant="outline"
					className="sc:max-sm:h-11"
					onClick={ onCreate }
				>
					{ __( 'Create a custom integration', 'sortcapy' ) }
				</Button>
				<p className="sc:m-0 sc:flex sc:flex-wrap sc:gap-x-4 sc:gap-y-1">
					<ExternalAnchor
						href={ SOURCE_GUIDE_URL }
						testId="sortcapy-catalog-guide"
					>
						{ __( 'Write your own plugin', 'sortcapy' ) }
					</ExternalAnchor>
					<ExternalAnchor
						href={ SUBMIT_URL }
						testId="sortcapy-catalog-submit"
					>
						{ __( 'Submit yours', 'sortcapy' ) }
					</ExternalAnchor>
				</p>
			</div>
		</WithIllustration>
	);
}
