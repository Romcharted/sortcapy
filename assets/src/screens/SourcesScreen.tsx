/**
 * External dependencies
 */
import { CircleAlert, KeyRound, Loader2 } from 'lucide-react';
import { useEffect } from 'react';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { WithIllustration } from '@/components/brand/Illustration';
import { ScreenTitle } from '@/components/brand/ScreenTitle';
import type { SourceGroup, SourceInfo } from '@/api/sources';
import { useSources } from '@/hooks/useSources';
import { SourceCard } from './sources/SourceCard';

export const SETTINGS_URL = 'admin.php?page=sortcapy-settings';

export function SourcesScreen() {
	const { state, replace } = useSources();
	useGroupAnchor( state.status === 'success' );

	if ( state.status === 'loading' ) {
		return (
			<p className="sc:flex sc:items-center sc:gap-2 sc:py-4 sc:text-muted-foreground">
				<Loader2
					className="sc:size-4 sc:animate-spin"
					aria-hidden="true"
				/>
				{ __( 'Loading sources…', 'sortcapy' ) }
			</p>
		);
	}

	if ( state.status === 'error' ) {
		return (
			<WithIllustration name="api-error" className="sc:my-4 sc:max-w-2xl">
				<Alert variant="destructive">
					<CircleAlert aria-hidden="true" />
					<AlertDescription>{ state.message }</AlertDescription>
				</Alert>
			</WithIllustration>
		);
	}

	const { data } = state;

	return (
		<div className="sc:flex sc:max-w-4xl sc:flex-col sc:gap-6 sc:py-4">
			<header className="sc:flex sc:flex-col sc:gap-1">
				<ScreenTitle>{ __( 'Sources', 'sortcapy' ) }</ScreenTitle>
				<p className="sc:text-muted-foreground">
					{ __(
						'Turn on protection for each place where messages arrive: forms, comments, registrations, forums. Each one has its own categories, routing and confidence thresholds.',
						'sortcapy'
					) }
				</p>
			</header>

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

			{ groupSources( data.sources ).map( ( { group, sources } ) => (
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
		</div>
	);
}

/** Display order of the groups: anti-spam first (lot 17). */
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
 * @param ready
 */
function useGroupAnchor( ready: boolean ) {
	useEffect( () => {
		if ( ! ready ) {
			return;
		}
		const hash = window.location.hash.replace( /^#/, '' );
		if ( ! GROUPS.includes( hash as SourceGroup ) ) {
			return;
		}
		const section = document.getElementById( hash );
		section?.scrollIntoView( { block: 'start' } );
		document
			.getElementById( `sortcapy-group-${ hash }` )
			?.focus( { preventScroll: true } );
	}, [ ready ] );
}
