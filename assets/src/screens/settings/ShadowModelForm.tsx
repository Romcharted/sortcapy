/**
 * External dependencies
 */
import { CircleAlert, TriangleAlert } from 'lucide-react';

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
	type Privacy,
	type ProviderId,
	type ProviderInfo,
	type SelectedProvider,
	type Settings,
	type SettingsUpdate,
	type ShadowInfo,
} from '@/api/settings';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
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
import { formatCost, formatPricePerMillion } from '@/lib/format';
import { useSavePart } from './Saving';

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
 * Number of settings that differ from the saved ones.
 *
 * @param form     Form.
 * @param settings Settings it was filled from.
 */
function shadowChanges( form: Form, settings: Settings ): number {
	const saved = shadowForm( settings );
	return [
		form.enabled !== saved.enabled,
		form.provider !== saved.provider,
		form.model !== saved.model,
		parseRate( form.rate ) !== settings.shadow.sample_rate,
		parseCap( form.cap ) !== settings.shadow.monthly_cap,
		form.apiKey.trim() !== '',
	].filter( Boolean ).length;
}

/** The active model, as it will be once the page is saved. */
interface ActiveModel {
	provider: SelectedProvider;
	model: string;
	privacy: Privacy;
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
 * null when the model fits the privacy options (the zero data retention rule,
 * which the shadow model follows without turning the option off).
 *
 * @param privacy  Privacy options.
 * @param provider Shadow provider.
 * @param model    Shadow model.
 */
export function zdrConflict(
	privacy: Privacy,
	provider: ProviderId,
	model: ModelInfo | undefined
): string | null {
	if ( ! model || model.zero_data_retention ) {
		return null;
	}
	if ( provider === 'openrouter' && privacy.openrouter_zdr ) {
		return __( 'Zero data retention only', 'sortcapy' );
	}
	if ( provider === 'vercel' && privacy.vercel_zero_data_retention ) {
		return __( 'Zero data retention', 'sortcapy' );
	}
	return null;
}

/**
 * The saved shadow model in a few words.
 *
 * @param shadow Saved setting.
 */
export function shadowSummary( shadow: ShadowInfo ): string {
	switch ( shadow.state ) {
		case 'off':
			return __( 'Off', 'sortcapy' );
		case 'no_key':
			return __( 'Needs a key', 'sortcapy' );
		case 'cap_reached':
			return __( 'Monthly cap reached', 'sortcapy' );
		case 'paused':
			return __( 'Paused', 'sortcapy' );
		case 'same_model':
			return __( 'Same as the active model', 'sortcapy' );
		case 'active':
			return sprintf(
				/* translators: 1: model name, 2: share of the traffic in percent. */
				__( '%1$s, %2$d%% of the traffic', 'sortcapy' ),
				shadow.model_label ?? '',
				shadow.sample_rate
			);
	}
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
 * The shadow model: a second model that classifies a sample of the real
 * traffic again, in the background, and decides nothing. Its price is shown
 * next to the active model's, and its spending is capped each month.
 *
 * @param root0
 * @param root0.settings Settings from the server.
 * @param root0.active   Active model on screen: both are saved together.
 * @param root0.onSaved  Called with the settings returned after a save.
 */
export function ShadowModelForm( {
	settings,
	active,
	onSaved,
}: {
	settings: Settings;
	active: ActiveModel;
	onSaved: ( settings: Settings ) => void;
} ) {
	const [ form, setForm ] = useSettingsForm< Form >(
		settings,
		shadowForm,
		( current, saved ) => shadowChanges( current, saved ) > 0
	);

	const providers = settings.providers;
	const provider: ProviderInfo | undefined = providers.find(
		( item ) => item.id === form.provider
	);
	const model = provider?.models.find( ( item ) => item.id === form.model );
	const activeModel = providers
		.find( ( item ) => item.id === active.provider )
		?.models.find( ( item ) => item.id === active.model );
	const rate = parseRate( form.rate );
	const cap = parseCap( form.cap );
	const conflict = form.enabled
		? zdrConflict( active.privacy, form.provider, model )
		: null;
	const sameModel =
		form.provider === active.provider && form.model === active.model;
	const shadow = settings.shadow;

	let problem: string | null = null;
	if ( rate === null ) {
		problem = __( 'enter a share from 1 to 100%.', 'sortcapy' );
	} else if ( cap === null ) {
		problem = __( 'enter a cap from $0.01 to $100.', 'sortcapy' );
	} else if ( model === undefined || ( form.enabled && sameModel ) ) {
		problem = __( 'choose another model than the active one.', 'sortcapy' );
	} else if ( conflict !== null ) {
		problem = __(
			'this model does not fit your privacy options.',
			'sortcapy'
		);
	}

	useSavePart( 'shadow', {
		name: __( 'Shadow model', 'sortcapy' ),
		section: 'connection',
		// After the active model, which it is compared with.
		order: 1,
		changes: shadowChanges( form, settings ),
		problem,
		save: async () => {
			const update: SettingsUpdate = {
				shadow: {
					enabled: form.enabled,
					provider: form.provider,
					model: form.model,
					sample_rate: rate ?? undefined,
					monthly_cap: cap ?? undefined,
				},
			};
			if ( form.apiKey.trim() !== '' ) {
				update.api_key = form.apiKey.trim();
				update.key_provider = form.provider;
			}
			const saved = await saveSettings( update );
			setForm( shadowForm( saved ) );
			onSaved( saved );
		},
		reset: () => setForm( shadowForm( settings ) ),
	} );

	const spentShare =
		shadow.cap_nanos > 0
			? Math.min( 1, shadow.spent_nanos / shadow.cap_nanos )
			: 0;

	return (
		<div
			className="sc:flex sc:flex-col sc:gap-5"
			data-testid="sortcapy-shadow-card"
		>
			<p className="sc:text-sm sc:text-muted-foreground">
				{ __(
					'A second model classifies a sample of the real traffic again, in the background, and decides nothing. Compare both in SortCapy > Accuracy before you switch.',
					'sortcapy'
				) }
			</p>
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
										next.id === active.provider &&
										item.id === active.model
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
						className="sc:w-full sc:max-w-md sc:max-sm:data-[size=default]:h-11"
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
				<div className="sc:flex sc:flex-col sc:gap-1.5">
					<Label htmlFor="sortcapy-shadow-model">
						{ __( 'Model to compare', 'sortcapy' ) }
					</Label>
					<Select
						value={ form.model }
						onValueChange={ ( value ) =>
							setForm( ( form_ ) => ( {
								...form_,
								model: value,
							} ) )
						}
					>
						<SelectTrigger
							id="sortcapy-shadow-model"
							className="sc:w-full sc:max-w-md sc:max-sm:data-[size=default]:h-11"
						>
							<SelectValue />
						</SelectTrigger>
						<SelectContent>
							{ provider.models.map( ( item ) => {
								const isActive =
									provider.id === active.provider &&
									item.id === active.model;
								return (
									<SelectItem
										key={ item.id }
										value={ item.id }
										disabled={ isActive }
									>
										{ isActive
											? sprintf(
													/* translators: %s: model name. */
													__(
														'%s (the active model)',
														'sortcapy'
													),
													item.label
												)
											: item.label }
									</SelectItem>
								);
							} ) }
						</SelectContent>
					</Select>
				</div>
			) }

			{ model && activeModel && (
				<p className="sc:text-sm" data-testid="sortcapy-shadow-prices">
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
				<Alert variant="destructive" data-testid="sortcapy-shadow-zdr">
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
						className="sc:max-w-md sc:max-sm:h-11"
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
						className="sc:w-32 sc:max-sm:h-11"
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
						className="sc:w-32 sc:max-sm:h-11"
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
						'Compared: items classified as they arrive (comments, messages of forms that store their entries, accounts, posts, custom integrations) and items classified again after an outage. Not compared: bulk jobs, and forms that do not store their entries.',
						'sortcapy'
					) }
				</p>
			</div>
		</div>
	);
}
