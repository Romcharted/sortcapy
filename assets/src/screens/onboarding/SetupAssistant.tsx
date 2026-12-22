/**
 * External dependencies
 */
import { useEffect, useRef, useState } from 'react';
import { CircleAlert, ExternalLink, Loader2 } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { finishOnboarding } from '@/api/onboarding';
import {
	deleteKey,
	isAccountId,
	keyProvider,
	saveSettings,
	testKey,
	type KeyTestResult,
	type ProviderId,
	type Settings,
	type SettingsUpdate,
} from '@/api/settings';
import { Illustration } from '@/components/brand/Illustration';
import { ScreenTitle } from '@/components/brand/ScreenTitle';
import { Stepper } from '@/components/Stepper';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { useSettings } from '@/hooks/useSettings';
import { useSources } from '@/hooks/useSources';
import { errorMessage } from '@/lib/errors';
import { page } from '@/lib/page';
import { AccountField } from '../settings/AccountField';
import { ApiKeyField } from '../settings/ApiKeyField';
import { ModelPicker } from '../settings/ModelPicker';
import { zeroDataRetentionOption } from '../settings/PrivacyOptions';
import { ProviderPicker } from '../settings/ProviderPicker';
import { TestResult } from '../settings/TestResult';
import { CostStep } from './CostStep';
import { keyGuide } from './keyGuide';

const SOURCES_URL = 'admin.php?page=sortcapy-sources';

type Step = 'welcome' | 'provider' | 'guide' | 'key' | 'cost' | 'done';
const STEPS: Step[] = [ 'welcome', 'provider', 'guide', 'key', 'cost', 'done' ];

function stepNames(): string[] {
	return [
		__( 'Welcome', 'sortcapy' ),
		__( 'Provider', 'sortcapy' ),
		__( 'Get a key', 'sortcapy' ),
		__( 'Test the key', 'sortcapy' ),
		__( 'Monthly cost', 'sortcapy' ),
		__( 'Done', 'sortcapy' ),
	];
}

/**
 * The first-run setup assistant: what SortCapy does, a provider, how to get
 * a key, a real test of that key, the monthly cost for this site, done. It
 * lives in the page (no dialog), so the keyboard order is the reading
 * order; each step moves the focus to its heading.
 *
 * @param root0         Props.
 * @param root0.onClose Called when the assistant ends (finished or skipped).
 */
