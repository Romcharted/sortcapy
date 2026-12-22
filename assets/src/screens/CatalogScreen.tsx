/**
 * External dependencies
 */
import { ArrowLeft, Info, Search } from 'lucide-react';
import { useCallback, useEffect, useId, useMemo, useState } from 'react';

/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	fetchCatalog,
	type CatalogEntry,
	type CatalogPermissions,
	type CatalogResponse,
} from '@/api/catalog';
import { WithIllustration } from '@/components/brand/Illustration';
import { LoadError, Loading, Page } from '@/components/Page';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { errorMessage } from '@/lib/errors';
import { EntryCard } from './catalog/EntryCard';
import { InstalledPluginCard } from './catalog/InstalledPluginCard';
import {
	CATALOG_GUIDE_URL,
	CUSTOM_SOURCES_URL,
	ExternalAnchor,
	SOURCE_GUIDE_URL,
	SOURCES_URL,
	SUBMIT_URL,
} from './catalog/links';

type CatalogState =
	| { status: 'loading' }
	| { status: 'error'; message: string }
	| { status: 'success'; data: CatalogResponse };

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
			'Plugin installation is turned off on this site (DISALLOW_FILE_MODS). Add a source plugin the way your site is deployed.',
			'sortcapy'
		);
	}
	if ( permissions.multisite ) {
		return __(
			'Only a network administrator can install plugins on this network. Ask yours to install the source you need.',
			'sortcapy'
		);
	}
	return __(
		'Your account cannot install plugins. Ask an administrator to install the source you need.',
		'sortcapy'
	);
}

/**
 * SortCapy > Catalog: Source plugins by other developers, from
 * WordPress.org. The page contacts nothing by itself: the list ships with
 * SortCapy, and WordPress downloads a plugin only when the user clicks
 * Install (wordpress.org guidelines 7, 8 and 11; docs/catalog.md).
 */
export function CatalogScreen() {
	const [ state, setState ] = useState< CatalogState >( {
		status: 'loading',
	} );

	const reload = useCallback( async () => {
		try {
			const data = await fetchCatalog();
			setState( { status: 'success', data } );
		} catch ( error: unknown ) {
			setState( {
				status: 'error',
				message: errorMessage(
					error,
					__( 'The catalog could not be loaded.', 'sortcapy' )
				),
			} );
		}
	}, [] );

	useEffect( () => {
		void reload();
	}, [ reload ] );

	return (
		<Page
			title={ __( 'Catalog', 'sortcapy' ) }
			description={ __(
				'Integrations made by other developers, published on WordPress.org. Installing one is your choice: nothing is installed or activated for you.',
				'sortcapy'
			) }
			actions={
				<Button asChild variant="outline" size="sm">
					<a href={ SOURCES_URL }>
						<ArrowLeft aria-hidden="true" />
						{ __( 'Back to Integrations', 'sortcapy' ) }
					</a>
				</Button>
			}
		>
			{ state.status === 'loading' && (
				<Loading
					label={ __( 'Loading the catalog…', 'sortcapy' ) }
					rows={ 2 }
				/>
			) }
			{ state.status === 'error' && (
				<LoadError
					title={ __(
						'The catalog could not be loaded',
						'sortcapy'
					) }
					message={ state.message }
					onRetry={ () => {
						setState( { status: 'loading' } );
						void reload();
					} }
				/>
			) }
			{ state.status === 'success' && (
				<CatalogContent data={ state.data } reload={ reload } />
			) }
		</Page>
	);
}

function CatalogContent( {
	data,
	reload,
}: {
	data: CatalogResponse;
	reload: () => Promise< void >;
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
						{ __( 'Installed source plugins', 'sortcapy' ) }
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
					<EmptyCatalog builtIn={ data.built_in } />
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
								{ __( 'Search the catalog', 'sortcapy' ) }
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
									'No source plugin matches this search.',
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
							{ __( 'Wrote a source?', 'sortcapy' ) }{ ' ' }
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
 * The catalog has no entry yet (the case at launch): say so, and point to
 * what already works.
 *
 * @param root0         Props.
 * @param root0.builtIn Number of Sources SortCapy comes with.
 */
function EmptyCatalog( { builtIn }: { builtIn: number } ) {
	return (
		<WithIllustration name="welcome">
			<Alert data-testid="sortcapy-catalog-empty">
				<Info aria-hidden="true" />
				<AlertTitle>
					{ __( 'No source plugin is listed yet', 'sortcapy' ) }
				</AlertTitle>
				<AlertDescription>
					<p>
						{ __(
							'This catalog will list plugins by other developers that add sources to SortCapy. None is published yet. In the meantime:',
							'sortcapy'
						) }
					</p>
					<ul className="sc:m-0 sc:flex sc:list-disc sc:flex-col sc:gap-1 sc:ps-4">
						<li>
							<a
								href={ SOURCES_URL }
								className="sc:font-medium sc:text-primary sc:underline sc:underline-offset-4"
							>
								{ sprintf(
									/* translators: %d: number of sources. */
									_n(
										'SortCapy comes with %d source: turn it on',
										'SortCapy comes with %d sources: turn them on',
										builtIn,
										'sortcapy'
									),
									builtIn
								) }
							</a>
						</li>
						<li>
							<a
								href={ CUSTOM_SOURCES_URL }
								className="sc:font-medium sc:text-primary sc:underline sc:underline-offset-4"
							>
								{ __(
									'Create a custom source for any text your code or an automation tool sends',
									'sortcapy'
								) }
							</a>
						</li>
						<li>
							<ExternalAnchor
								href={ SOURCE_GUIDE_URL }
								testId="sortcapy-catalog-guide"
							>
								{ __(
									'Write your own source plugin',
									'sortcapy'
								) }
							</ExternalAnchor>
						</li>
						<li>
							<ExternalAnchor
								href={ SUBMIT_URL }
								testId="sortcapy-catalog-submit"
							>
								{ __(
									'Submit your source to the catalog',
									'sortcapy'
								) }
							</ExternalAnchor>
						</li>
					</ul>
				</AlertDescription>
			</Alert>
		</WithIllustration>
	);
}
