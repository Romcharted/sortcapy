/**
 * External dependencies
 */
import { useState } from 'react';
import { CircleAlert, Loader2 } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { finishOnboarding } from '@/api/onboarding';
import { saveSettings } from '@/api/settings';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { errorMessage } from '@/lib/errors';
import { page } from '@/lib/page';
import { StepCard } from './StepCard';

/**
 * What SortCapy does and what it needs, then three ways on: set it up, look
 * at the demo (no key needed), or later.
 *
 * @param root0
 * @param root0.onStart
 * @param root0.onClose
 */
export function WelcomeStep( {
	onStart,
	onClose,
}: {
	onStart: () => void;
	onClose: ( status: 'done' | 'skipped' ) => void;
} ) {
	const [ busy, setBusy ] = useState< 'demo' | 'skip' | null >( null );
	const [ error, setError ] = useState< string | null >( null );

	const demo = async () => {
		setBusy( 'demo' );
		setError( null );
		try {
			await saveSettings( { demo: true } );
			await finishOnboarding( 'skipped' );
			page.reload();
		} catch ( caught ) {
			setError(
				errorMessage(
					caught,
					__( 'The demo could not be started.', 'sortcapy' )
				)
			);
			setBusy( null );
		}
	};

	const skip = async () => {
		setBusy( 'skip' );
		try {
			await finishOnboarding( 'skipped' );
		} catch {
			// The assistant only comes back at the next visit.
		}
		onClose( 'skipped' );
	};

	return (
		<StepCard
			title={ __(
				'Less spam, and messages in the right place',
				'sortcapy'
			) }
			description={ __(
				'SortCapy checks what arrives on your site and leaves you the doubtful cases.',
				'sortcapy'
			) }
			illustration="welcome"
		>
			<p className="sc:text-muted-foreground">
				{ __(
					'You need an API key, created at a provider. Sorting a message costs a few thousandths of a cent.',
					'sortcapy'
				) }
			</p>
			<div className="sc:flex sc:flex-wrap sc:items-center sc:gap-3">
				<Button
					type="button"
					onClick={ onStart }
					disabled={ busy !== null }
					data-testid="sortcapy-setup-start"
				>
					{ __( 'Get started', 'sortcapy' ) }
				</Button>
				<Button
					type="button"
					variant="outline"
					onClick={ () => void demo() }
					disabled={ busy !== null }
					data-testid="sortcapy-setup-demo"
				>
					{ busy === 'demo' && (
						<Loader2
							className="sc:animate-spin"
							aria-hidden="true"
						/>
					) }
					{ __( 'See the demo', 'sortcapy' ) }
				</Button>
				<Button
					type="button"
					variant="ghost"
					onClick={ () => void skip() }
					disabled={ busy !== null }
				>
					{ __( 'Later', 'sortcapy' ) }
				</Button>
			</div>
			{ error && (
				<Alert variant="destructive">
					<CircleAlert aria-hidden="true" />
					<AlertDescription>{ error }</AlertDescription>
				</Alert>
			) }
		</StepCard>
	);
}
