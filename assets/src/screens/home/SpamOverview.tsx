/**
 * External dependencies
 */
import type { ColumnDef } from '@tanstack/react-table';
import { ShieldCheck } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { CategoryVolume, StatsReport } from '@/api/stats';
import { DataTable } from '@/components/DataTable';
import {
	Card,
	CardContent,
	CardDescription,
	CardHeader,
	CardTitle,
} from '@/components/ui/card';
import { formatNumber } from '@/lib/format';

/**
 * Top of the Overview: the spam stopped over the period, then
 * the messages per Source and category.
 *
 * @param props        Props.
 * @param props.report Statistics.
 */
export function SpamOverview( { report }: { report: StatsReport } ) {
	const spam = report.spam ?? { stopped: 0, held: 0 };
	const rows = ( report.by_category ?? [] ).filter(
		( row ) => row.decisions > 0
	);

	const columns: ColumnDef< CategoryVolume >[] = [
		{ accessorKey: 'source_label', header: __( 'Source', 'sortcapy' ) },
		{ accessorKey: 'label', header: __( 'Category', 'sortcapy' ) },
		{
			accessorKey: 'decisions',
			header: __( 'Messages', 'sortcapy' ),
			meta: { align: 'right' },
			cell: ( { row } ) => (
				<span className="sc:tabular-nums">
					{ formatNumber( row.original.decisions ) }
				</span>
			),
		},
		{
			accessorKey: 'auto',
			header: __( 'Applied automatically', 'sortcapy' ),
			meta: { align: 'right' },
			cell: ( { row } ) => (
				<span className="sc:tabular-nums">
					{ formatNumber( row.original.auto ) }
				</span>
			),
		},
	];

	return (
		<>
			<Card
				className="sc:gap-2 sc:py-5"
				data-testid="sortcapy-spam-stopped"
			>
				<CardHeader className="sc:px-5">
					<CardDescription className="sc:flex sc:items-center sc:gap-2">
						<ShieldCheck
							className="sc:size-4 sc:text-primary"
							aria-hidden="true"
						/>
						{ __( 'Spam stopped', 'sortcapy' ) }
					</CardDescription>
					<CardTitle className="sc:text-4xl sc:tabular-nums">
						{ formatNumber( spam.stopped ) }
					</CardTitle>
				</CardHeader>
				<CardContent className="sc:px-5 sc:text-sm sc:text-muted-foreground">
					{ spam.held > 0
						? sprintf(
								/* translators: %s: number of spam messages waiting for a human. */
								_n(
									'%s more held for review.',
									'%s more held for review.',
									spam.held,
									'sortcapy'
								),
								formatNumber( spam.held )
							)
						: __(
								'Spam and fake accounts blocked automatically over the period.',
								'sortcapy'
							) }
				</CardContent>
			</Card>

			<section
				className="sc:flex sc:flex-col sc:gap-3"
				data-testid="sortcapy-by-category"
			>
				<h2 className="sc:text-lg sc:font-semibold">
					{ __( 'Messages by category', 'sortcapy' ) }
				</h2>
				<DataTable
					label={ __( 'Messages by category', 'sortcapy' ) }
					columns={ columns }
					data={ rows }
					getRowId={ ( row ) => `${ row.source }|${ row.category }` }
					initialPageSize={ 10 }
					emptyMessage={ __(
						'No message sorted in this period.',
						'sortcapy'
					) }
				/>
			</section>
		</>
	);
}
