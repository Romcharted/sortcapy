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
import { Illustration } from '@/components/brand/Illustration';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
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
		<Alert
			className="sc:my-4 sc:border-primary/40 sc:bg-accent"
			data-testid="sortcapy-demo-banner"
			role="region"
			aria-label={ __( 'Demo mode', 'sortcapy' ) }
		>
			<FlaskConical aria-hidden="true" />
			<AlertTitle>
				{ __( 'Demo mode: sample data', 'sortcapy' ) }
			</AlertTitle>
			<AlertDescription>
				<div className="sc:flex sc:items-center sc:gap-4">
					<div className="sc:flex sc:flex-col sc:gap-3">
						<p>
							{ __(
								'Everything on these screens is sample data with pre-computed results. Nothing is sent to a provider and nothing on your site changes.',
								'sortcapy'
							) }
						</p>
						{ canManage && (
							<div className="sc:flex sc:flex-wrap sc:gap-2">
								<Button
									type="button"
									size="sm"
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
							<p className="sc:flex sc:items-center sc:gap-2 sc:text-destructive">
								<CircleAlert
									className="sc:size-4"
									aria-hidden="true"
								/>
								{ error }
							</p>
						) }
					</div>
					<Illustration
						name="demo"
						className="sc:hidden sc:size-24 sc:shrink-0 sc:md:block"
					/>
				</div>
			</AlertDescription>
		</Alert>
	);
}
