/**
 * External dependencies
 */
import type { MouseEvent } from 'react';

/**
 * WordPress dependencies
 */
import { __, _x, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { SourceInfo } from '@/api/sources';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Switch } from '@/components/ui/switch';
import { cn } from '@/lib/utils';
import { integrationUrl } from '../catalog/links';
import { CustomMenu } from './CustomMenu';
import { initials, installUrl, statusOf, summaryOf } from './integrations';
import { usageText, type UsageBySource } from './usage';
import { useSorting } from './useSorting';

/**
 * Follows a link inside the page, unless the click asks for a new tab.
 *
 * @param event Click.
 * @param go    Opens the target in the page.
 */
export function followInPage(
	event: MouseEvent< HTMLAnchorElement >,
	go: () => void
) {
	if ( event.metaKey || event.ctrlKey || event.shiftKey || event.altKey ) {
		return;
	}
	event.preventDefault();
	go();
}

/**
 * The one fact worth reading: what it did, that it can be turned on, or the
 * plugin it needs.
 *
 * @param source Integration.
 * @param usage  Numbers of the last 30 days, null when unknown.
 */
function factOf( source: SourceInfo, usage: UsageBySource | null ): string {
	const status = statusOf( source );
	if ( status === 'missing' ) {
		return sprintf(
			/* translators: %s: comma-separated plugin names. */
			__( 'Not installed: %s', 'sortcapy' ),
			source.missing.map( ( item ) => item.plugin ).join( ', ' )
		);
	}
	if ( status === 'off' ) {
		return __( 'Off, ready to turn on', 'sortcapy' );
	}
	return usage
		? usageText( usage[ source.id ] )
		: _x( 'On', 'integration', 'sortcapy' );
}

/**
 * One integration of the list, as a card or as a row: its name, one sentence
 * (card only), one fact, the switch and one button.
 *
 * @param props            Props.
 * @param props.source     Integration.
 * @param props.row        Whether it is a row.
 * @param props.usage      Numbers of the last 30 days.
 * @param props.canInstall Whether the user may install plugins.
 * @param props.onOpen     Opens the page of the integration.
 * @param props.onChange   Called with the integration once changed.
 * @param props.onDeleted  Called once a custom integration is deleted.
 */
export function IntegrationItem( {
	source,
	row,
	usage,
	canInstall,
	onOpen,
	onChange,
	onDeleted,
}: {
	source: SourceInfo;
	row: boolean;
	usage: UsageBySource | null;
	canInstall: boolean;
	onOpen: ( id: string ) => void;
	onChange: ( source: SourceInfo ) => void;
	onDeleted: ( id: string ) => void;
} ) {
	const { busy, error, toggle } = useSorting( source, onChange );
	const status = statusOf( source );
	const missing = status === 'missing';
	const [ needed ] = source.missing;

	const tile = (
		<span
			aria-hidden="true"
			className={ cn(
				'sc:flex sc:size-9 sc:shrink-0 sc:items-center sc:justify-center sc:rounded-lg sc:text-xs sc:font-semibold',
				missing
					? 'sc:bg-muted sc:text-muted-foreground'
					: 'sc:bg-secondary sc:text-secondary-foreground'
			) }
		>
			{ initials( source.label ) }
		</span>
	);
	const name = (
		<h2 className="sc:m-0 sc:flex sc:min-w-0 sc:flex-1 sc:flex-wrap sc:items-center sc:gap-x-2 sc:gap-y-1 sc:text-sm sc:leading-snug sc:font-semibold sc:text-foreground">
			{ source.label }
			{ source.custom && (
				<Badge variant="secondary">
					{ __( 'Custom', 'sortcapy' ) }
				</Badge>
			) }
		</h2>
	);
	const toggler = ! missing && (
		<Switch
			checked={ source.enabled }
			disabled={ busy }
			aria-busy={ busy }
			aria-label={ sprintf(
				/* translators: %s: name of an integration. */
				__( 'Sort new items: %s', 'sortcapy' ),
				source.label
			) }
			className="sc:relative sc:max-sm:after:absolute sc:max-sm:after:-inset-2.5 sc:max-sm:after:content-['']"
			onCheckedChange={ toggle }
		/>
	);
	const fact = (
		<p
			className={ cn(
				'sc:m-0 sc:text-xs sc:text-muted-foreground',
				row
					? 'sc:max-sm:order-last sc:max-sm:w-full sc:sm:w-60'
					: 'sc:min-w-0 sc:flex-1'
			) }
			data-testid="sortcapy-integration-fact"
		>
			{ factOf( source, usage ) }
		</p>
	);
	const actions = (
		<div className="sc:flex sc:shrink-0 sc:items-center sc:gap-1">
			{ /* In rows, the facts stay aligned without a menu. */ }
			{ row && ! source.custom && (
				<span className="sc:w-8 sc:max-sm:hidden" />
			) }
			{ source.custom && (
				<CustomMenu
					source={ source }
					onChange={ onChange }
					onDeleted={ onDeleted }
				/>
			) }
			{ ! missing && (
				<Button
					asChild
					variant="outline"
					size="sm"
					className="sc:max-sm:h-11"
				>
					<a
						href={ integrationUrl( source.id ) }
						data-configure={ source.id }
						aria-label={ sprintf(
							/* translators: %s: name of an integration. */
							__( 'Configure %s', 'sortcapy' ),
							source.label
						) }
						onClick={ ( event ) =>
							followInPage( event, () => onOpen( source.id ) )
						}
					>
						{ __( 'Configure', 'sortcapy' ) }
					</a>
				</Button>
			) }
			{ missing && canInstall && needed && (
				<Button
					asChild
					variant="outline"
					size="sm"
					className="sc:max-sm:h-11"
				>
					<a
						href={ installUrl( needed.plugin ) }
						aria-label={ sprintf(
							/* translators: %s: name of a plugin. */
							__( 'Install %s', 'sortcapy' ),
							needed.plugin
						) }
					>
						{ __( 'Install', 'sortcapy' ) }
					</a>
				</Button>
			) }
		</div>
	);
	const failure = error && (
		<p
			role="alert"
			className="sc:m-0 sc:w-full sc:text-xs sc:text-destructive"
		>
			{ error }
		</p>
	);

	if ( row ) {
		return (
			<li
				className="sc:m-0 sc:flex sc:min-h-14 sc:flex-wrap sc:items-center sc:gap-x-3 sc:gap-y-1 sc:border-b sc:px-3.5 sc:py-2 sc:last:border-b-0"
				data-testid={ `sortcapy-source-${ source.id }` }
				data-status={ status }
			>
				{ /* The names stay aligned when there is no switch. */ }
				<span className="sc:flex sc:w-11 sc:shrink-0">{ toggler }</span>
				{ tile }
				{ name }
				{ fact }
				{ actions }
				{ failure }
			</li>
		);
	}
	return (
		<li
			className="sc:m-0 sc:flex sc:flex-col sc:gap-2.5 sc:rounded-xl sc:border sc:bg-card sc:p-4 sc:shadow-sm"
			data-testid={ `sortcapy-source-${ source.id }` }
			data-status={ status }
		>
			<div className="sc:flex sc:items-center sc:gap-3">
				{ tile }
				{ name }
				{ toggler }
			</div>
			<p className="sc:m-0 sc:line-clamp-2 sc:text-sm sc:text-muted-foreground">
				{ summaryOf( source ) }
			</p>
			<div className="sc:mt-auto sc:flex sc:min-h-8 sc:items-center sc:gap-3">
				{ fact }
				{ actions }
			</div>
			{ failure }
		</li>
	);
}
