/**
 * External dependencies
 */
import { useEffect, useMemo, useState } from 'react';
import type { ColumnDef } from '@tanstack/react-table';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	fetchNetworkBulk,
	type NetworkBulkResponse,
	type NetworkRun,
} from '@/api/network';
import { DataTable } from '@/components/DataTable';
import { LoadError, Loading } from '@/components/Page';
import { errorMessage } from '@/lib/errors';
import { formatDateTime, formatNumber } from '@/lib/format';
import { NetworkRunForm } from './NetworkRunForm';
import { NetworkRunPanel, runStateLabel } from './NetworkRunPanel';

type HistoryRow = NetworkBulkResponse[ 'history' ][ number ];

/**
 * Network Admin > SortCapy > Existing content: the same clean-up on several sites, with
 * the total cost before it starts. One network run at a time.
 */
export function NetworkBulkTab() {
	const [ data, setData ] = useState< NetworkBulkResponse | null >( null );
	const [ run, setRun ] = useState< NetworkRun | null >( null );
	const [ error, setError ] = useState< string | null >( null );

	/**
	 * Loads the Sources and the history, and the latest run unless one is
	 * already shown (the run the screen just changed is the freshest).
	 *
	 * @param keepRun Whether to keep the run on screen.
	 */
	const load = ( keepRun = false ) =>
		fetchNetworkBulk()
			.then( ( response ) => {
				setData( response );
				if ( ! keepRun ) {
					setRun( response.latest );
				}
			} )
			.catch( ( failure: unknown ) =>
				setError(
					errorMessage(
						failure,
						__(
							'The network runs could not be loaded.',
							'sortcapy'
						)
					)
				)
			);

	useEffect( () => {
		void load();
	}, [] );

	const labels = useMemo(
		() =>
			new Map(
				( data?.sources ?? [] ).map( ( source ) => [
					source.id,
					source.label,
				] )
			),
		[ data ]
	);

	const columns = useMemo< ColumnDef< HistoryRow >[] >(
		() => [
			{
				accessorKey: 'created_at',
				header: __( 'Created', 'sortcapy' ),
				enableSorting: false,
				cell: ( { row } ) => formatDateTime( row.original.created_at ),
			},
			{
				accessorKey: 'source',
				header: __( 'Integration', 'sortcapy' ),
				enableSorting: false,
				cell: ( { row } ) =>
					labels.get( row.original.source ) ?? row.original.source,
			},
			{
				accessorKey: 'sites',
				meta: { align: 'right' },
				header: __( 'Sites', 'sortcapy' ),
				enableSorting: false,
				cell: ( { row } ) => formatNumber( row.original.sites ),
			},
			{
				accessorKey: 'state',
				header: __( 'State', 'sortcapy' ),
				enableSorting: false,
				cell: ( { row } ) =>
					// The run on screen is fresher than the list.
					runStateLabel(
						run?.id === row.original.id
							? run.state
							: row.original.state
					),
			},
		],
		[ labels, run ]
	);

	if ( error ) {
		return (
			<LoadError
				title={ __(
					'The network runs could not be loaded',
					'sortcapy'
				) }
				message={ error }
				onRetry={ () => {
					setError( null );
					void load();
				} }
			/>
		);
	}
	if ( ! data ) {
		return (
			<Loading label={ __( 'Loading the network runs…', 'sortcapy' ) } />
		);
	}

	const open =
		run !== null && run.state !== 'done' && run.state !== 'cancelled';

	return (
		<div className="sc:flex sc:flex-col sc:gap-6">
			{ run && (
				<NetworkRunPanel
					run={ run }
					onChange={ ( next ) => {
						setRun( next );
						if (
							next.state === 'done' ||
							next.state === 'cancelled'
						) {
							void load( true );
						}
					} }
				/>
			) }

			{ ! open && (
				<NetworkRunForm
					sources={ data.sources }
					maxSites={ data.max_sites }
					onCreated={ ( created ) => {
						setRun( created );
						void load( true );
					} }
				/>
			) }

			{ data.history.length > 0 && (
				<section className="sc:flex sc:flex-col sc:gap-2">
					<h2 className="sc:text-base sc:font-semibold">
						{ __( 'Latest network runs', 'sortcapy' ) }
					</h2>
					<DataTable
						label={ __( 'Latest network runs', 'sortcapy' ) }
						columns={ columns }
						data={ data.history }
						getRowId={ ( row ) => String( row.id ) }
						initialPageSize={ 10 }
					/>
				</section>
			) }
		</div>
	);
}
