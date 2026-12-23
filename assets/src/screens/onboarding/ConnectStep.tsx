/**
 * External dependencies
 */
import { useState } from 'react';
import { ChevronDown, CircleAlert, ExternalLink, Loader2 } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	deleteKey,
	isAccountId,
	keyProvider,
	saveSettings,
	testKey,
	type KeyTestResult,
	type ProviderId,
	type ProviderInfo,
	type Settings,
	type SettingsUpdate,
} from '@/api/settings';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';
import { errorMessage } from '@/lib/errors';
import { cn } from '@/lib/utils';
import { AccountField } from '../settings/AccountField';
import { ApiKeyField } from '../settings/ApiKeyField';
import { ModelPicker } from '../settings/ModelPicker';
import { zeroDataRetentionOption } from '../settings/PrivacyOptions';
import { TestResult } from '../settings/TestResult';
import { keyGuide } from './keyGuide';
import { StepCard } from './StepCard';

/** The providers shown first; the others are one click away. */
const FIRST_PROVIDERS: ProviderId[] = [ 'openrouter', 'typesafe', 'google' ];

/**
 * A provider, how to get its key, and the key. One button tests the key
 * for real, saves it if the provider accepted it, and goes on.
 *
 * @param root0
 * @param root0.settings
 * @param root0.onSaved
 * @param root0.onBack
 * @param root0.onNext
 */
