/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { Button } from '@/components/ui/button';
import { useSources } from '@/hooks/useSources';
import { formatNumber } from '@/lib/format';
import { INTEGRATIONS_URL, integrationUrl } from './links';
import { Panel, PanelError, PanelLoading, TextLink } from './Panel';

/** Integrations listed before the link to all of them. */
const LISTED = 3;

/**
 * The integrations this site could use but that sort nothing yet.
 *
 * @param root0
 * @param root0.hidden Integrations to leave out: those the sample figures of the demo already show at work.
 */
export function NotProtected( { hidden = [] }: { hidden?: string[] } ) {
	const { state, reload } = useSources();
	const off =
		state.status === 'success'
			? state.data.sources.filter(
					( source ) =>
						source.available &&
						! source.enabled &&
						! hidden.includes( source.id )
				)
			: [];

	return (
		<Panel
			title={ __( 'Not protected yet', 'sortcapy' ) }
			testId="sortcapy-not-protected"
		>
			{ state.status === 'loading' && (
				<PanelLoading
					label={ __( 'Loading the integrations…', 'sortcapy' ) }
				/>
			) }
			{ state.status === 'error' && (
				<PanelError
					title={ __(
						'The integrations could not be loaded.',
						'sortcapy'
					) }
					message={ state.message }
					onRetry={ reload }
				/>
			) }
			{ state.status === 'success' && (
				<p className="sc:text-sm sc:text-muted-foreground">
					{ off.length > 0
						? __( 'Found on this site, not sorted.', 'sortcapy' )
						: __(
								'Everything SortCapy can sort on this site is turned on.',
								'sortcapy'
							) }
				</p>
			) }
			{ off.length > 0 && (
				<ul className="sc:m-0 sc:flex sc:list-none sc:flex-col sc:gap-2 sc:p-0">
					{ off.slice( 0, LISTED ).map( ( source ) => (
						<li
							key={ source.id }
							className="sc:m-0 sc:flex sc:items-center sc:justify-between sc:gap-3"
						>
							<span className="sc:min-w-0 sc:break-words">
								{ source.label }
							</span>
							<Button
								asChild
								size="sm"
								variant="outline"
								className="sc:max-sm:h-11"
							>
								<a
									href={ integrationUrl( source.id ) }
									aria-label={ sprintf(
										/* translators: %s: name of an integration. */
										__( 'Turn on %s', 'sortcapy' ),
										source.label
									) }
								>
									{ __( 'Turn on', 'sortcapy' ) }
								</a>
							</Button>
						</li>
					) ) }
				</ul>
			) }
			{ off.length > LISTED && (
				<TextLink href={ INTEGRATIONS_URL }>
					{ sprintf(
						/* translators: %s: number of integrations. */
						__( 'See all %s', 'sortcapy' ),
						formatNumber( off.length )
					) }
				</TextLink>
			) }
		</Panel>
	);
}
