/**
 * External dependencies
 */
import { useMemo, useState } from 'react';
import { CircleAlert, CircleCheck, Loader2 } from 'lucide-react';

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
	type ProviderInfo,
	type Privacy,
	type ProviderId,
	type Settings,
	type SettingsUpdate,
} from '@/api/settings';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { WithIllustration } from '@/components/brand/Illustration';
import { ScreenTitle } from '@/components/brand/ScreenTitle';
import { Button } from '@/components/ui/button';
import {
	Card,
	CardContent,
	CardDescription,
	CardHeader,
	CardTitle,
} from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useSettings } from '@/hooks/useSettings';
import { useSettingsForm } from '@/hooks/useSettingsForm';
import { errorMessage } from '@/lib/errors';
import { AccountField } from './settings/AccountField';
import { ConnectorCard } from './settings/ConnectorCard';
import { ApiKeyField } from './settings/ApiKeyField';
import { DataSettings } from './settings/DataSettings';
import { ShadowModelCard } from './settings/ShadowModelCard';
import { WeeklySummaryCard } from './settings/WeeklySummaryCard';
import { ModelPicker } from './settings/ModelPicker';
import {
	PrivacyOptions,
	zeroDataRetentionOption,
} from './settings/PrivacyOptions';
import { BreakerAlert } from './settings/BreakerAlert';
import { NetworkKeyNotice } from './settings/NetworkKeyNotice';
import { ProviderPicker } from './settings/ProviderPicker';
import { TestResult } from './settings/TestResult';

export type Form = {
	provider: ProviderId;
	models: Record< ProviderId, string >;
	privacy: Privacy;
	/** Prices as typed, per `provider|model`, USD per million input tokens. */
	prices: Record< string, string >;
	/** Account IDs as typed, for providers that need one. */
	accounts: Record< ProviderId, string >;
	/** Typed key, sent once on save or test, then cleared. */
	apiKey: string;
};

type Notice = { kind: 'success' | 'error'; message: string } | null;

/**
 * Key of a model in Form.prices.
 *
 * @param provider Provider.
 * @param model    Model identifier.
 */
function priceKey( provider: ProviderId, model: string ): string {
	return `${ provider }|${ model }`;
}

function formFrom( settings: Settings ): Form {
	const models = {} as Record< ProviderId, string >;
	const accounts = {} as Record< ProviderId, string >;
	const prices: Record< string, string > = {};
	for ( const provider of settings.providers ) {
		models[ provider.id ] = provider.model;
		accounts[ provider.id ] = provider.account.account_id ?? '';
		for ( const model of provider.models ) {
			prices[ priceKey( provider.id, model.id ) ] = String( model.price );
		}
	}
	return {
		provider: keyProvider( settings ),
		models,
		privacy: { ...settings.privacy },
		prices,
		accounts,
		apiKey: '',
	};
}

/**
 * Price saved for a provider's model.
 *
 * @param provider Provider.
 * @param model    Model identifier.
 */
function savedPrice( provider: ProviderInfo, model: string ): number | null {
	return provider.models.find( ( item ) => item.id === model )?.price ?? null;
}

/**
 * Whether the provider's account ID can be edited here and was changed.
 *
 * @param form     Form.
 * @param provider Provider.
 */
function accountChanged( form: Form, provider: ProviderInfo ): boolean {
	return (
		provider.account.required &&
		! provider.account.constant_defined &&
		form.accounts[ provider.id ].trim().toLowerCase() !==
			( provider.account.account_id ?? '' )
	);
}

/**
 * The form after choosing a model: a model the gateway serves outside its
 * zero data retention routing turns that option off, as every request would
 * fail with it (the server refuses the pair too). The owner sees why under
 * Privacy before saving.
 *
 * @param form     Form.
 * @param provider Provider whose model changes.
 * @param model    New model.
 */
export function withModel(
	form: Form,
	provider: ProviderInfo,
	model: string
): Form {
	const next = {
		...form,
		models: { ...form.models, [ provider.id ]: model },
	};
	const option = zeroDataRetentionOption( provider.id );
	const info = provider.models.find( ( item ) => item.id === model );
	if (
		option &&
		info &&
		! info.zero_data_retention &&
		form.privacy[ option ]
	) {
		next.privacy = { ...form.privacy, [ option ]: false };
	}
	return next;
}