export function ConnectStep( {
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
	const [ selected, setSelected ] = useState< ProviderId >(
		keyProvider( settings )
	);
	const provider =
		settings.providers.find( ( item ) => item.id === selected ) ??
		settings.providers[ 0 ];
	if ( ! provider ) {
		return null;
	}
	return (
		<StepCard title={ __( 'Connect a provider', 'sortcapy' ) }>
			<ProviderChoice
				providers={ settings.providers }
				value={ selected }
				onChange={ setSelected }
			/>
			<Guide provider={ provider } />
			<KeyForm
				// What was typed for one provider means nothing to another.
				key={ provider.id }
				settings={ settings }
				provider={ provider }
				onSaved={ onSaved }
				onBack={ onBack }
				onNext={ onNext }
			/>
		</StepCard>
	);
}

function ProviderChoice( {
	providers,
	value,
	onChange,
}: {
	providers: ProviderInfo[];
	value: ProviderId;
	onChange: ( id: ProviderId ) => void;
} ) {
	const [ all, setAll ] = useState( ! FIRST_PROVIDERS.includes( value ) );
	const shown = all
		? providers
		: providers.filter( ( item ) => FIRST_PROVIDERS.includes( item.id ) );
	return (
		<div className="sc:flex sc:flex-wrap sc:items-center sc:gap-2">
			<RadioGroup
				value={ value }
				onValueChange={ ( id ) => onChange( id as ProviderId ) }
				aria-label={ __( 'Provider', 'sortcapy' ) }
				className="sc:flex sc:flex-wrap sc:gap-2"
			>
				{ shown.map( ( item ) => {
					const id = `sortcapy-setup-provider-${ item.id }`;
					return (
						<Label
							key={ item.id }
							htmlFor={ id }
							className={ cn(
								'sc:flex sc:min-h-10 sc:cursor-pointer sc:items-center sc:gap-2 sc:rounded-lg sc:border sc:px-3 sc:py-2 sc:font-medium sc:transition-colors sc:hover:bg-accent/50',
								value === item.id &&
									'sc:border-primary sc:bg-accent/40'
							) }
						>
							<RadioGroupItem id={ id } value={ item.id } />
							{ item.label }
							{ item.id === 'openrouter' && (
								<span className="sc:font-normal sc:text-muted-foreground">
									{ __( '(easiest)', 'sortcapy' ) }
								</span>
							) }
						</Label>
					);
				} ) }
			</RadioGroup>
			{ ! all && providers.length > shown.length && (
				<Button
					type="button"
					variant="ghost"
					onClick={ () => setAll( true ) }
				>
					{ __( 'Other providers', 'sortcapy' ) }
					<ChevronDown aria-hidden="true" />
				</Button>
			) }
		</div>
	);
}

function Guide( { provider }: { provider: ProviderInfo } ) {
	return (
		<ol className="sc:m-0 sc:flex sc:list-decimal sc:flex-col sc:gap-2 sc:pl-6">
			{ keyGuide( provider ).map( ( item ) => (
				<li key={ item.text } className="sc:m-0">
					{ item.text }
					{ item.link && (
						<>
							{ ' ' }
							<a
								href={ item.link.url }
								target="_blank"
								rel="noopener noreferrer"
								className="sc:text-primary sc:underline sc:underline-offset-4"
							>
								{ item.link.label }
								<ExternalLink
									className="sc:ml-1 sc:inline sc:size-3.5 sc:align-[-2px]"
									aria-hidden="true"
								/>
								<span className="sc:sr-only">
									{ __( '(opens in a new tab)', 'sortcapy' ) }
								</span>
							</a>
						</>
					) }
				</li>
			) ) }
		</ol>
	);
}

function KeyForm( {
	settings,
	provider,
	onSaved,
	onBack,
	onNext,
}: {
	settings: Settings;
	provider: ProviderInfo;
	onSaved: ( settings: Settings ) => void;
	onBack: () => void;
	onNext: () => void;
} ) {
	const [ draft, setDraft ] = useState( '' );
	const [ account, setAccount ] = useState(
		provider.account.account_id ?? ''
	);
	const [ model, setModel ] = useState( provider.model );
	const [ choosesModel, setChoosesModel ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const [ result, setResult ] = useState< KeyTestResult | null >( null );
	const [ error, setError ] = useState< string | null >( null );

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
	const zdrOption = zeroDataRetentionOption( provider.id );
	const outsideZdr =
		provider.models.find( ( item ) => item.id === model )
			?.zero_data_retention === false;
	const severalFamilies = provider.models.some(
		( item ) => item.family !== provider.models[ 0 ]?.family
	);

	// Test first with what was typed, then save it only if the provider
	// accepted it: a wrong key or account ID is never stored.
	const connect = async () => {
		setBusy( true );
		setError( null );
		setResult( null );
		try {
			const typed = draft.trim();
			const typedValues = {
				...( model !== provider.model ? { model } : {} ),
				...( typed !== '' ? { api_key: typed } : {} ),
				...( accountChanged ? { account_id: typedAccount } : {} ),
			};
			const tested = await testKey( {
				provider: provider.id,
				...typedValues,
			} );
			if ( ! tested.ok ) {
				setResult( tested );
				return;
			}
			const update: SettingsUpdate = {
				...( provider.id !== settings.provider
					? { provider: provider.id }
					: {} ),
				...typedValues,
				// A model outside the gateway's zero data retention routing
				// is saved with that option off (the server refuses both).
				...( zdrOption && outsideZdr && settings.privacy[ zdrOption ]
					? { privacy: { [ zdrOption ]: false } }
					: {} ),
			};
			if ( Object.keys( update ).length > 0 ) {
				onSaved( await saveSettings( update ) );
			}
			onNext();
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

	const ready =
		! busy && ! accountMissing && ( draft.trim() !== '' || saved );

	return (
		<form
			className="sc:flex sc:flex-col sc:gap-5"
			onSubmit={ ( event ) => {
				event.preventDefault();
				if ( ready ) {
					void connect();
				}
			} }
		>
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
			{ severalFamilies && ! choosesModel && (
				<Button
					type="button"
					variant="link"
					className="sc:self-start sc:px-0"
					onClick={ () => setChoosesModel( true ) }
				>
					{ __( 'Choose another model', 'sortcapy' ) }
				</Button>
			) }
			{ choosesModel && (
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
			<div
				aria-live="polite"
				className="sc:flex sc:flex-col sc:gap-3 sc:empty:-mt-5"
			>
				{ result && <TestResult result={ result } /> }
				{ error && (
					<Alert variant="destructive">
						<CircleAlert aria-hidden="true" />
						<AlertDescription>{ error }</AlertDescription>
					</Alert>
				) }
			</div>
			<div className="sc:flex sc:flex-wrap sc:items-center sc:gap-3">
				<Button
					type="submit"
					disabled={ ! ready }
					data-testid="sortcapy-setup-test"
				>
					{ busy && (
						<Loader2
							className="sc:animate-spin"
							aria-hidden="true"
						/>
					) }
					{ __( 'Test and continue', 'sortcapy' ) }
				</Button>
				<Button type="button" variant="ghost" onClick={ onBack }>
					{ __( 'Back', 'sortcapy' ) }
				</Button>
			</div>
		</form>
	);
}
