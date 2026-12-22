/**
 * External dependencies
 */
import { useMemo, useState } from 'react';
import { CircleAlert, CircleCheck, Loader2, TriangleAlert } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	CONNECTOR,
	saveSettings,
	type ModelInfo,
	type ProviderId,
	type ProviderInfo,
	type Settings,
	type SettingsUpdate,
	type ShadowInfo,
} from '@/api/settings';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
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
import { Switch } from '@/components/ui/switch';
import { useSettingsForm } from '@/hooks/useSettingsForm';
import { errorMessage } from '@/lib/errors';
import { formatCost, formatPricePerMillion } from '@/lib/format';
import { ModelPicker } from './ModelPicker';

type Notice = { kind: 'success' | 'error'; message: string } | null;

interface Form {
	enabled: boolean;
	provider: ProviderId;
	model: string;
	rate: string;
	cap: string;
	apiKey: string;
}

/**
 * The form of a saved setting. Never set: the active provider, with its
 * first model that is not the active one.
 *
 * @param settings Settings.
 */
export function shadowForm( settings: Settings ): Form {
	const shadow = settings.shadow;
	const fallback =
		settings.provider === CONNECTOR
			? settings.providers[ 0 ]
			: ( settings.providers.find(
					( item ) => item.id === settings.provider
				) ?? settings.providers[ 0 ] );
	const provider = shadow.provider ?? fallback?.id ?? 'openrouter';
	const info = settings.providers.find( ( item ) => item.id === provider );
	const model =
		shadow.model ??
		info?.models.find(
			( item ) =>
				! (
					provider === settings.provider && item.id === settings.model
				)
		)?.id ??
		info?.default_model ??
		'';
	return {
		enabled: shadow.enabled,
		provider,
		model,
		rate: String( shadow.sample_rate ),
		cap: String( shadow.monthly_cap ),
		apiKey: '',
	};
}

/**
 * Whether a form differs from the saved setting.
 *
 * @param form     Form.
 * @param settings Settings it was filled from.
 */
function isEdited( form: Form, settings: Settings ): boolean {
	const saved = shadowForm( settings );
	return ( Object.keys( saved ) as Array< keyof Form > ).some(
		( name ) => form[ name ] !== saved[ name ]
	);
}

/**
 * A typed share of the traffic, 1 to 100.
 *
 * @param value Typed value.
 */
export function parseRate( value: string ): number | null {
	if ( ! /^\d+$/.test( value.trim() ) ) {
		return null;
	}
	const rate = Number( value.trim() );
	return rate >= 1 && rate <= 100 ? rate : null;
}

/**
 * A typed monthly cap, $0.01 to $100.
 *
 * @param value Typed value.
 */
export function parseCap( value: string ): number | null {
	const cap = Number( value.replace( ',', '.' ).trim() );
	return value.trim() !== '' &&
		Number.isFinite( cap ) &&
		cap >= 0.01 &&
		cap <= 100
		? Math.round( cap * 100 ) / 100
		: null;
}

/**
 * Name of the gateway's zero data retention option that refuses a model, or
 * null when the model fits the saved privacy options (the zero data retention rule,
 * which the shadow model follows without turning the option off).
 *
 * @param settings Settings.
 * @param provider Shadow provider.
 * @param model    Shadow model.
 */
export function zdrConflict(
	settings: Settings,
	provider: ProviderId,
	model: ModelInfo | undefined
): string | null {
	if ( ! model || model.zero_data_retention ) {
		return null;
	}
	if ( provider === 'openrouter' && settings.privacy.openrouter_zdr ) {
		return __( 'Zero data retention only', 'sortcapy' );
	}
	if (
		provider === 'vercel' &&
		settings.privacy.vercel_zero_data_retention
	) {
		return __( 'Zero data retention', 'sortcapy' );
	}
	return null;
}

/**
 * What the saved shadow model is doing, when it is not simply running.
 *
 * @param root0        Props.
 * @param root0.shadow Saved setting.
 */