/**
 * The form of new settings, on the provider the person is looking at.
 *
 * @param settings Settings from the server.
 * @param current  Form on screen.
 */
function refill( settings: Settings, current?: Form ): Form {
	const form = formFrom( settings );
	return current ? { ...form, provider: current.provider } : form;
}

/**
 * The typed price, if it is a valid one.
 *
 * @param value Typed value.
 */
export function parsePrice( value: string ): number | null {
	const price = Number( value.replace( ',', '.' ) );
	return value.trim() !== '' &&
		Number.isFinite( price ) &&
		price >= 0 &&
		price <= 100
		? price
		: null;
}

function isDirty( form: Form, settings: Settings ): boolean {
	if (
		form.apiKey.trim() !== '' ||
		form.provider !== keyProvider( settings )
	) {
		return true;
	}
	if (
		settings.providers.some(
			( provider ) =>
				form.models[ provider.id ] !== provider.model ||
				accountChanged( form, provider ) ||
				provider.models.some(
					( model ) =>
						parsePrice(
							form.prices[ priceKey( provider.id, model.id ) ] ??
								''
						) !== model.price
				)
		)
	) {
		return true;
	}
	return ( Object.keys( form.privacy ) as Array< keyof Privacy > ).some(
		( name ) => form.privacy[ name ] !== settings.privacy[ name ]
	);
}

export function SettingsScreen() {
	const { state, replace } = useSettings();

	if ( state.status === 'loading' ) {
		return (
			<p className="sc:flex sc:items-center sc:gap-2 sc:py-4 sc:text-muted-foreground">
				<Loader2
					className="sc:size-4 sc:animate-spin"
					aria-hidden="true"
				/>
				{ __( 'Loading settings…', 'sortcapy' ) }
			</p>
		);
	}

	if ( state.status === 'error' ) {
		return (
			<WithIllustration name="api-error" className="sc:my-4 sc:max-w-2xl">
				<Alert variant="destructive">
					<CircleAlert aria-hidden="true" />
					<AlertDescription>{ state.message }</AlertDescription>
				</Alert>
			</WithIllustration>
		);
	}

	return (
		<>
			<SettingsForm settings={ state.settings } onSaved={ replace } />
			<div className="sc:max-w-4xl sc:pb-6">
				<ShadowModelCard
					settings={ state.settings }
					onSaved={ replace }
				/>
			</div>
			<div className="sc:max-w-4xl sc:pb-6">
				<WeeklySummaryCard />
			</div>
			<DataSettings settings={ state.settings } onSaved={ replace } />
		</>
	);
}

