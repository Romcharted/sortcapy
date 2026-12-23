/**
 * External dependencies
 */
import { useState } from 'react';
import { CircleAlert, Loader2 } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { PER_REQUEST_CHOICES, startJob } from '@/api/jobs';
import type { FoundSource } from '@/api/onboarding';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { errorMessage } from '@/lib/errors';
import { formatNumber } from '@/lib/format';
import { page } from '@/lib/page';
import { centsAbove } from './cost';
import { StepCard } from './StepCard';

const BULK_URL = 'admin.php?page=sortcapy-bulk';
const SOURCES_URL = 'admin.php?page=sortcapy-sources';

/**
 * What is now on, where the doubtful items go, and the comments that were
 * already waiting: sorting them is the first result a person can see.
 *
 * @param root0
 * @param root0.sources   What the assistant turned on.
 * @param root0.itemNanos The most an item costs, in nanodollars.
 * @param root0.onClose   Goes to the overview.
 */
export function DoneStep( {
	sources,
	itemNanos,
	onClose,
}: {
	sources: FoundSource[];
	itemNanos: number;
	onClose: () => void;
} ) {
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState< string | null >( null );
	const waiting =
		sources.find( ( source ) => source.id === 'comments' )?.waiting ?? 0;

	const sortWaiting = async () => {
		setBusy( true );
		setError( null );
		try {
			await startJob(
				{
					source: 'comments',
					status: 'pending',
					after: '',
					before: '',
					unclassified: true,
					per_request: PER_REQUEST_CHOICES[ 0 ],
				},
				null
			);
			page.go( BULK_URL );
		} catch ( caught ) {
			setError(
				errorMessage(
					caught,
					__( 'The job could not be started.', 'sortcapy' )
				)
			);
			setBusy( false );
		}
	};

	if ( sources.length === 0 ) {
		return (
			<StepCard
				title={ __( 'SortCapy is connected', 'sortcapy' ) }
				description={ __(
					'Nothing is sorted yet. Turn on an integration whenever you are ready.',
					'sortcapy'
				) }
				illustration="success"
			>
				<div className="sc:flex sc:flex-wrap sc:items-center sc:gap-3">
					<Button type="button" onClick={ onClose }>
						{ __( 'Overview', 'sortcapy' ) }
					</Button>
					<Button
						type="button"
						variant="outline"
						onClick={ () => page.go( SOURCES_URL ) }
					>
						{ __( 'Integrations', 'sortcapy' ) }
					</Button>
				</div>
			</StepCard>
		);
	}

	return (
		<StepCard
			title={ __( 'Sorting is on', 'sortcapy' ) }
			description={ sprintf(
				/* translators: %s: names of integrations, e.g. "Comments, Contact Form 7". */
				__( 'SortCapy now checks what arrives in: %s.', 'sortcapy' ),
				sources.map( ( source ) => source.label ).join( ', ' )
			) }
			illustration="success"
		>
			<p>
				{ __(
					'Doubtful items wait for you in “To review”, in the SortCapy menu.',
					'sortcapy'
				) }
			</p>
			<div className="sc:flex sc:flex-wrap sc:items-center sc:gap-3">
				{ waiting > 0 && (
					<Button
						type="button"
						disabled={ busy }
						onClick={ () => void sortWaiting() }
						data-testid="sortcapy-setup-waiting"
					>
						{ busy && (
							<Loader2
								className="sc:animate-spin"
								aria-hidden="true"
							/>
						) }
						{ sprintf(
							/* translators: %s: number of comments. */
							_n(
								'Also sort the %s comment waiting',
								'Also sort the %s comments waiting',
								waiting,
								'sortcapy'
							),
							formatNumber( waiting )
						) }
					</Button>
				) }
				<Button
					type="button"
					variant={ waiting > 0 ? 'outline' : 'default' }
					disabled={ busy }
					onClick={ onClose }
				>
					{ __( 'Overview', 'sortcapy' ) }
				</Button>
			</div>
			{ waiting > 0 && itemNanos > 0 && (
				<p className="sc:text-sm sc:text-muted-foreground">
					{ sprintf(
						/* translators: %s: amount in dollars. */
						__(
							'Sorting the comments already waiting costs less than %s.',
							'sortcapy'
						),
						centsAbove( waiting * itemNanos )
					) }
				</p>
			) }
			{ error && (
				<Alert variant="destructive">
					<CircleAlert aria-hidden="true" />
					<AlertDescription>{ error }</AlertDescription>
				</Alert>
			) }
		</StepCard>
	);
}
