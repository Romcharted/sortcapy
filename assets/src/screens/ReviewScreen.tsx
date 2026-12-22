/**
 * External dependencies
 */
import { useCallback, useState } from 'react';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { Page } from '@/components/Page';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { formatNumber } from '@/lib/format';
import { setReviewCount } from '@/lib/menuBadge';
import { setUrlParams, urlParam } from '@/lib/url';
import { HistoryTab } from './review/HistoryTab';
import { QueueTab } from './review/QueueTab';

const TABS = [ 'queue', 'blocked', 'history' ] as const;
type Tab = ( typeof TABS )[ number ];

function description( tab: Tab ): string {
	if ( tab === 'blocked' ) {
		return __(
			'SortCapy blocked these items on its own. Bring back the ones that are not spam.',
			'sortcapy'
		);
	}
	if ( tab === 'history' ) {
		return __(
			'Everything SortCapy sorted, and why. Open an item to see its details or to correct it.',
			'sortcapy'
		);
	}
	return __(
		'SortCapy hesitates on these items: tell it what they are.',
		'sortcapy'
	);
}

/**
 * SortCapy > To review: what waits for a person, the spam blocked without
 * asking, and the history. The tab and its filters are in the address, so
 * other pages can link to them.
 */
export function ReviewScreen() {
	const [ tab, setTab ] = useState< Tab >(
		() => TABS.find( ( item ) => item === urlParam( 'tab' ) ) ?? 'queue'
	);
	const [ waiting, setWaiting ] = useState( 0 );
	const onWaiting = useCallback( ( count: number ) => {
		setWaiting( count );
		setReviewCount( count );
	}, [] );

	const open = ( value: string ) => {
		const next = TABS.find( ( item ) => item === value );
		if ( ! next ) {
			return;
		}
		// Each tab has its own filters.
		setUrlParams( {
			tab: next === 'queue' ? '' : next,
			source: '',
			label: '',
			result: '',
			after: '',
			before: '',
		} );
		setTab( next );
	};

	return (
		<Page
			title={ __( 'To review', 'sortcapy' ) }
			description={ description( tab ) }
		>
			<Tabs value={ tab } onValueChange={ open } className="sc:gap-5">
				<TabsList
					variant="line"
					className="sc:w-full sc:justify-start sc:gap-2 sc:border-b sc:p-0 sc:max-sm:h-11"
				>
					<TabsTrigger value="queue" className={ TRIGGER }>
						{ __( 'To review', 'sortcapy' ) }
						{ waiting > 0 && (
							<Badge
								className="sc:bg-warning sc:px-1.5 sc:text-warning-foreground"
								data-testid="sortcapy-waiting"
							>
								{ formatNumber( waiting ) }
							</Badge>
						) }
					</TabsTrigger>
					<TabsTrigger value="blocked" className={ TRIGGER }>
						{ __( 'Blocked spam', 'sortcapy' ) }
					</TabsTrigger>
					<TabsTrigger value="history" className={ TRIGGER }>
						{ __( 'History', 'sortcapy' ) }
					</TabsTrigger>
				</TabsList>
				<TabsContent value="queue">
					<QueueTab
						onWaiting={ onWaiting }
						emptyLink={
							<Button
								size="sm"
								variant="outline"
								onClick={ () => open( 'blocked' ) }
							>
								{ __( 'See the blocked spam', 'sortcapy' ) }
							</Button>
						}
					/>
				</TabsContent>
				<TabsContent value="blocked">
					<QueueTab blocked onWaiting={ onWaiting } />
				</TabsContent>
				<TabsContent value="history">
					<HistoryTab onWaiting={ onWaiting } />
				</TabsContent>
			</Tabs>
		</Page>
	);
}

/** Tabs sized by their text, underlined in the brand colour. */
const TRIGGER =
	'sc:h-full sc:flex-none sc:cursor-pointer sc:bg-transparent sc:px-3 sc:after:bg-primary sc:group-data-[orientation=horizontal]/tabs:after:bottom-[-1px]';
