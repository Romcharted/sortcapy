/**
 * External dependencies
 */
import { CircleAlert, KeyRound, Plus, Store } from 'lucide-react';
import { useEffect, useState } from 'react';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { WithIllustration } from '@/components/brand/Illustration';
import type { SourceGroup, SourceInfo, SourcesResponse } from '@/api/sources';
import { LoadError, Loading, Page } from '@/components/Page';
import { Button } from '@/components/ui/button';
import { useSources } from '@/hooks/useSources';
import { CustomSourceDialog } from './sources/CustomSourceDialog';
import { SourceCard } from './sources/SourceCard';

export const SETTINGS_URL = 'admin.php?page=sortcapy-settings';

export const CATALOG_URL = 'admin.php?page=sortcapy-catalog';

export function SourcesScreen() {
	const { state, reload, replace, add, remove } = useSources();

	return (
		<Page
			title={ __( 'Integrations', 'sortcapy' ) }
			description={ __(
				'Where SortCapy sorts what arrives on your site: forms, comments, registrations, orders. Each one has its own categories and actions.',
				'sortcapy'
			) }
			actions={
				<Button
					asChild
					variant="outline"
					size="sm"
					data-testid="sortcapy-catalog-link"
				>
					<a href={ CATALOG_URL }>
						<Store aria-hidden="true" />
						{ __( 'Plugins by other developers', 'sortcapy' ) }
					</a>
				</Button>
			}
		>
			{ state.status === 'loading' && (
				<Loading
					label={ __( 'Loading the integrations…', 'sortcapy' ) }
				/>
			) }
			{ state.status === 'error' && (
				<LoadError
					title={ __(
						'The integrations could not be loaded',
						'sortcapy'
					) }
					message={ state.message }
					onRetry={ reload }
				/>
			) }
			{ state.status === 'success' && (
				<SourcesContent
					data={ state.data }
					replace={ replace }
					add={ add }
					remove={ remove }
				/>
			) }
		</Page>
	);
}