function SettingsForm( {
	settings,
	onSaved,
}: {
	settings: Settings;
	onSaved: ( settings: Settings ) => void;
} ) {
	const [ form, setForm ] = useSettingsForm< Form >(
		settings,
		refill,
		isDirty
	);
	const [ busy, setBusy ] = useState< 'save' | 'test' | 'remove' | null >(
		null
	);
	const [ notice, setNotice ] = useState< Notice >( null );
	const [ result, setResult ] = useState< KeyTestResult | null >( null );

	const provider = useMemo(
		() =>
			settings.providers.find( ( item ) => item.id === form.provider ) ??
			settings.providers[ 0 ],
		[ settings, form.provider ]
	);
	if ( ! provider ) {
		return null;
	}

	const model = form.models[ form.provider ];
	const modelInfo = provider.models.find( ( item ) => item.id === model );
	// The network's provider and model, chosen by a network administrator:
	// the site changes them by saving a key of its own.
	const followsNetwork =
		settings.follows_network && form.provider === settings.provider;
	const zdrOption = zeroDataRetentionOption( provider.id );
	const zdrTurnedOff =
		zdrOption !== null &&
		modelInfo !== undefined &&
		! modelInfo.zero_data_retention &&
		settings.privacy[ zdrOption ] &&
		! form.privacy[ zdrOption ];
	const price = form.prices[ priceKey( form.provider, model ) ] ?? '';
	const account = form.accounts[ form.provider ].trim();
	const accountInvalid =
		provider.account.required &&
		! provider.account.constant_defined &&
		account !== '' &&
		! isAccountId( account );
	const dirty = isDirty( form, settings );
	const canTest =
		( form.apiKey.trim() !== '' ||
			( provider.key.has_key && provider.key.status === 'ok' ) ) &&
		( ! provider.account.required ||
			provider.account.account_id !== null ||
			isAccountId( account ) );

	const save = async () => {
		setBusy( 'save' );
		setNotice( null );
		const update: SettingsUpdate = {
			provider: form.provider,
			model,
			privacy: form.privacy,
		};
		const typed = parsePrice( price );
		if ( typed !== null && typed !== savedPrice( provider, model ) ) {
			update.price = typed;
		}
		if ( accountChanged( form, provider ) ) {
			update.account_id = account.toLowerCase();
		}
		if ( form.apiKey.trim() !== '' ) {
			update.api_key = form.apiKey.trim();
		}
		try {
			const saved = await saveSettings( update );
			setForm( ( current ) => refill( saved, current ) );
			onSaved( saved );
			setNotice( {
				kind: 'success',
				message: __( 'Settings saved.', 'sortcapy' ),
			} );
		} catch ( error ) {
			setNotice( {
				kind: 'error',
				message: errorMessage(
					error,
					__( 'The settings could not be saved.', 'sortcapy' )
				),
			} );
		} finally {
			setBusy( null );
		}
	};

	const test = async () => {
		setBusy( 'test' );
		setResult( null );
		try {
			setResult(
				await testKey( {
					provider: form.provider,
					model,
					...( form.apiKey.trim() !== ''
						? { api_key: form.apiKey.trim() }
						: {} ),
					...( accountChanged( form, provider ) &&
					isAccountId( account )
						? { account_id: account.toLowerCase() }
						: {} ),
				} )
			);
		} catch ( error ) {
			setNotice( {
				kind: 'error',
				message: errorMessage(
					error,
					__( 'The connection test could not run.', 'sortcapy' )
				),
			} );
		} finally {
			setBusy( null );
		}
	};

	const remove = async () => {
		setBusy( 'remove' );
		setNotice( null );
		setResult( null );
		try {
			onSaved( await deleteKey( form.provider ) );
			setNotice( {
				kind: 'success',
				message: __( 'Key removed.', 'sortcapy' ),
			} );
		} catch ( error ) {
			setNotice( {
				kind: 'error',
				message: errorMessage(
					error,
					__( 'The key could not be removed.', 'sortcapy' )
				),
			} );
		} finally {
			setBusy( null );
		}
	};

	return (
		<form
			className="sc:flex sc:max-w-4xl sc:flex-col sc:gap-6 sc:py-4"
			onSubmit={ ( event ) => {
				event.preventDefault();
				void save();
			} }
			aria-busy={ busy !== null }
		>
			<header className="sc:flex sc:flex-col sc:gap-1">
				<ScreenTitle>{ __( 'Settings', 'sortcapy' ) }</ScreenTitle>
				<p className="sc:text-muted-foreground">
					{ __(
						'Choose the AI provider that powers SortCapy’s spam checks and sorting. You bring your own API key.',
						'sortcapy'
					) }
				</p>
			</header>

			<BreakerAlert breaker={ settings.breaker } />

			<ConnectorCard settings={ settings } onSaved={ onSaved } />

			<Card>
				<CardHeader>
					<CardTitle>{ __( 'Provider', 'sortcapy' ) }</CardTitle>
					<CardDescription>
						{ __(
							'Jev is available from four providers at the same price; Cloudflare also offers its own Clef models, and Google’s Gemini Decision models are available on OpenRouter, Vercel and Google AI Studio. Compare the models and their prices below.',
							'sortcapy'
						) }
					</CardDescription>
				</CardHeader>
				<CardContent className="sc:flex sc:flex-col sc:gap-4">
					{ settings.follows_network && (
						<NetworkKeyNotice settings={ settings } />
					) }
					<ProviderPicker
						providers={ settings.providers }
						value={ form.provider }
						onChange={ ( id ) => {
							setResult( null );
							setForm( ( current ) => ( {
								...current,
								provider: id,
								apiKey: '',
							} ) );
						} }
					/>
				</CardContent>
			</Card>

			<Card>
				<CardHeader>
					<CardTitle>
						{ __( 'API key and model', 'sortcapy' ) }
					</CardTitle>
				</CardHeader>
				<CardContent className="sc:flex sc:flex-col sc:gap-6">
					{ provider.account.required && (
						<AccountField
							provider={ provider }
							value={ form.accounts[ form.provider ] }
							onChange={ ( value ) =>
								setForm( ( current ) => ( {
									...current,
									accounts: {
										...current.accounts,
										[ current.provider ]: value,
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
							setForm( ( current ) => ( { ...current, apiKey } ) )
						}
						onRemove={ () => void remove() }
					/>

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
						<ModelPicker
							provider={ provider }
							value={ model }
							onChange={ ( value ) =>
								setForm( ( current ) =>
									withModel( current, provider, value )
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
										'%2$s serves %1$s outside its zero data retention routing, so that option is now off under Privacy. Save to confirm, or choose another model to keep it on.',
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

			<Card>
				<CardHeader>
					<CardTitle>{ __( 'Privacy', 'sortcapy' ) }</CardTitle>
					<CardDescription>
						{ __(
							'Sent with every request. The most protective options that work on every account are on by default.',
							'sortcapy'
						) }
					</CardDescription>
				</CardHeader>
				<CardContent>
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
				</CardContent>
			</Card>

			<Card>
				<CardHeader>
					<CardTitle>{ __( 'Cost', 'sortcapy' ) }</CardTitle>
					<CardDescription>
						{ __(
							'Price of the selected model, used to estimate bulk jobs and for the cost of a request when the provider does not return one (TypeSafe, Cloudflare and Google do not). Output tokens are free.',
							'sortcapy'
						) }
					</CardDescription>
				</CardHeader>
				<CardContent className="sc:flex sc:flex-col sc:gap-1.5">
					<Label htmlFor="sortcapy-price">
						{ sprintf(
							/* translators: %s: model name. */
							__(
								'Price of %s per million input tokens (USD)',
								'sortcapy'
							),
							provider.models.find(
								( item ) => item.id === model
							)?.label ?? model
						) }
					</Label>
					<Input
						id="sortcapy-price"
						type="number"
						inputMode="decimal"
						min={ 0 }
						max={ 100 }
						step={ 0.001 }
						className="sc:w-40"
						value={ price }
						aria-invalid={ parsePrice( price ) === null }
						onChange={ ( event ) => {
							const value = event.target.value;
							setForm( ( current ) => ( {
								...current,
								prices: {
									...current.prices,
									[ priceKey(
										current.provider,
										current.models[ current.provider ]
									) ]: value,
								},
							} ) );
						} }
					/>
					{ parsePrice( price ) === null && (
						<p className="sc:text-sm sc:text-destructive">
							{ __(
								'Enter a number between 0 and 100.',
								'sortcapy'
							) }
						</p>
					) }
				</CardContent>
			</Card>

			<div className="sc:flex sc:flex-wrap sc:items-center sc:gap-3">
				<Button
					type="submit"
					disabled={
						busy !== null ||
						! dirty ||
						accountInvalid ||
						parsePrice( price ) === null
					}
				>
					{ busy === 'save' && (
						<Loader2
							className="sc:animate-spin"
							aria-hidden="true"
						/>
					) }
					{ __( 'Save settings', 'sortcapy' ) }
				</Button>
				<Button
					type="button"
					variant="outline"
					disabled={ busy !== null || ! canTest }
					onClick={ () => void test() }
				>
					{ busy === 'test' && (
						<Loader2
							className="sc:animate-spin"
							aria-hidden="true"
						/>
					) }
					{ __( 'Test connection', 'sortcapy' ) }
				</Button>
				{ form.apiKey.trim() !== '' && (
					<span className="sc:text-sm sc:text-muted-foreground">
						{ __(
							'The test uses the key typed above without saving it.',
							'sortcapy'
						) }
					</span>
				) }
			</div>

			<div aria-live="polite" className="sc:flex sc:flex-col sc:gap-3">
				{ notice && (
					<Alert
						variant={
							notice.kind === 'error' ? 'destructive' : 'default'
						}
						data-testid="sortcapy-settings-notice"
					>
						{ notice.kind === 'error' ? (
							<CircleAlert aria-hidden="true" />
						) : (
							<CircleCheck aria-hidden="true" />
						) }
						<AlertDescription>{ notice.message }</AlertDescription>
					</Alert>
				) }
				{ result && <TestResult result={ result } /> }
			</div>
		</form>
	);
}