export function SetupAssistant( {
	onClose,
}: {
	onClose: ( status: 'done' | 'skipped' ) => void;
} ) {
	const { state, replace } = useSettings();
	const [ index, setIndex ] = useState( 0 );
	const heading = useRef< HTMLHeadingElement >( null );
	const first = useRef( true );
	const step = STEPS[ index ];

	useEffect( () => {
		// Not on the first render: the page has just loaded.
		if ( first.current ) {
			first.current = false;
			return;
		}
		heading.current?.focus();
	}, [ index ] );

	const go = ( next: Step ) => setIndex( STEPS.indexOf( next ) );

	return (
		<section
			className="sc:flex sc:max-w-3xl sc:flex-col sc:gap-6 sc:py-4"
			aria-labelledby="sortcapy-setup-title"
			data-testid="sortcapy-setup"
		>
			<header className="sc:flex sc:flex-col sc:gap-3">
				<ScreenTitle>
					<span id="sortcapy-setup-title">
						{ __( 'Set up SortCapy', 'sortcapy' ) }
					</span>
				</ScreenTitle>
				<Stepper
					steps={ stepNames() }
					current={ index }
					label={ __( 'Setup steps', 'sortcapy' ) }
				/>
			</header>

			<Card>
				<CardContent className="sc:flex sc:flex-col sc:gap-5 sc:pt-6">
					<h2
						ref={ heading }
						tabIndex={ -1 }
						className="sc:text-lg sc:font-semibold sc:outline-none"
						data-testid="sortcapy-setup-heading"
					>
						{ stepNames()[ index ] }
					</h2>

					{ step === 'welcome' && (
						<WelcomeStep
							onStart={ () => go( 'provider' ) }
							onClose={ onClose }
						/>
					) }

					{ step !== 'welcome' &&
						step !== 'done' &&
						state.status === 'loading' && (
							<p className="sc:flex sc:items-center sc:gap-2 sc:text-muted-foreground">
								<Loader2
									className="sc:size-4 sc:animate-spin"
									aria-hidden="true"
								/>
								{ __( 'Loading settings…', 'sortcapy' ) }
							</p>
						) }
					{ step !== 'welcome' && state.status === 'error' && (
						<Alert variant="destructive">
							<CircleAlert aria-hidden="true" />
							<AlertDescription>
								{ state.message }
							</AlertDescription>
						</Alert>
					) }

					{ state.status === 'success' && (
						<>
							{ step === 'provider' && (
								<ProviderStep
									settings={ state.settings }
									onSaved={ replace }
									onBack={ () => go( 'welcome' ) }
									onNext={ () => go( 'guide' ) }
								/>
							) }
							{ step === 'guide' && (
								<GuideStep
									settings={ state.settings }
									onBack={ () => go( 'provider' ) }
									onNext={ () => go( 'key' ) }
								/>
							) }
							{ step === 'key' && (
								<KeyStep
									settings={ state.settings }
									onSaved={ replace }
									onBack={ () => go( 'guide' ) }
									onNext={ () => go( 'cost' ) }
								/>
							) }
							{ step === 'cost' && (
								<CostStep
									onBack={ () => go( 'key' ) }
									onNext={ () => {
										go( 'done' );
										void finishOnboarding( 'done' );
									} }
								/>
							) }
						</>
					) }

					{ step === 'done' && (
						<DoneStep onClose={ () => onClose( 'done' ) } />
					) }
				</CardContent>
			</Card>
		</section>
	);
}

function Nav( {
	onBack,
	onNext,
	nextLabel,
	nextDisabled = false,
	busy = false,
}: {
	onBack?: () => void;
	onNext: () => void;
	nextLabel?: string;
	nextDisabled?: boolean;
	busy?: boolean;
} ) {
	return (
		<div className="sc:flex sc:flex-wrap sc:items-center sc:gap-3">
			<Button
				type="button"
				onClick={ onNext }
				disabled={ nextDisabled || busy }
				data-testid="sortcapy-setup-next"
			>
				{ busy && (
					<Loader2 className="sc:animate-spin" aria-hidden="true" />
				) }
				{ nextLabel ?? __( 'Continue', 'sortcapy' ) }
			</Button>
			{ onBack && (
				<Button type="button" variant="ghost" onClick={ onBack }>
					{ __( 'Back', 'sortcapy' ) }
				</Button>
			) }
		</div>
	);
}

function WelcomeStep( {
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
		} finally {
			onClose( 'skipped' );
		}
	};

	return (
		<>
			<div className="sc:flex sc:items-start sc:gap-6">
				<div className="sc:flex sc:flex-col sc:gap-3">
					<p>
						{ __(
							'SortCapy keeps spam out of your forms and comments, and sorts every genuine message so it reaches the right person: quote requests, support, or the categories you add.',
							'sortcapy'
						) }
					</p>
					<p>
						{ __(
							'You bring your own API key: a decision costs a few thousandths of a cent, only the text is sent, and nothing leaves your site until you turn a source on.',
							'sortcapy'
						) }
					</p>
				</div>
				<Illustration
					name="welcome"
					className="sc:hidden sc:size-32 sc:shrink-0 sc:sm:block"
				/>
			</div>
			<div className="sc:flex sc:flex-wrap sc:items-center sc:gap-3">
				<Button
					type="button"
					onClick={ onStart }
					disabled={ busy !== null }
					data-testid="sortcapy-setup-start"
				>
					{ __( 'Set up SortCapy', 'sortcapy' ) }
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
					{ __( 'Explore the demo first', 'sortcapy' ) }
				</Button>
				<Button
					type="button"
					variant="ghost"
					onClick={ () => void skip() }
					disabled={ busy !== null }
				>
					{ __( 'Skip for now', 'sortcapy' ) }
				</Button>
			</div>
			<p className="sc:text-sm sc:text-muted-foreground">
				{ __(
					'The demo shows sample data and simulated results, without a key and without changing anything on your site.',
					'sortcapy'
				) }
			</p>
			{ error && (
				<Alert variant="destructive">
					<CircleAlert aria-hidden="true" />
					<AlertDescription>{ error }</AlertDescription>
				</Alert>
			) }
		</>
	);
}

