/**
 * External dependencies
 */
import { CircleAlert, KeyRound, Loader2 } from 'lucide-react';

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
import { useSources } from '@/hooks/useSources';
import { SourceCard } from './sources/SourceCard';

export const SETTINGS_URL = 'admin.php?page=sortcapy-settings';

export function SourcesScreen() {
	const { state, replace } = useSources();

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
						'A source sorts one kind of content as it arrives. Each one has its own categories, actions and confidence thresholds.',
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

			<ul
				className="sc:flex sc:flex-col sc:gap-4"
				aria-label={ __( 'Sources', 'sortcapy' ) }
			>
				{ data.sources.map( ( source ) => (
					<li key={ source.id }>
						<SourceCard source={ source } onChange={ replace } />
					</li>
				) ) }
			</ul>
		</div>
	);
}
