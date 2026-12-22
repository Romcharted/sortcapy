/**
 * External dependencies
 */
import { CircleAlert, Download, Loader2, Power } from 'lucide-react';
import { useState } from 'react';

/**
 * WordPress dependencies
 */
import { __, _x, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	activatePlugin,
	installPlugin,
	type CatalogEntry,
	type CatalogPermissions,
	type PluginState,
} from '@/api/catalog';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
	Card,
	CardContent,
	CardDescription,
	CardFooter,
	CardHeader,
	CardTitle,
} from '@/components/ui/card';
import { errorMessage } from '@/lib/errors';
import { ExternalAnchor } from './links';

/**
 * Label of an install state.
 *
 * @param state State.
 */
export function stateLabel( state: PluginState ): string {
	if ( state === 'active' ) {
		return _x( 'Active', 'plugin state', 'sortcapy' );
	}
	if ( state === 'inactive' ) {
		return __( 'Installed, inactive', 'sortcapy' );
	}
	return __( 'Not installed', 'sortcapy' );
}

/**
 * One curated plugin. Installing and activating are two separate clicks,
 * through WordPress' own /wp/v2/plugins routes: nothing happens without the
 * user, and nothing is activated for them.
 *
 * @param root0             Props.
 * @param root0.entry       Entry.
 * @param root0.permissions What the user may do.
 * @param root0.apiVersion  Source API version of this site.
 * @param root0.onChanged   Reloads the catalog after an install or activation.
 */
export function EntryCard( {
	entry,
	permissions,
	apiVersion,
	onChanged,
}: {
	entry: CatalogEntry;
	permissions: CatalogPermissions;
	apiVersion: string;
	onChanged: () => Promise< void >;
} ) {
	const [ busy, setBusy ] = useState< 'install' | 'activate' | null >( null );
	const [ error, setError ] = useState< string | null >( null );

	const run = async ( action: 'install' | 'activate' ) => {
		setBusy( action );
		setError( null );
		try {
			if ( action === 'install' ) {
				await installPlugin( entry.slug );
			} else {
				await activatePlugin( entry.plugin );
			}
			await onChanged();
		} catch ( caught: unknown ) {
			setError(
				errorMessage(
					caught,
					action === 'install'
						? __( 'The plugin could not be installed.', 'sortcapy' )
						: __( 'The plugin could not be activated.', 'sortcapy' )
				)
			);
		} finally {
			setBusy( null );
		}
	};

	const missing = entry.integrates_with.filter(
		( integration ) =>
			integration.state === 'not_installed' ||
			integration.state === 'inactive'
	);

	return (
		<Card
			data-testid={ `sortcapy-catalog-entry-${ entry.slug }` }
			data-state={ entry.state }
		>
			<CardHeader>
				<CardTitle className="sc:flex sc:flex-wrap sc:items-center sc:gap-2">
					{ entry.name }
					<Badge
						variant={
							entry.state === 'active' ? 'default' : 'secondary'
						}
					>
						{ stateLabel( entry.state ) }
					</Badge>
				</CardTitle>
				<CardDescription>
					{ sprintf(
						/* translators: %s: author of a plugin. */
						__( 'By %s', 'sortcapy' ),
						entry.author
					) }
				</CardDescription>
			</CardHeader>
			<CardContent className="sc:flex sc:flex-col sc:gap-3">
				<p className="sc:m-0">{ entry.description }</p>
				{ entry.integrates_with.length > 0 && (
					<p className="sc:m-0 sc:flex sc:flex-wrap sc:items-center sc:gap-1.5 sc:text-sm">
						<span className="sc:text-muted-foreground">
							{ __( 'Works with', 'sortcapy' ) }
						</span>
						{ entry.integrates_with.map( ( integration ) => (
							<Badge key={ integration.name } variant="outline">
								{ integration.name }
							</Badge>
						) ) }
					</p>
				) }
				{ missing.length > 0 && (
					<p
						className="sc:m-0 sc:text-sm sc:text-muted-foreground"
						data-testid="sortcapy-catalog-missing"
					>
						{ sprintf(
							/* translators: %s: comma-separated plugin names. */
							__(
								'Needs %s, which is not active on this site.',
								'sortcapy'
							),
							missing
								.map( ( integration ) => integration.name )
								.join( ', ' )
						) }
					</p>
				) }
				{ ! entry.api_ok && (
					<Alert data-testid="sortcapy-catalog-api">
						<CircleAlert aria-hidden="true" />
						<AlertDescription>
							{ sprintf(
								/* translators: 1: required Source API version, 2: version of this site. */
								__(
									'This plugin needs version %1$s of the SortCapy integration API; this site has version %2$s. Update SortCapy first.',
									'sortcapy'
								),
								entry.min_api,
								apiVersion
							) }
						</AlertDescription>
					</Alert>
				) }
				{ error && (
					<Alert variant="destructive" role="alert">
						<CircleAlert aria-hidden="true" />
						<AlertDescription>{ error }</AlertDescription>
					</Alert>
				) }
			</CardContent>
			<CardFooter className="sc:flex sc:flex-wrap sc:items-center sc:gap-3">
				{ entry.state === 'not_installed' &&
					permissions.can_install && (
						<Button
							type="button"
							size="sm"
							disabled={ busy !== null || ! entry.api_ok }
							onClick={ () => void run( 'install' ) }
							data-testid="sortcapy-catalog-install"
						>
							{ busy === 'install' ? (
								<Loader2
									className="sc:animate-spin"
									aria-hidden="true"
								/>
							) : (
								<Download aria-hidden="true" />
							) }
							{ busy === 'install'
								? __( 'Installing…', 'sortcapy' )
								: __( 'Install', 'sortcapy' ) }
						</Button>
					) }
				{ entry.state === 'inactive' && permissions.can_activate && (
					<Button
						type="button"
						size="sm"
						disabled={ busy !== null || ! entry.api_ok }
						onClick={ () => void run( 'activate' ) }
						data-testid="sortcapy-catalog-activate"
					>
						{ busy === 'activate' ? (
							<Loader2
								className="sc:animate-spin"
								aria-hidden="true"
							/>
						) : (
							<Power aria-hidden="true" />
						) }
						{ busy === 'activate'
							? __( 'Activating…', 'sortcapy' )
							: __( 'Activate', 'sortcapy' ) }
					</Button>
				) }
				<ExternalAnchor href={ entry.url }>
					{ __( 'View on WordPress.org', 'sortcapy' ) }
				</ExternalAnchor>
			</CardFooter>
		</Card>
	);
}
