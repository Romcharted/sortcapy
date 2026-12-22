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
import {
	CONNECTOR,
	deleteKey,
	isAccountId,
	saveSettings,
	testKey,
	type KeyTestResult,
	type ProviderInfo,
	type SelectedProvider,
	type Settings,
} from '@/api/settings';
import { useToast } from '@/components/Toaster';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useSettingsForm } from '@/hooks/useSettingsForm';
import { errorMessage } from '@/lib/errors';
import { formatPricePerMillion } from '@/lib/format';
import { AccountField } from './AccountField';
import { ApiKeyField } from './ApiKeyField';
import { BreakerAlert } from './BreakerAlert';
import {
	accountChanged,
	accountInvalid,
	connectionChanges,
	connectionForm,
	connectionUpdate,
	formProvider,
	parsePrice,
	priceKey,
	withModel,
	type ConnectionForm,
} from './connectionForm';
import { ConnectionStatus, isConnected } from './ConnectionStatus';
import {
	ConnectorDetails,
	ConnectorMissing,
	offersConnector,
} from './ConnectorDetails';
import { Disclosure } from './Disclosure';
import { ModelChoice } from './ModelChoice';
import { NetworkKeyNotice } from './NetworkKeyNotice';
import {
	PrivacyOptions,
	privacyOptionNames,
	zeroDataRetentionOption,
} from './PrivacyOptions';
import { ProviderPicker } from './ProviderPicker';
import { useSavePart } from './Saving';
import { sectionName } from './sections';
import { shadowSummary, ShadowModelForm } from './ShadowModelForm';
import { TestResult } from './TestResult';

type Panel = 'privacy' | 'price' | 'shadow';

/**
 * The options that hold a field, for a link to it.
 *
 * @param field Id of the field.
 */
function panelOfField( field: string ): Panel | null {
	return (
		( [ 'privacy', 'price', 'shadow' ] as const ).find( ( panel ) =>
			field.startsWith( `sortcapy-${ panel }` )
		) ?? null
	);
}

/**
 * The privacy options in a few words.
 *
 * @param form     Form.
 * @param provider Provider.
 */
function privacySummary(
	form: ConnectionForm,
	provider: ProviderInfo
): string {
	const names = privacyOptionNames( provider.id );
	if ( names.length === 0 ) {
		return provider.id === 'google'
			? __( 'Depends on your Google plan', 'sortcapy' )
			: __( 'Set by the provider’s contract', 'sortcapy' );
	}
	const on = names.filter( ( name ) => form.privacy[ name ] ).length;
	return on === 0
		? __( 'No protection on', 'sortcapy' )
		: sprintf(
				/* translators: %d: number of privacy options turned on. */
				_n( '%d protection on', '%d protections on', on, 'sortcapy' ),
				on
			);
}

/**
 * SortCapy > Settings > Connection: who reads the content, with which key
 * and which model. The saved connection comes first, in one line; choosing
 * another one opens under it, and what most people never change stays closed.
 *
 * @param root0
 * @param root0.settings Settings from the server.
 * @param root0.onSaved  Called with the settings returned by a request.
 * @param root0.field    Id of the field a link asked for, or ''.
 */
