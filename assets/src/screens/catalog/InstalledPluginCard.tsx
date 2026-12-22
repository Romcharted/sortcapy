/**
 * External dependencies
 */
import { CircleAlert, Loader2, Power } from 'lucide-react';
import { useState } from 'react';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	activatePlugin,
	type CatalogPermissions,
	type InstalledPlugin,
} from '@/api/catalog';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
	Card,
	CardAction,
	CardContent,
	CardDescription,
	CardHeader,
	CardTitle,
} from '@/components/ui/card';
import { errorMessage } from '@/lib/errors';
import { stateLabel } from './EntryCard';
import { integrationUrl } from './links';

/**
 * An installed plugin that adds Sources: its Sources and what each one
 * misses, the Sources SortCapy refused, and the plugins it requires that are
 * not active.
 *
 * @param root0             Props.
 * @param root0.item        Plugin.
 * @param root0.permissions What the user may do.
 * @param root0.onChanged   Reloads the catalog after an activation.
 */
export function InstalledPluginCard( {
	item,
	permissions,
	onChanged,
}: {
	item: InstalledPlugin;
	permissions: CatalogPermissions;
	onChanged: () => Promise< void >;
} ) {
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState< string | null >( null );

	const activate = async () => {
		setBusy( true );
		setError( null );
		try {
			await activatePlugin( item.plugin );
			await onChanged();
		} catch ( caught: unknown ) {
			setError(
				errorMessage(
					caught,
					__( 'The plugin could not be activated.', 'sortcapy' )
				)
			);
		} finally {
			setBusy( false );
		}
	};

	const dependencies = item.dependencies.filter(
		( dependency ) => dependency.state !== 'active'
	);
	const slug = item.plugin.split( '/' )[ 0 ];

	return (
		<Card
			data-testid={ `sortcapy-installed-${ slug }` }
			data-state={ item.state }
		>
			<CardHeader>
				<CardTitle className="sc:flex sc:flex-wrap sc:items-center sc:gap-2">
					{ item.name }
					<Badge
						variant={
							item.state === 'active' ? 'default' : 'secondary'
						}
					>
						{ stateLabel( item.state ) }
					</Badge>
				</CardTitle>
				<CardDescription>
					{ item.author
						? sprintf(
								/* translators: 1: plugin version, 2: author. */
								__( 'Version %1$s, by %2$s', 'sortcapy' ),
								item.version,
								item.author
							)
						: sprintf(
								/* translators: %s: plugin version. */
								__( 'Version %s', 'sortcapy' ),
								item.version
							) }
				</CardDescription>
				{ item.state === 'inactive' && permissions.can_activate && (
					<CardAction>
						<Button
							type="button"
							size="sm"
							disabled={ busy }
							onClick={ () => void activate() }
							data-testid="sortcapy-installed-activate"
						>
							{ busy ? (
								<Loader2
									className="sc:animate-spin"
									aria-hidden="true"
								/>
							) : (
								<Power aria-hidden="true" />
							) }
							{ busy
								? __( 'Activating…', 'sortcapy' )
								: __( 'Activate', 'sortcapy' ) }
						</Button>
					</CardAction>
				) }
			</CardHeader>
			<CardContent className="sc:flex sc:flex-col sc:gap-3">
				{ item.state === 'inactive' && (
					<p className="sc:m-0 sc:text-sm sc:text-muted-foreground">
						{ __(
							'Its integrations appear once the plugin is active.',
							'sortcapy'
						) }
					</p>
				) }
				{ item.sources.length > 0 && (
					<div className="sc:flex sc:flex-col sc:gap-1.5">
						<p className="sc:m-0 sc:text-sm sc:font-medium">
							{ __( 'Integrations it adds', 'sortcapy' ) }
						</p>
						<ul className="sc:m-0 sc:flex sc:flex-col sc:gap-1.5 sc:ps-0">
							{ item.sources.map( ( source ) => (
								<li
									key={ source.id }
									className="sc:m-0 sc:flex sc:flex-wrap sc:items-center sc:gap-2 sc:text-sm"
									data-testid={ `sortcapy-installed-source-${ source.id }` }
								>
									<a
										href={ integrationUrl( source.id ) }
										className="sc:font-medium sc:text-primary sc:underline sc:underline-offset-4"
									>
										{ source.label }
									</a>
									{ source.available ? (
										<Badge variant="outline">
											{ __( 'Ready', 'sortcapy' ) }
										</Badge>
									) : (
										source.missing.map( ( missing ) => (
											<Badge
												key={ missing.plugin }
												variant="secondary"
												title={ missing.message }
											>
												{ sprintf(
													/* translators: %s: plugin name. */
													__(
														'Needs %s',
														'sortcapy'
													),
													missing.plugin
												) }
											</Badge>
										) )
									) }
								</li>
							) ) }
						</ul>
					</div>
				) }
				{ item.state === 'active' &&
					item.sources.length === 0 &&
					item.rejected.length === 0 && (
						<p className="sc:m-0 sc:text-sm sc:text-muted-foreground">
							{ __(
								'It declares SortCapy as a requirement but added no integration on this site.',
								'sortcapy'
							) }
						</p>
					) }
				{ dependencies.length > 0 && (
					<p
						className="sc:m-0 sc:text-sm"
						data-testid="sortcapy-installed-dependencies"
					>
						{ sprintf(
							/* translators: %s: comma-separated plugin names. */
							__(
								'Required plugins not active: %s.',
								'sortcapy'
							),
							dependencies
								.map( ( dependency ) =>
									dependency.state === 'not_installed'
										? sprintf(
												/* translators: %s: plugin name. */
												__(
													'%s (not installed)',
													'sortcapy'
												),
												dependency.name
											)
										: dependency.name
								)
								.join( ', ' )
						) }
					</p>
				) }
				{ item.rejected.length > 0 && (
					<Alert
						variant="destructive"
						data-testid="sortcapy-installed-rejected"
					>
						<CircleAlert aria-hidden="true" />
						<AlertTitle>
							{ __(
								'SortCapy could not load some of its integrations',
								'sortcapy'
							) }
						</AlertTitle>
						<AlertDescription>
							<ul className="sc:list-disc sc:ps-4">
								{ item.rejected.map( ( rejected ) => (
									<li key={ rejected.id }>
										{ rejected.reason }
									</li>
								) ) }
							</ul>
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
		</Card>
	);
}
