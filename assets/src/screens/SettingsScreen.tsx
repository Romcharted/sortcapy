/**
 * External dependencies
 */
import { useEffect, useMemo, useState } from 'react';
import { CircleAlert, CircleCheck, Loader2 } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	deleteKey,
	saveSettings,
	testKey,
	type KeyTestResult,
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
import {
	Select,
	SelectContent,
	SelectItem,
	SelectTrigger,
	SelectValue,
} from '@/components/ui/select';
import { useSettings } from '@/hooks/useSettings';
import { errorMessage } from '@/lib/errors';
import { ApiKeyField } from './settings/ApiKeyField';
import { DataSettings } from './settings/DataSettings';
import { PrivacyOptions } from './settings/PrivacyOptions';
import { ProviderPicker } from './settings/ProviderPicker';
import { TestResult } from './settings/TestResult';

type Form = {
	provider: ProviderId;
	models: Record< ProviderId, string >;
	privacy: Privacy;
	/** Unit price as typed, USD per million input tokens. */
	price: string;
	/** Typed key, sent once on save or test, then cleared. */
	apiKey: string;
};

type Notice = { kind: 'success' | 'error'; message: string } | null;

function formFrom( settings: Settings ): Form {
	const models = {} as Record< ProviderId, string >;
	for ( const provider of settings.providers ) {
		models[ provider.id ] = provider.model;
	}
	return {
		provider: settings.provider,
		models,
		privacy: { ...settings.privacy },
		price: String( settings.price ),
		apiKey: '',
	};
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
	if ( form.apiKey.trim() !== '' || form.provider !== settings.provider ) {
		return true;
	}
	if ( parsePrice( form.price ) !== settings.price ) {
		return true;
	}
	if (
		settings.providers.some(
			( provider ) => form.models[ provider.id ] !== provider.model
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
	const [ form, setForm ] = useState< Form >( () => formFrom( settings ) );
	const [ busy, setBusy ] = useState< 'save' | 'test' | 'remove' | null >(
		null
	);
	const [ notice, setNotice ] = useState< Notice >( null );
	const [ result, setResult ] = useState< KeyTestResult | null >( null );

	// The server is the source of truth after every mutation.
	useEffect( () => {
		setForm( ( current ) => ( {
			...formFrom( settings ),
			provider: current.provider,
		} ) );
	}, [ settings ] );

	const provider = useMemo(
		() =>
			settings.providers.find( ( item ) => item.id === form.provider ) ??
			settings.providers[ 0 ],
		[ settings, form.provider ]
	);
	if ( ! provider ) {
		return null;
	}

	const dirty = isDirty( form, settings );
	const canTest =
		form.apiKey.trim() !== '' ||
		( provider.key.has_key && provider.key.status === 'ok' );

	const save = async () => {
		setBusy( 'save' );
		setNotice( null );
		const update: SettingsUpdate = {
			provider: form.provider,
			model: form.models[ form.provider ],
			privacy: form.privacy,
		};
		const price = parsePrice( form.price );
		if ( price !== null ) {
			update.price = price;
		}
		if ( form.apiKey.trim() !== '' ) {
			update.api_key = form.apiKey.trim();
		}
		try {
			const saved = await saveSettings( update );
			setForm( ( current ) => ( { ...current, apiKey: '' } ) );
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
					model: form.models[ form.provider ],
					...( form.apiKey.trim() !== ''
						? { api_key: form.apiKey.trim() }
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
						'Connect SortCapy to Jev, the decision model that sorts your content. You bring your own API key.',
						'sortcapy'
					) }
				</p>
			</header>

			<Card>
				<CardHeader>
					<CardTitle>{ __( 'Provider', 'sortcapy' ) }</CardTitle>
					<CardDescription>
						{ __(
							'The same Jev model is available from three providers, at the same price.',
							'sortcapy'
						) }
					</CardDescription>
				</CardHeader>
				<CardContent>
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
					<ApiKeyField
						provider={ provider }
						draft={ form.apiKey }
						busy={ busy !== null }
						onDraftChange={ ( apiKey ) =>
							setForm( ( current ) => ( { ...current, apiKey } ) )
						}
						onRemove={ () => void remove() }
					/>

					<div className="sc:flex sc:flex-col sc:gap-2">
						<Label htmlFor="sortcapy-model">
							{ __( 'Model', 'sortcapy' ) }
						</Label>
						<Select
							value={ form.models[ form.provider ] }
							onValueChange={ ( model ) =>
								setForm( ( current ) => ( {
									...current,
									models: {
										...current.models,
										[ current.provider ]: model,
									},
								} ) )
							}
						>
							<SelectTrigger
								id="sortcapy-model"
								className="sc:w-full sc:max-w-md"
								data-testid="sortcapy-model"
							>
								<SelectValue />
							</SelectTrigger>
							<SelectContent>
								{ provider.models.map( ( model ) => (
									<SelectItem key={ model } value={ model }>
										{ model === provider.default_model
											? `${ model } (${ __(
													'recommended',
													'sortcapy'
												) })`
											: model }
									</SelectItem>
								) ) }
							</SelectContent>
						</Select>
						<p className="sc:text-sm sc:text-muted-foreground">
							{ __(
								'Versions are pinned: answers do not change behind your back when a new Jev release ships.',
								'sortcapy'
							) }
						</p>
					</div>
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
							'Used to estimate bulk jobs, and for the cost of a request when the provider does not return one. Jev’s list price is $0.042 per million input tokens; output is free.',
							'sortcapy'
						) }
					</CardDescription>
				</CardHeader>
				<CardContent className="sc:flex sc:flex-col sc:gap-1.5">
					<Label htmlFor="sortcapy-price">
						{ __(
							'Price per million input tokens (USD)',
							'sortcapy'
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
						value={ form.price }
						aria-invalid={ parsePrice( form.price ) === null }
						onChange={ ( event ) => {
							const value = event.target.value;
							setForm( ( current ) => ( {
								...current,
								price: value,
							} ) );
						} }
					/>
					{ parsePrice( form.price ) === null && (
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
				<Button type="submit" disabled={ busy !== null || ! dirty }>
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