function ProviderStep( {
	settings,
	onSaved,
	onBack,
	onNext,
}: {
	settings: Settings;
	onSaved: ( settings: Settings ) => void;
	onBack: () => void;
	onNext: () => void;
} ) {
	const [ provider, setProvider ] = useState< ProviderId >(
		keyProvider( settings )
	);
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState< string | null >( null );

	const next = async () => {
		setBusy( true );
		setError( null );
		try {
			if ( provider !== settings.provider ) {
				onSaved( await saveSettings( { provider } ) );
			}
			onNext();
		} catch ( caught ) {
			setError(
				errorMessage(
					caught,
					__( 'The settings could not be saved.', 'sortcapy' )
				)
			);
		} finally {
			setBusy( false );
		}
	};

	return (
		<>
			<p className="sc:text-muted-foreground">
				{ __(
					'Jev is available from four providers at the same price; Cloudflare also offers its own Clef models, and Google’s Gemini Decision models are available on OpenRouter, Vercel and Google AI Studio. OpenRouter is the quickest to start with: no waiting list, one key.',
					'sortcapy'
				) }
			</p>
			<ProviderPicker
				providers={ settings.providers }
				value={ provider }
				onChange={ setProvider }
			/>
			{ error && (
				<Alert variant="destructive">
					<CircleAlert aria-hidden="true" />
					<AlertDescription>{ error }</AlertDescription>
				</Alert>
			) }
			<Nav onBack={ onBack } onNext={ () => void next() } busy={ busy } />
		</>
	);
}

function GuideStep( {
	settings,
	onBack,
	onNext,
}: {
	settings: Settings;
	onBack: () => void;
	onNext: () => void;
} ) {
	const provider =
		settings.providers.find( ( item ) => item.id === settings.provider ) ??
		settings.providers[ 0 ];
	if ( ! provider ) {
		return null;
	}
	return (
		<>
			<ol className="sc:flex sc:list-decimal sc:flex-col sc:gap-3 sc:pl-6">
				{ keyGuide( provider ).map( ( item ) => (
					<li key={ item.text }>
						<p>{ item.text }</p>
						{ item.link && (
							<a
								href={ item.link.url }
								target="_blank"
								rel="noopener noreferrer"
								className="sc:inline-flex sc:items-center sc:gap-1 sc:text-primary sc:underline sc:underline-offset-4"
							>
								{ item.link.label }
								<ExternalLink
									className="sc:size-3.5"
									aria-hidden="true"
								/>
								<span className="sc:sr-only">
									{ __( '(opens in a new tab)', 'sortcapy' ) }
								</span>
							</a>
						) }
					</li>
				) ) }
			</ol>
			<p className="sc:text-sm sc:text-muted-foreground">
				{ __(
					'Keep the key private: SortCapy stores it encrypted and never shows it again.',
					'sortcapy'
				) }
			</p>
			<Nav
				onBack={ onBack }
				onNext={ onNext }
				nextLabel={ __( 'I have my key', 'sortcapy' ) }
			/>
		</>
	);
}