function SourcesContent( {
	data,
	replace,
	add,
	remove,
}: {
	data: SourcesResponse;
	replace: ( source: SourceInfo ) => void;
	add: ( source: SourceInfo ) => void;
	remove: ( id: string ) => void;
} ) {
	const [ creating, setCreating ] = useState( false );
	// A custom Source just created opens its Configure dialog.
	const [ created, setCreated ] = useState< string | null >( null );
	useGroupAnchor();
	const customs = data.sources.filter(
		( source ) => source.group === 'custom'
	);

	return (
		<>
			{ ! data.has_key && (
				<WithIllustration name="api-error">
					<Alert data-testid="sortcapy-sources-no-key">
						<KeyRound aria-hidden="true" />
						<AlertTitle>
							{ __( 'No API key yet', 'sortcapy' ) }
						</AlertTitle>
						<AlertDescription>
							<p>
								{ __(
									'Sources do nothing until an API key is saved: WordPress keeps moderating as usual.',
									'sortcapy'
								) }{ ' ' }
								<a
									href={ SETTINGS_URL }
									className="sc:font-medium sc:underline"
								>
									{ __(
										'Add a key in Settings',
										'sortcapy'
									) }
								</a>
							</p>
						</AlertDescription>
					</Alert>
				</WithIllustration>
			) }

			{ data.rejected.length > 0 && (
				<Alert variant="destructive">
					<CircleAlert aria-hidden="true" />
					<AlertTitle>
						{ __( 'Some sources could not be loaded', 'sortcapy' ) }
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

			{ groupSources(
				data.sources.filter( ( source ) => source.group !== 'custom' )
			).map( ( { group, sources } ) => (
				<section
					key={ group }
					id={ group }
					aria-labelledby={ `sortcapy-group-${ group }` }
					className="sc:flex sc:scroll-mt-12 sc:flex-col sc:gap-3"
					data-testid={ `sortcapy-group-${ group }` }
				>
					<h2
						id={ `sortcapy-group-${ group }` }
						tabIndex={ -1 }
						className="sc:m-0 sc:text-base sc:font-semibold sc:text-foreground"
					>
						{ groupTitle( group ) }
					</h2>
					<ul
						className="sc:m-0 sc:flex sc:flex-col sc:gap-4"
						aria-label={ groupTitle( group ) }
					>
						{ sources.map( ( source ) => (
							<li key={ source.id } className="sc:m-0">
								<SourceCard
									source={ source }
									onChange={ replace }
								/>
							</li>
						) ) }
					</ul>
				</section>
			) ) }

			<section
				id="custom"
				aria-labelledby="sortcapy-group-custom"
				className="sc:flex sc:scroll-mt-12 sc:flex-col sc:gap-3"
				data-testid="sortcapy-group-custom"
			>
				<div className="sc:flex sc:flex-wrap sc:items-center sc:justify-between sc:gap-2">
					<h2
						id="sortcapy-group-custom"
						tabIndex={ -1 }
						className="sc:m-0 sc:text-base sc:font-semibold sc:text-foreground"
					>
						{ groupTitle( 'custom' ) }
					</h2>
					<Button
						type="button"
						size="sm"
						onClick={ () => setCreating( true ) }
						data-testid="sortcapy-new-custom-source"
					>
						<Plus aria-hidden="true" />
						{ __( 'New custom source', 'sortcapy' ) }
					</Button>
				</div>
				<p className="sc:m-0 sc:text-sm sc:text-muted-foreground">
					{ __(
						'Sort any text your code, a form or an automation tool (Zapier, Make, n8n) sends: support tickets, chat messages, reviews from another site. You name the categories, the e-mails, the webhook and the labels.',
						'sortcapy'
					) }
				</p>
				{ customs.length > 0 && (
					<ul
						className="sc:m-0 sc:flex sc:flex-col sc:gap-4"
						aria-label={ groupTitle( 'custom' ) }
					>
						{ customs.map( ( source ) => (
							<li key={ source.id } className="sc:m-0">
								<SourceCard
									source={ source }
									onChange={ replace }
									onDelete={ remove }
									configureOnMount={ created === source.id }
								/>
							</li>
						) ) }
					</ul>
				) }
			</section>

			{ creating && (
				<CustomSourceDialog
					source={ null }
					onClose={ () => setCreating( false ) }
					onSaved={ ( source ) => {
						add( source );
						setCreated( source.id );
						setCreating( false );
					} }
				/>
			) }
		</>
	);
}

/** Display order of the groups: anti-spam first. */
export const GROUPS: SourceGroup[] = [
	'forms',
	'comments',
	'community',
	'more',
];

export function groupTitle( group: SourceGroup ): string {
	const titles: Record< SourceGroup, string > = {
		forms: __( 'Contact forms', 'sortcapy' ),
		comments: __( 'Comments and reviews', 'sortcapy' ),
		community: __( 'Registrations and communities', 'sortcapy' ),
		more: __( 'More sources', 'sortcapy' ),
		custom: __( 'Custom sources', 'sortcapy' ),
	};
	return titles[ group ];
}

/**
 * The Sources by group, in the order of the groups then of the API
 * (registration order); empty groups are left out.
 * @param sources
 */
export function groupSources(
	sources: SourceInfo[]
): Array< { group: SourceGroup; sources: SourceInfo[] } > {
	return GROUPS.map( ( group ) => ( {
		group,
		sources: sources.filter(
			( source ) =>
				( GROUPS.includes( source.group as SourceGroup )
					? source.group
					: 'more' ) === group
		),
	} ) ).filter( ( item ) => item.sources.length > 0 );
}

/**
 * Scrolls to the group named in the URL (#forms, #comments…) once the
 * Sources are on the page: the browser looks for it before they load.
 */
function useGroupAnchor() {
	useEffect( () => {
		const hash = window.location.hash.replace( /^#/, '' );
		if ( ! [ ...GROUPS, 'custom' ].includes( hash ) ) {
			return;
		}
		const section = document.getElementById( hash );
		section?.scrollIntoView( { block: 'start' } );
		document
			.getElementById( `sortcapy-group-${ hash }` )
			?.focus( { preventScroll: true } );
	}, [] );
}