export function ConnectionSection( {
	settings,
	onSaved,
	field,
}: {
	settings: Settings;
	onSaved: ( settings: Settings ) => void;
	field: string;
} ) {
	const toast = useToast();
	const [ form, setForm ] = useSettingsForm< ConnectionForm >(
		settings,
		connectionForm,
		( current, saved ) => connectionChanges( current, saved ) > 0
	);
	const [ busy, setBusy ] = useState< 'test' | 'remove' | null >( null );
	const [ error, setError ] = useState< string | null >( null );
	const [ result, setResult ] = useState< KeyTestResult | null >( null );
	const [ editing, setEditing ] = useState( false );
	const [ panels, setPanels ] = useState<
		Partial< Record< Panel, boolean > >
	>( () => {
		const asked = panelOfField( field );
		return asked ? { [ asked ]: true } : {};
	} );

	const provider = formProvider( form, settings );
	const byConnector = form.provider === CONNECTOR;
	const model = provider ? form.models[ provider.id ] : '';
	const modelInfo = provider?.models.find( ( item ) => item.id === model );
	const typedPrice = provider
		? ( form.prices[ priceKey( provider.id, model ) ] ?? '' )
		: '';
	const price = parsePrice( typedPrice );
	const changes = connectionChanges( form, settings );

	let problem: string | null = null;
	if ( ! byConnector && provider ) {
		if ( accountInvalid( form, provider ) ) {
			problem = __( 'check the account ID.', 'sortcapy' );
		} else if ( price === null && modelInfo ) {
			problem = __( 'check the price used for estimates.', 'sortcapy' );
		}
	}

	useSavePart( 'connection', {
		name: sectionName( 'connection' ),
		section: 'connection',
		changes,
		problem,
		save: async () => {
			const saved = await saveSettings(
				connectionUpdate( form, settings )
			);
			setForm( connectionForm( saved ) );
			onSaved( saved );
			setEditing( false );
			setError( null );
		},
		reset: () => {
			setForm( connectionForm( settings ) );
			setEditing( false );
			setResult( null );
			setError( null );
		},
	} );

	if ( ! provider ) {
		return null;
	}

	// The network's provider and model, chosen by a network administrator:
	// the site changes them by saving a key of its own.
	const followsNetwork =
		settings.follows_network && form.provider === settings.provider;
	const zdrOption = zeroDataRetentionOption( provider.id );
	const zdrTurnedOff =
		! byConnector &&
		zdrOption !== null &&
		modelInfo !== undefined &&
		! modelInfo.zero_data_retention &&
		settings.privacy[ zdrOption ] &&
		! form.privacy[ zdrOption ];
	const account = form.accounts[ provider.id ].trim();
	const typedKey = form.apiKey.trim();
	const canTest = byConnector
		? settings.connector.available
		: ( typedKey !== '' ||
				( provider.key.has_key && provider.key.status === 'ok' ) ) &&
			( ! provider.account.required ||
				provider.account.account_id !== null ||
				isAccountId( account ) );
	// Changes of the connection itself keep it open, as a missing key does.
	const pending =
		form.provider !== settings.provider ||
		typedKey !== '' ||
		( ! byConnector && accountChanged( form, provider ) );
	const mustEdit = pending || ! isConnected( settings );
	const open = editing || mustEdit;

	const change = (
		update: ( current: ConnectionForm ) => ConnectionForm
	) => {
		setResult( null );
		setForm( update );
	};
	const choose = ( id: SelectedProvider ) =>
		change( ( current ) => ( { ...current, provider: id, apiKey: '' } ) );
	const setPanel = ( panel: Panel ) => ( value: boolean ) =>
		setPanels( ( current ) => ( { ...current, [ panel ]: value } ) );

	const test = async () => {
		if ( busy !== null ) {
			return;
		}
		setBusy( 'test' );
		setResult( null );
		setError( null );
		try {
			setResult(
				await testKey(
					byConnector
						? { provider: CONNECTOR }
						: {
								provider: provider.id,
								model,
								...( typedKey !== ''
									? { api_key: typedKey }
									: {} ),
								...( accountChanged( form, provider ) &&
								isAccountId( account )
									? { account_id: account.toLowerCase() }
									: {} ),
							}
				)
			);
		} catch ( caught ) {
			setError(
				errorMessage(
					caught,
					__( 'The connection test could not run.', 'sortcapy' )
				)
			);
		} finally {
			setBusy( null );
		}
	};

	const remove = async () => {
		setBusy( 'remove' );
		setResult( null );
		setError( null );
		try {
			onSaved( await deleteKey( provider.id ) );
			setEditing( true );
			toast( { title: __( 'Key removed.', 'sortcapy' ) } );
			// The button that had the focus is gone.
			window.setTimeout( () =>
				document.getElementById( 'sortcapy-api-key' )?.focus()
			);
		} catch ( caught ) {
			setError(
				errorMessage(
					caught,
					__( 'The key could not be removed.', 'sortcapy' )
				)
			);
		} finally {
			setBusy( null );
		}
	};

	const testButton = (
		<Button
			type="button"
			variant="outline"
			className="sc:w-fit sc:max-sm:h-11"
			// Not disabled while it runs: it keeps the focus.
			aria-disabled={ busy !== null }
			disabled={ ! canTest }
			onClick={ () => void test() }
		>
			{ busy === 'test' && (
				<Loader2 className="sc:animate-spin" aria-hidden="true" />
			) }
			{ __( 'Test connection', 'sortcapy' ) }
		</Button>
	);

	return (
		<>
			<BreakerAlert breaker={ settings.breaker } />

			<Card>
				<CardContent className="sc:flex sc:flex-col sc:gap-5">
					<ConnectionStatus
						settings={ settings }
						tested={ result?.ok === true && ! pending }
					>
						{ ! open && testButton }
						{ ! mustEdit && (
							<Button
								type="button"
								variant="outline"
								className="sc:max-sm:h-11"
								aria-expanded={ open }
								onClick={ () => setEditing( ! editing ) }
							>
								{ open
									? __( 'Close', 'sortcapy' )
									: __( 'Change…', 'sortcapy' ) }
							</Button>
						) }
					</ConnectionStatus>

					{ settings.follows_network && (
						<NetworkKeyNotice settings={ settings } />
					) }

					{ open && (
						<div className="sc:flex sc:flex-col sc:gap-6 sc:border-t sc:pt-5">
							<div className="sc:flex sc:flex-col sc:gap-3">
								<ProviderPicker
									providers={ settings.providers }
									value={ form.provider }
									onChange={ choose }
									connector={
										offersConnector( settings ) &&
										( settings.connector.available ||
											settings.connector.in_use )
									}
									className="sc:xl:grid-cols-3"
								/>
								{ offersConnector( settings ) &&
									! settings.connector.available &&
									! settings.connector.in_use && (
										<ConnectorMissing
											url={
												settings.connector.settings_url
											}
										/>
									) }
							</div>
							{ ! byConnector && (
								<>
									{ provider.account.required && (
										<AccountField
											provider={ provider }
											value={
												form.accounts[ provider.id ]
											}
											onChange={ ( value ) =>
												change( ( current ) => ( {
													...current,
													accounts: {
														...current.accounts,
														[ provider.id ]: value,
													},
												} ) )
											}
										/>
									) }
									<ApiKeyField
										provider={ provider }
										draft={ form.apiKey }
										busy={ busy !== null }
										onDraftChange={ ( apiKey ) =>
											change( ( current ) => ( {
												...current,
												apiKey,
											} ) )
										}
										onRemove={ () => void remove() }
									/>
								</>
							) }
							<div className="sc:flex sc:flex-wrap sc:items-center sc:gap-3">
								{ testButton }
								{ typedKey !== '' && (
									<span className="sc:text-sm sc:text-muted-foreground">
										{ __(
											'The test uses the key typed above without saving it.',
											'sortcapy'
										) }
									</span>
								) }
							</div>
						</div>
					) }

					<div
						aria-live="polite"
						className="sc:flex sc:flex-col sc:gap-3 sc:empty:hidden"
					>
						{ error && (
							<Alert
								variant="destructive"
								data-testid="sortcapy-settings-notice"
							>
								<CircleAlert aria-hidden="true" />
								<AlertDescription>{ error }</AlertDescription>
							</Alert>
						) }
						{ result && <TestResult result={ result } /> }
					</div>

					{ byConnector && (
						<ConnectorDetails
							settings={ settings }
							actsAlone={ form.actsAlone }
							onChange={ ( actsAlone ) =>
								setForm( ( current ) => ( {
									...current,
									actsAlone,
								} ) )
							}
						/>
					) }
				</CardContent>
			</Card>

			{ ! byConnector && (
				<>
					<Card>
						<CardHeader>
							<CardTitle>{ __( 'Model', 'sortcapy' ) }</CardTitle>
						</CardHeader>
						<CardContent className="sc:flex sc:flex-col sc:gap-4">
							{ followsNetwork ? (
								<p
									className="sc:text-sm sc:text-muted-foreground"
									data-testid="sortcapy-network-model"
								>
									{ sprintf(
										/* translators: %s: model name. */
										__(
											'Model chosen by your network administrator: %s.',
											'sortcapy'
										),
										modelInfo?.label ?? model
									) }
								</p>
							) : (
								<ModelChoice
									provider={ provider }
									value={ model }
									inUse={
										provider.id === settings.provider
											? settings.model
											: null
									}
									onChange={ ( value ) =>
										change( ( current ) =>
											withModel(
												current,
												provider,
												value
											)
										)
									}
								/>
							) }
							{ zdrTurnedOff && modelInfo && (
								<Alert data-testid="sortcapy-zdr-turned-off">
									<CircleAlert aria-hidden="true" />
									<AlertDescription>
										{ sprintf(
											/* translators: 1: model name, 2: provider name. */
											__(
												'%2$s serves %1$s outside its zero data retention routing, so that option is now off under Privacy at the provider. Save to confirm, or choose another model to keep it on.',
												'sortcapy'
											),
											modelInfo.label,
											provider.label
										) }
									</AlertDescription>
								</Alert>
							) }
						</CardContent>
					</Card>

					<Disclosure
						id="sortcapy-privacy"
						title={ __( 'Privacy at the provider', 'sortcapy' ) }
						summary={ privacySummary( form, provider ) }
						// Google's free tier is not allowed everywhere: say it.
						open={ panels.privacy ?? provider.id === 'google' }
						onOpenChange={ setPanel( 'privacy' ) }
					>
						<PrivacyOptions
							provider={ provider }
							model={ modelInfo }
							value={ form.privacy }
							onChange={ ( name, enabled ) =>
								setForm( ( current ) => ( {
									...current,
									privacy: {
										...current.privacy,
										[ name ]: enabled,
									},
								} ) )
							}
						/>
					</Disclosure>

					<Disclosure
						id="sortcapy-price"
						title={ __( 'Price used for estimates', 'sortcapy' ) }
						summary={
							price === null
								? __( 'Check the price', 'sortcapy' )
								: formatPricePerMillion( price )
						}
						open={ panels.price ?? false }
						onOpenChange={ setPanel( 'price' ) }
					>
						<div className="sc:flex sc:flex-col sc:gap-1.5">
							<Label htmlFor="sortcapy-price">
								{ sprintf(
									/* translators: %s: model name. */
									__(
										'Price of %s per million input tokens (USD)',
										'sortcapy'
									),
									modelInfo?.label ?? model
								) }
							</Label>
							<Input
								id="sortcapy-price"
								type="number"
								inputMode="decimal"
								min={ 0 }
								max={ 100 }
								step={ 0.001 }
								className="sc:w-40 sc:max-sm:h-11"
								value={ typedPrice }
								aria-invalid={ price === null }
								aria-describedby="sortcapy-price-help"
								onChange={ ( event ) => {
									const value = event.target.value;
									setForm( ( current ) => ( {
										...current,
										prices: {
											...current.prices,
											[ priceKey( provider.id, model ) ]:
												value,
										},
									} ) );
								} }
							/>
							<p
								id="sortcapy-price-help"
								className="sc:text-sm sc:text-muted-foreground"
							>
								{ __(
									'For the estimate of a job on existing content, and for the cost of a request when the provider does not return one (TypeSafe, Cloudflare and Google do not). Output tokens are free.',
									'sortcapy'
								) }
							</p>
							{ price === null && (
								<p className="sc:text-sm sc:text-destructive">
									{ __(
										'Enter a number between 0 and 100.',
										'sortcapy'
									) }
								</p>
							) }
						</div>
					</Disclosure>
				</>
			) }

			<Disclosure
				id="sortcapy-shadow"
				title={ __( 'Shadow model', 'sortcapy' ) }
				summary={ shadowSummary( settings.shadow ) }
				open={ panels.shadow ?? false }
				onOpenChange={ setPanel( 'shadow' ) }
			>
				<ShadowModelForm
					settings={ settings }
					active={ {
						provider: form.provider,
						model: byConnector ? '' : model,
						privacy: form.privacy,
					} }
					onSaved={ onSaved }
				/>
			</Disclosure>
		</>
	);
}
