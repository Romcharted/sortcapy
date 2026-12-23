/**
 * External dependencies
 */
import { useRef, useState } from 'react';
import { CircleAlert, KeyRound } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { SourceInfo, SourcesResponse } from '@/api/sources';
import { LoadError, Loading, Page } from '@/components/Page';
import { useToast } from '@/components/Toaster';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { useCatalog } from '@/hooks/useCatalog';
import { useSources } from '@/hooks/useSources';
import { setUrlParams, urlParam } from '@/lib/url';
import { CatalogSheet } from './catalog/CatalogSheet';
import { AddMenu } from './sources/AddMenu';
import { CustomSourceDialog } from './sources/CustomSourceDialog';
import { IntegrationList } from './sources/IntegrationList';
import { BackLink, IntegrationPage } from './sources/IntegrationPage';
import { useRoute } from './sources/useRoute';

const SETTINGS_URL = 'admin.php?page=sortcapy-settings';

/**
 * SortCapy > Integrations: the list, or the page of the integration named in
 * the address (`&source=cf7&tab=labels`). `&add=plugin` opens the plugins by
 * other developers (the former Catalog page leads there), `&add=custom` the
 * form of a custom integration.
 *
 * @param props      Props.
 * @param props.demo Demo mode: its banner already offers to add a key.
 */
export function SourcesScreen( { demo = false }: { demo?: boolean } ) {
	const route = useRoute();
	const toast = useToast();
	const { state, reload, replace, add, remove } = useSources();
	const catalog = useCatalog();
	const [ adding, setAdding ] = useState( () => urlParam( 'add' ) );
	const last = useRef( '' );
	if ( route.id ) {
		last.current = route.id;
	}

	const data = state.status === 'success' ? state.data : null;
	const source = data?.sources.find( ( item ) => item.id === route.id );
	const canInstall =
		catalog.state.status === 'success' &&
		catalog.state.data.permissions.can_install;

	const stopAdding = () => {
		setAdding( '' );
		setUrlParams( { add: '' } );
	};
	const deleted = ( id: string ) => {
		if ( route.id ) {
			// Nothing left to save.
			route.blocker.current = null;
			route.open( '' );
		}
		remove( id );
		toast( { title: __( 'Integration deleted', 'sortcapy' ) } );
	};

	if ( source ) {
		return (
			<IntegrationPage
				key={ source.id }
				source={ source }
				tab={ route.tab }
				moved={ route.moved }
				canInstall={ canInstall }
				blocker={ route.blocker }
				onTab={ route.setTab }
				onBack={ () => route.open( '' ) }
				onChange={ replace }
				onDeleted={ deleted }
			/>
		);
	}

	const failed = state.status === 'error' && (
		<LoadError
			title={ __( 'The integrations could not be loaded', 'sortcapy' ) }
			message={ state.message }
			onRetry={ reload }
		/>
	);
	const loading = state.status === 'loading' && (
		<Loading label={ __( 'Loading the integrations…', 'sortcapy' ) } />
	);

	if ( route.id ) {
		return (
			<div className="sc:flex sc:flex-col">
				<BackLink onBack={ () => route.open( '' ) } />
				<Page title={ __( 'Integration', 'sortcapy' ) }>
					{ loading }
					{ failed }
					{ data && (
						<Alert data-testid="sortcapy-integration-unknown">
							<CircleAlert aria-hidden="true" />
							<AlertTitle>
								{ __(
									'This integration does not exist',
									'sortcapy'
								) }
							</AlertTitle>
							<AlertDescription>
								{ __(
									'It was deleted, or the plugin that adds it is not active.',
									'sortcapy'
								) }
							</AlertDescription>
						</Alert>
					) }
				</Page>
			</div>
		);
	}

	return (
		<>
			<Page
				title={ __( 'Integrations', 'sortcapy' ) }
				description={ __(
					'Where SortCapy sorts what arrives on your site: forms, comments, registrations, orders.',
					'sortcapy'
				) }
				actions={
					<AddMenu
						catalog={
							catalog.state.status === 'success'
								? catalog.state.data
								: null
						}
						onCustom={ () => setAdding( 'custom' ) }
						onPlugin={ () => setAdding( 'plugin' ) }
					/>
				}
			>
				{ loading }
				{ failed }
				{ data && (
					<>
						<Notices data={ data } demo={ demo } />
						<IntegrationList
							sources={ data.sources }
							canInstall={ canInstall }
							focus={ route.moved ? last.current : '' }
							onOpen={ route.open }
							onCreate={ () => setAdding( 'custom' ) }
							onChange={ replace }
							onDeleted={ deleted }
						/>
					</>
				) }
			</Page>
			{ adding === 'custom' && (
				<CustomSourceDialog
					source={ null }
					onClose={ stopAdding }
					onSaved={ ( created: SourceInfo ) => {
						add( created );
						setAdding( '' );
						route.open( created.id );
					} }
				/>
			) }
			{ adding === 'plugin' && (
				<CatalogSheet
					state={ catalog.state }
					onReload={ catalog.reload }
					onChanged={ async () => {
						await catalog.reload();
						// A plugin just activated adds its integrations.
						reload();
					} }
					onClose={ stopAdding }
					onCreate={ () => setAdding( 'custom' ) }
				/>
			) }
		</>
	);
}

/**
 * What prevents the integrations from working, above the list.
 *
 * @param props      Props.
 * @param props.data Answer of the server.
 * @param props.demo Whether the demo mode is on.
 */
function Notices( { data, demo }: { data: SourcesResponse; demo: boolean } ) {
	return (
		<>
			{ ! data.has_key && ! demo && (
				<Alert data-testid="sortcapy-sources-no-key">
					<KeyRound aria-hidden="true" />
					<AlertTitle>
						{ __( 'No API key yet', 'sortcapy' ) }
					</AlertTitle>
					<AlertDescription>
						<p>
							{ __(
								'Integrations do nothing until an API key is saved: WordPress keeps moderating as usual.',
								'sortcapy'
							) }{ ' ' }
							<a
								href={ SETTINGS_URL }
								className="sc:font-medium sc:underline"
							>
								{ __( 'Add a key in Settings', 'sortcapy' ) }
							</a>
						</p>
					</AlertDescription>
				</Alert>
			) }
			{ data.rejected.length > 0 && (
				<Alert variant="destructive">
					<CircleAlert aria-hidden="true" />
					<AlertTitle>
						{ __(
							'Some integrations could not be loaded',
							'sortcapy'
						) }
					</AlertTitle>
					<AlertDescription>
						<ul className="sc:list-disc sc:ps-4">
							{ data.rejected.map( ( item ) => (
								<li key={ item.id }>{ item.reason }</li>
							) ) }
						</ul>
					</AlertDescription>
				</Alert>
			) }
		</>
	);
}