function KeyStep( {
	settings,
	onSaved,
	onBack,
	onNext,
}: {
	settings: Settings;
	onSaved: ( settings: Settings ) => void;
	onBack: () => void;
	onNext: () => void;
} ) {
	const provider =
		settings.providers.find( ( item ) => item.id === settings.provider ) ??
		settings.providers[ 0 ];
	const [ draft, setDraft ] = useState( '' );
	const [ account, setAccount ] = useState(
		provider?.account.account_id ?? ''
	);
	const [ model, setModel ] = useState( settings.model );
	const [ busy, setBusy ] = useState( false );
	const [ result, setResult ] = useState< KeyTestResult | null >( null );
	const [ error, setError ] = useState< string | null >( null );
	if ( ! provider ) {
		return null;
	}
	const saved = provider.key.has_key && provider.key.status === 'ok';
	// Cloudflare puts the account ID in its URL: it is asked here, unless
	// wp-config.php defines it.
	const editableAccount =
		provider.account.required && ! provider.account.constant_defined;
	const typedAccount = account.trim().toLowerCase();
	const accountChanged =
		editableAccount &&
		typedAccount !== ( provider.account.account_id ?? '' );
	const accountMissing = editableAccount && ! isAccountId( typedAccount );
	const accountSaved =
		! provider.account.required || provider.account.account_id !== null;
	const zdrOption = zeroDataRetentionOption( provider.id );
	const outsideZdr =
		provider.models.find( ( item ) => item.id === model )
			?.zero_data_retention === false;

	// Test first with what was typed, then save it only if the provider
	// accepted it: a wrong key or account ID is never stored.
	const testAndSave = async () => {
		setBusy( true );
		setError( null );
		setResult( null );
		try {
			const typed = draft.trim();
			const tested = await testKey( {
				provider: provider.id,
				...( model !== settings.model ? { model } : {} ),
				...( typed !== '' ? { api_key: typed } : {} ),
				...( accountChanged ? { account_id: typedAccount } : {} ),
			} );
			setResult( tested );
			const update: SettingsUpdate = {
				...( typed !== '' ? { api_key: typed } : {} ),
				...( accountChanged ? { account_id: typedAccount } : {} ),
				...( model !== settings.model ? { model } : {} ),
				// A model outside the gateway's zero data retention routing
				// is saved with that option off (the server refuses both).
				...( zdrOption && outsideZdr
					? { privacy: { [ zdrOption ]: false } }
					: {} ),
			};
			if ( tested.ok && Object.keys( update ).length > 0 ) {
				onSaved( await saveSettings( update ) );
				setDraft( '' );
			}
		} catch ( caught ) {
			setError(
				errorMessage(
					caught,
					__( 'The connection test could not run.', 'sortcapy' )
				)
			);
		} finally {
			setBusy( false );
		}
	};

	return (
		<>
			{ provider.account.required && (
				<AccountField
					provider={ provider }
					value={ account }
					onChange={ setAccount }
				/>
			) }
			<ApiKeyField
				provider={ provider }
				draft={ draft }
				busy={ busy }
				onDraftChange={ setDraft }
				onRemove={ () => {
					setResult( null );
					void deleteKey( provider.id ).then( onSaved );
				} }
			/>
			{ /* Only where the choice matters: two families (Jev, Clef, Gemini Decision). */ }
			{ provider.models.some(
				( item ) => item.family !== provider.models[ 0 ]?.family
			) && (
				<ModelPicker
					provider={ provider }
					value={ model }
					onChange={ setModel }
				/>
			) }
			{ zdrOption && outsideZdr && settings.privacy[ zdrOption ] && (
				<p
					className="sc:text-sm sc:text-muted-foreground"
					data-testid="sortcapy-setup-zdr-off"
				>
					{ sprintf(
						/* translators: %s: provider name. */
						__(
							'%s serves this model outside its zero data retention routing: SortCapy turns that privacy option off when it saves the model. You can change both later in Settings.',
							'sortcapy'
						),
						provider.label
					) }
				</p>
			) }
			<div className="sc:flex sc:flex-wrap sc:items-center sc:gap-3">
				<Button
					type="button"
					variant={ result?.ok ? 'outline' : 'default' }
					onClick={ () => void testAndSave() }
					disabled={
						busy ||
						accountMissing ||
						( draft.trim() === '' && ! saved )
					}
					data-testid="sortcapy-setup-test"
				>
					{ busy && (
						<Loader2
							className="sc:animate-spin"
							aria-hidden="true"
						/>
					) }
					{ __( 'Test and save the key', 'sortcapy' ) }
				</Button>
			</div>
			<div aria-live="polite" className="sc:flex sc:flex-col sc:gap-3">
				{ result && <TestResult result={ result } /> }
				{ error && (
					<Alert variant="destructive">
						<CircleAlert aria-hidden="true" />
						<AlertDescription>{ error }</AlertDescription>
					</Alert>
				) }
			</div>
			<Nav
				onBack={ onBack }
				onNext={ onNext }
				nextDisabled={ ! ( result?.ok && saved && accountSaved ) }
			/>
		</>
	);
}