function ShadowStateAlert( { shadow }: { shadow: ShadowInfo } ) {
	const provider = shadow.provider_label ?? '';
	let title = '';
	let text = '';
	switch ( shadow.state ) {
		case 'no_key':
			title = __( 'The shadow model has no key', 'sortcapy' );
			text = sprintf(
				/* translators: %s: provider name. */
				__(
					'Add a key for %s below: until then, nothing is sent to it.',
					'sortcapy'
				),
				provider
			);
			break;
		case 'cap_reached':
			title = __( 'Monthly cap reached', 'sortcapy' );
			text = __(
				'The shadow model pauses until next month, or until you raise the cap. The active model is not affected.',
				'sortcapy'
			);
			break;
		case 'paused':
			title = __( 'Shadow calls paused', 'sortcapy' );
			text = shadow.breaker.key_refused
				? sprintf(
						/* translators: 1: provider name, 2: time of day. */
						__(
							'%1$s refused the shadow model’s key or account. Its calls resume at %2$s, or as soon as you save a key. The active model is not affected.',
							'sortcapy'
						),
						shadow.breaker.provider ?? provider,
						shadow.breaker.until_label ?? ''
					)
				: sprintf(
						/* translators: %s: time of day. */
						__(
							'The provider of the shadow model is failing. Its calls resume at %s. The active model is not affected.',
							'sortcapy'
						),
						shadow.breaker.until_label ?? ''
					);
			break;
		case 'same_model':
			title = __(
				'The shadow model is now the active model',
				'sortcapy'
			);
			text = __( 'Choose another model to compare with.', 'sortcapy' );
			break;
		default:
			return null;
	}
	return (
		<Alert data-testid="sortcapy-shadow-state">
			<TriangleAlert aria-hidden="true" />
			<AlertTitle>{ title }</AlertTitle>
			<AlertDescription>{ text }</AlertDescription>
		</Alert>
	);
}

/**
 * SortCapy > Settings, "Shadow model": a second model that
 * classifies a sample of the real traffic again, in the background, and
 * decides nothing. Its price is shown next to the active model's, and its
 * spending is capped each month.
 *
 * @param root0          Props.
 * @param root0.settings Settings from the server.
 * @param root0.onSaved  Called with the settings returned after a save.
 */
