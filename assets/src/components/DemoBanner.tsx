/**
 * External dependencies
 */
import { useState } from 'react';
import { CircleAlert, FlaskConical, Loader2 } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { finishOnboarding } from '@/api/onboarding';
import { saveSettings } from '@/api/settings';
import { Button } from '@/components/ui/button';
import { errorMessage } from '@/lib/errors';
import { page } from '@/lib/page';

/**
 * Shown on every screen while the demo mode is on, so that sample data is
 * never mistaken for real decisions. Leaving the demo reloads the screen,
 * which then talks to the real API again.
 *
 * @param root0           Props.
 * @param root0.canManage Whether the user may change the settings.
 */
export function DemoBanner( { canManage }: { canManage: boolean } ) {
	const [ busy, setBusy ] = useState< 'setup' | 'leave' | null >( null );
	const [ error, setError ] = useState< string | null >( null );

	const leave = async ( setup: boolean ) => {
		setBusy( setup ? 'setup' : 'leave' );
		setError( null );
		try {
			await saveSettings( { demo: false } );
			if ( setup ) {
				await finishOnboarding( 'pending' );
				page.go( 'admin.php?page=sortcapy' );
			} else {
				page.reload();
			}
		} catch ( caught ) {
			setError(
				errorMessage(
					caught,
					__( 'The demo mode could not be turned off.', 'sortcapy' )
				)
			);
			setBusy( null );
		}
	};

	return (
		<div
			className="sc:my-4 sc:flex sc:min-h-11 sc:max-w-6xl sc:flex-wrap sc:items-center sc:gap-x-3 sc:gap-y-2 sc:rounded-lg sc:border sc:border-primary/40 sc:bg-accent sc:px-4 sc:py-1.5 sc:text-sm sc:text-foreground"
			data-testid="sortcapy-demo-banner"
			role="region"
			aria-label={ __( 'Demo mode', 'sortcapy' ) }
		>
			<FlaskConical
				className="sc:size-4 sc:shrink-0 sc:text-primary"
				aria-hidden="true"
			/>
			<p className="sc:min-w-0 sc:flex-1 sc:basis-64">
				<strong className="sc:font-semibold">
					{ __( 'Demo mode: sample data.', 'sortcapy' ) }
				</strong>{ ' ' }
				{ __(
					'Nothing is sent to a provider and nothing on your site changes.',
					'sortcapy'
				) }
			</p>
			{ canManage && (
				<div className="sc:flex sc:flex-wrap sc:gap-2">
					<Button
						type="button"
						size="sm"
						className="sc:max-sm:h-11"
						disabled={ busy !== null }
						onClick={ () => void leave( true ) }
						data-testid="sortcapy-demo-setup"
					>
						{ busy === 'setup' && (
							<Loader2
								className="sc:animate-spin"
								aria-hidden="true"
							/>
						) }
						{ __( 'Add an API key', 'sortcapy' ) }
					</Button>
					<Button
						type="button"
						size="sm"
						className="sc:max-sm:h-11"
						variant="outline"
						disabled={ busy !== null }
						onClick={ () => void leave( false ) }
						data-testid="sortcapy-demo-leave"
					>
						{ busy === 'leave' && (
							<Loader2
								className="sc:animate-spin"
								aria-hidden="true"
							/>
						) }
						{ __( 'Leave the demo', 'sortcapy' ) }
					</Button>
				</div>
			) }
			{ error && (
				<p
					role="alert"
					className="sc:flex sc:basis-full sc:items-center sc:gap-2 sc:text-destructive"
				>
					<CircleAlert className="sc:size-4" aria-hidden="true" />
					{ error }
				</p>
			) }
		</div>
	);
}