/**
 * The form plugins found on the site, from the Sources (empty while they
 * load or when they cannot be read: the card then names them all).
 */
function useFormPlugins(): string[] {
	const { state } = useSources();
	if ( state.status !== 'success' ) {
		return [];
	}
	return state.data.sources
		.filter( ( source ) => source.group === 'forms' && source.available )
		.map( ( source ) => source.label );
}

function DoneStep( { onClose }: { onClose: () => void } ) {
	const forms = useFormPlugins();
	const choices = [
		{
			id: 'forms',
			title: __( 'Contact forms', 'sortcapy' ),
			text:
				forms.length > 0
					? sprintf(
							/* translators: %s: form plugins found on the site, e.g. "Contact Form 7, WPForms". */
							__(
								'Stop spam and sort messages by intent. Found on this site: %s.',
								'sortcapy'
							),
							forms.join( ', ' )
						)
					: __(
							'Stop spam and sort messages by intent: Contact Form 7, WPForms, Fluent Forms, Forminator, Ninja Forms and Formidable Forms.',
							'sortcapy'
						),
		},
		{
			id: 'comments',
			title: __( 'Comments', 'sortcapy' ),
			text: __(
				'Stop spam and aggressive comments, and WooCommerce product reviews.',
				'sortcapy'
			),
		},
	];

	return (
		<>
			<div className="sc:flex sc:items-center sc:gap-6">
				<p>
					{ __(
						'SortCapy is connected. Turn on a source to start sorting what arrives: new comments, messages and accounts are checked within seconds.',
						'sortcapy'
					) }
				</p>
				<Illustration
					name="success"
					className="sc:hidden sc:size-32 sc:shrink-0 sc:sm:block"
				/>
			</div>
			<ul className="sc:m-0 sc:grid sc:gap-3 sc:sm:grid-cols-2">
				{ choices.map( ( choice ) => (
					<li key={ choice.id } className="sc:m-0">
						<Card
							className="sc:h-full sc:gap-3 sc:py-4"
							data-testid={ `sortcapy-setup-${ choice.id }` }
						>
							<CardContent className="sc:flex sc:h-full sc:flex-col sc:items-start sc:gap-3 sc:px-4">
								<h3 className="sc:m-0 sc:text-base sc:font-semibold">
									{ choice.title }
								</h3>
								<p className="sc:m-0 sc:grow sc:text-sm sc:text-muted-foreground">
									{ choice.text }
								</p>
								<Button
									type="button"
									onClick={ () =>
										page.go(
											`${ SOURCES_URL }#${ choice.id }`
										)
									}
									aria-label={ sprintf(
										/* translators: %s: kind of source, e.g. Contact forms. */
										__( 'Protect: %s', 'sortcapy' ),
										choice.title
									) }
								>
									{ __( 'Protect', 'sortcapy' ) }
								</Button>
							</CardContent>
						</Card>
					</li>
				) ) }
			</ul>
			<div className="sc:flex sc:flex-wrap sc:items-center sc:gap-3">
				<Button
					type="button"
					variant="outline"
					onClick={ () => page.go( SOURCES_URL ) }
					data-testid="sortcapy-setup-sources"
				>
					{ __( 'Other sources', 'sortcapy' ) }
				</Button>
				<Button type="button" variant="ghost" onClick={ onClose }>
					{ __( 'Go to the dashboard', 'sortcapy' ) }
				</Button>
			</div>
		</>
	);
}