export function ShadowModelCard( {
	settings,
	onSaved,
}: {
	settings: Settings;
	onSaved: ( settings: Settings ) => void;
} ) {
	const [ form, setForm ] = useSettingsForm< Form >(
		settings,
		shadowForm,
		isEdited
	);
	const [ busy, setBusy ] = useState( false );
	const [ notice, setNotice ] = useState< Notice >( null );

	const providers = settings.providers;
	const provider: ProviderInfo | undefined = providers.find(
		( item ) => item.id === form.provider
	);
	const model = provider?.models.find( ( item ) => item.id === form.model );
	const current = { provider: settings.provider, model: settings.model };
	const activeProvider = providers.find(
		( item ) => item.id === current.provider
	);
	const activeModel = activeProvider?.models.find(
		( item ) => item.id === current.model
	);
	const rate = parseRate( form.rate );
	const cap = parseCap( form.cap );
	const conflict = form.enabled
		? zdrConflict( settings, form.provider, model )
		: null;
	const sameModel =
		form.provider === current.provider && form.model === current.model;
	const shadow = settings.shadow;

	const dirty = useMemo( () => {
		const saved = shadowForm( settings );
		return (
			form.enabled !== saved.enabled ||
			form.provider !== saved.provider ||
			form.model !== saved.model ||
			rate !== shadow.sample_rate ||
			cap !== shadow.monthly_cap ||
			form.apiKey.trim() !== ''
		);
	}, [ form, settings, rate, cap, shadow ] );

	const valid =
		rate !== null &&
		cap !== null &&
		model !== undefined &&
		! ( form.enabled && ( sameModel || conflict !== null ) );

	const save = async () => {
		if ( ! valid || rate === null || cap === null ) {
			return;
		}
		setBusy( true );
		setNotice( null );
		const update: SettingsUpdate = {
			shadow: {
				enabled: form.enabled,
				provider: form.provider,
				model: form.model,
				sample_rate: rate,
				monthly_cap: cap,
			},
		};
		if ( form.apiKey.trim() !== '' ) {
			update.api_key = form.apiKey.trim();
			update.key_provider = form.provider;
		}
		try {
			const saved = await saveSettings( update );
			setForm( shadowForm( saved ) );
			onSaved( saved );
			setNotice( {
				kind: 'success',
				message: __( 'Shadow model saved.', 'sortcapy' ),
			} );
		} catch ( error ) {
			setNotice( {
				kind: 'error',
				message: errorMessage(
					error,
					__( 'The shadow model could not be saved.', 'sortcapy' )
				),
			} );
		} finally {
			setBusy( false );
		}
	};

	const spentShare =
		shadow.cap_nanos > 0
			? Math.min( 1, shadow.spent_nanos / shadow.cap_nanos )
			: 0;

	return (
		<Card data-testid="sortcapy-shadow-card">
			<CardHeader>
				<CardTitle>{ __( 'Shadow model', 'sortcapy' ) }</CardTitle>
				<CardDescription>
					{ __(
						'A second model classifies a sample of the real traffic again, in the background, and decides nothing. Compare both in SortCapy > Accuracy before you switch.',
						'sortcapy'
					) }
				</CardDescription>
			</CardHeader>
			<CardContent className="sc:flex sc:flex-col sc:gap-5">
				{ shadow.enabled && <ShadowStateAlert shadow={ shadow } /> }

				<div className="sc:flex sc:items-center sc:gap-3">
					<Switch
						id="sortcapy-shadow-enabled"
						checked={ form.enabled }
						onCheckedChange={ ( enabled ) =>
							setForm( ( value ) => ( { ...value, enabled } ) )
						}
					/>
					<Label htmlFor="sortcapy-shadow-enabled">
						{ __( 'Compare with a shadow model', 'sortcapy' ) }
					</Label>
				</div>

				<div className="sc:flex sc:flex-col sc:gap-1.5">
					<Label htmlFor="sortcapy-shadow-provider">
						{ __( 'Provider of the shadow model', 'sortcapy' ) }
					</Label>
					<Select
						value={ form.provider }
						onValueChange={ ( value ) => {
							const next = providers.find(
								( item ) => item.id === value
							);
							if ( ! next ) {
								return;
							}
							const first =
								next.models.find(
									( item ) =>
										! (
											next.id === current.provider &&
											item.id === current.model
										)
								) ?? next.models[ 0 ];
							setForm( ( form_ ) => ( {
								...form_,
								provider: next.id,
								model: first?.id ?? '',
								apiKey: '',
							} ) );
						} }
					>
						<SelectTrigger
							id="sortcapy-shadow-provider"
							className="sc:w-64"
						>
							<SelectValue />
						</SelectTrigger>
						<SelectContent>
							{ providers.map( ( item ) => (
								<SelectItem key={ item.id } value={ item.id }>
									{ item.label }
								</SelectItem>
							) ) }
						</SelectContent>
					</Select>
				</div>

				{ provider && (
					<ModelPicker
						provider={ provider }
						value={ form.model }
						onChange={ ( value ) =>
							setForm( ( form_ ) => ( {
								...form_,
								model: value,
							} ) )
						}
						idPrefix="sortcapy-shadow-model"
						label={ __( 'Shadow model', 'sortcapy' ) }
						tableLabel={ sprintf(
							/* translators: %s: provider name. */
							__( 'Possible shadow models at %s', 'sortcapy' ),
							provider.label
						) }
						disabled={
							provider.id === current.provider
								? current.model
								: undefined
						}
						showNotes={ false }
					/>
				) }

				{ model && activeModel && (
					<p
						className="sc:text-sm"
						data-testid="sortcapy-shadow-prices"
					>
						{ sprintf(
							/* translators: 1: active model, 2: its input price, 3: shadow model, 4: its input price. */
							__(
								'Active model: %1$s, %2$s per million input tokens. Shadow model: %3$s, %4$s. The shadow model’s cost adds to the active model’s, within the monthly cap below.',
								'sortcapy'
							),
							activeModel.label,
							formatPricePerMillion( activeModel.price ),
							model.label,
							formatPricePerMillion( model.price )
						) }
					</p>
				) }

				{ conflict && model && provider && (
					<Alert
						variant="destructive"
						data-testid="sortcapy-shadow-zdr"
					>
						<CircleAlert aria-hidden="true" />
						<AlertDescription>
							{ sprintf(
								/* translators: 1: model name, 2: provider name, 3: privacy option name. */
								__(
									'%1$s is not served with zero data retention on %2$s. Turn off "%3$s" in Privacy (it also applies to the active model’s calls), or choose another provider for the shadow model.',
									'sortcapy'
								),
								model.label,
								provider.label,
								conflict
							) }
						</AlertDescription>
					</Alert>
				) }

				{ provider && ! provider.key.has_key && (
					<div className="sc:flex sc:flex-col sc:gap-1.5">
						<Label htmlFor="sortcapy-shadow-key">
							{ sprintf(
								/* translators: %s: provider name. */
								__( 'API key for %s', 'sortcapy' ),
								provider.label
							) }
						</Label>
						<Input
							id="sortcapy-shadow-key"
							type="password"
							autoComplete="off"
							className="sc:max-w-md"
							value={ form.apiKey }
							onChange={ ( event ) => {
								const apiKey = event.target.value;
								setForm( ( form_ ) => ( {
									...form_,
									apiKey,
								} ) );
							} }
							aria-describedby="sortcapy-shadow-key-help"
						/>
						<p
							id="sortcapy-shadow-key-help"
							className="sc:text-sm sc:text-muted-foreground"
						>
							{ __(
								'Stored encrypted, like the active model’s key, and never shown again.',
								'sortcapy'
							) }{ ' ' }
							<a
								href={ provider.key_url }
								target="_blank"
								rel="noreferrer"
							>
								{ __( 'Get a key', 'sortcapy' ) }
							</a>
						</p>
					</div>
				) }

				<div className="sc:grid sc:gap-5 sc:sm:grid-cols-2">
					<div className="sc:flex sc:flex-col sc:gap-1.5">
						<Label htmlFor="sortcapy-shadow-rate">
							{ __( 'Share of the traffic (%)', 'sortcapy' ) }
						</Label>
						<Input
							id="sortcapy-shadow-rate"
							type="number"
							inputMode="numeric"
							min={ 1 }
							max={ 100 }
							step={ 1 }
							className="sc:w-32"
							value={ form.rate }
							aria-invalid={ rate === null }
							onChange={ ( event ) => {
								const value = event.target.value;
								setForm( ( form_ ) => ( {
									...form_,
									rate: value,
								} ) );
							} }
						/>
					</div>
					<div className="sc:flex sc:flex-col sc:gap-1.5">
						<Label htmlFor="sortcapy-shadow-cap">
							{ __( 'Monthly cap (USD)', 'sortcapy' ) }
						</Label>
						<Input
							id="sortcapy-shadow-cap"
							type="number"
							inputMode="decimal"
							min={ 0.01 }
							max={ 100 }
							step={ 0.01 }
							className="sc:w-32"
							value={ form.cap }
							aria-invalid={ cap === null }
							onChange={ ( event ) => {
								const value = event.target.value;
								setForm( ( form_ ) => ( {
									...form_,
									cap: value,
								} ) );
							} }
						/>
					</div>
				</div>

				<div
					className="sc:flex sc:flex-col sc:gap-2"
					data-testid="sortcapy-shadow-spend"
				>
					<p className="sc:text-sm">
						{ sprintf(
							/* translators: 1: amount spent, 2: monthly cap. */
							__( 'Spent this month: %1$s of %2$s.', 'sortcapy' ),
							formatCost( shadow.spent_nanos ),
							formatCost( shadow.cap_nanos )
						) }
					</p>
					<div
						className="sc:h-2 sc:w-full sc:max-w-md sc:overflow-hidden sc:rounded-full sc:bg-muted"
						role="progressbar"
						aria-label={ __( 'Spent this month', 'sortcapy' ) }
						aria-valuemin={ 0 }
						aria-valuemax={ 100 }
						aria-valuenow={ Math.round( spentShare * 100 ) }
					>
						<div
							className="sc:h-full sc:bg-primary"
							style={ { width: `${ spentShare * 100 }%` } }
						/>
					</div>
					{ shadow.enabled && shadow.estimate_nanos !== null && (
						<p className="sc:text-sm sc:text-muted-foreground">
							{ sprintf(
								/* translators: %s: amount in USD. */
								__(
									'At the saved share, about %s in 30 days, from the last 30 days of traffic.',
									'sortcapy'
								),
								formatCost( shadow.estimate_nanos )
							) }
						</p>
					) }
					<p className="sc:text-sm sc:text-muted-foreground">
						{ __(
							'Compared: items classified as they arrive (comments, messages of forms that store their entries, accounts, posts, custom sources) and items classified again after an outage. Not compared: bulk jobs, and forms that do not store their entries.',
							'sortcapy'
						) }
					</p>
				</div>

				{ notice && (
					<Alert
						variant={
							notice.kind === 'error' ? 'destructive' : 'default'
						}
					>
						{ notice.kind === 'error' ? (
							<CircleAlert aria-hidden="true" />
						) : (
							<CircleCheck aria-hidden="true" />
						) }
						<AlertDescription>{ notice.message }</AlertDescription>
					</Alert>
				) }

				<div>
					<Button
						type="button"
						disabled={ busy || ! dirty || ! valid }
						onClick={ () => void save() }
					>
						{ busy && (
							<Loader2
								className="sc:animate-spin"
								aria-hidden="true"
							/>
						) }
						{ __( 'Save the shadow model', 'sortcapy' ) }
					</Button>
				</div>
			</CardContent>
		</Card>
	);
}
