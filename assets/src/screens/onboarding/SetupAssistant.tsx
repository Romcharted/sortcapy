/**
 * External dependencies
 */
import { useEffect, useRef, useState } from 'react';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { FoundSource } from '@/api/onboarding';
import { LoadError, Loading, Page } from '@/components/Page';
import { Stepper } from '@/components/Stepper';
import { UsageStatistics } from '@/components/UsageStatistics';
import { useSettings } from '@/hooks/useSettings';
import { ConnectStep } from './ConnectStep';
import { DoneStep } from './DoneStep';
import { ProtectStep } from './ProtectStep';
import { WelcomeStep } from './WelcomeStep';

type Step = 'welcome' | 'connect' | 'protect' | 'done';
const STEPS: Step[] = [ 'welcome', 'connect', 'protect', 'done' ];

function stepNames(): string[] {
	return [
		__( 'Welcome', 'sortcapy' ),
		__( 'Connect', 'sortcapy' ),
		__( 'Protect', 'sortcapy' ),
		__( 'All set', 'sortcapy' ),
	];
}

/**
 * The first-run setup assistant: what SortCapy does, a provider and its key,
 * what to sort, done. At the end the chosen integrations are on. It lives in
 * the page (no dialog), so the keyboard order is the reading order; each
 * step moves the focus to its heading.
 *
 * @param root0         Props.
 * @param root0.onClose Called when the assistant ends (finished or skipped).
 */
export function SetupAssistant( {
	onClose,
}: {
	onClose: ( status: 'done' | 'skipped' ) => void;
} ) {
	const { state, replace, reload } = useSettings();
	const [ step, setStep ] = useState< Step >( 'welcome' );
	const [ protectedSources, setProtectedSources ] = useState< {
		sources: FoundSource[];
		itemNanos: number;
	} >( { sources: [], itemNanos: 0 } );
	const container = useRef< HTMLDivElement >( null );
	const first = useRef( true );

	useEffect( () => {
		// Not on the first render: the page has just loaded.
		if ( first.current ) {
			first.current = false;
			return;
		}
		container.current
			?.querySelector< HTMLElement >( '[data-step-heading]' )
			?.focus();
	}, [ step ] );

	return (
		<Page title={ __( 'Set up SortCapy', 'sortcapy' ) }>
			<div
				ref={ container }
				className="sc:flex sc:max-w-3xl sc:flex-col sc:gap-6"
				data-testid="sortcapy-setup"
			>
				<Stepper
					steps={ stepNames() }
					current={ STEPS.indexOf( step ) }
					label={ __( 'Setup steps', 'sortcapy' ) }
				/>

				{ step === 'welcome' && (
					<>
						<WelcomeStep
							onStart={ () => setStep( 'connect' ) }
							onClose={ onClose }
						/>
						<UsageStatistics />
					</>
				) }

				{ step === 'connect' && state.status === 'loading' && (
					<Loading
						label={ __( 'Loading settings…', 'sortcapy' ) }
						rows={ 1 }
						className="sc:h-72"
					/>
				) }
				{ step === 'connect' && state.status === 'error' && (
					<LoadError
						title={ __(
							'The settings could not be loaded',
							'sortcapy'
						) }
						message={ state.message }
						onRetry={ reload }
					/>
				) }
				{ step === 'connect' && state.status === 'success' && (
					<ConnectStep
						settings={ state.settings }
						onSaved={ replace }
						onBack={ () => setStep( 'welcome' ) }
						onNext={ () => setStep( 'protect' ) }
					/>
				) }

				{ step === 'protect' && (
					<ProtectStep
						onBack={ () => setStep( 'connect' ) }
						onDone={ ( sources, itemNanos ) => {
							setProtectedSources( { sources, itemNanos } );
							setStep( 'done' );
						} }
					/>
				) }

				{ step === 'done' && (
					<DoneStep
						{ ...protectedSources }
						onClose={ () => onClose( 'done' ) }
					/>
				) }
			</div>
		</Page>
	);
}
