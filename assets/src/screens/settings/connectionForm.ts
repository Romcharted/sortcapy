/**
 * Internal dependencies
 */
import {
	CONNECTOR,
	isAccountId,
	keyProvider,
	type Privacy,
	type ProviderId,
	type ProviderInfo,
	type SelectedProvider,
	type Settings,
	type SettingsUpdate,
} from '@/api/settings';
import { zeroDataRetentionOption } from './PrivacyOptions';

/** What the Connection section edits. */
export interface ConnectionForm {
	provider: SelectedProvider;
	/** Whether the WordPress AI connector may act on its own. */
	actsAlone: boolean;
	models: Record< ProviderId, string >;
	privacy: Privacy;
	/** Prices as typed, per `provider|model`, USD per million input tokens. */
	prices: Record< string, string >;
	/** Account IDs as typed, for providers that need one. */
	accounts: Record< ProviderId, string >;
	/** Typed key, sent once on save or test, then cleared. */
	apiKey: string;
}

/**
 * Key of a model in ConnectionForm.prices.
 *
 * @param provider Provider.
 * @param model    Model identifier.
 */
export function priceKey( provider: ProviderId, model: string ): string {
	return `${ provider }|${ model }`;
}

/**
 * The form of saved settings.
 *
 * @param settings Settings from the server.
 */
export function connectionForm( settings: Settings ): ConnectionForm {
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
		provider: settings.provider,
		actsAlone: settings.connector.acts_alone,
		models,
		privacy: { ...settings.privacy },
		prices,
		accounts,
		apiKey: '',
	};
}

/**
 * The provider with a key that the form shows: the chosen one, or the one
 * to go back to while the WordPress AI connector is chosen.
 *
 * @param form     Form.
 * @param settings Settings from the server.
 */
export function formProvider(
	form: ConnectionForm,
	settings: Settings
): ProviderInfo | undefined {
	const id =
		form.provider === CONNECTOR ? keyProvider( settings ) : form.provider;
	return (
		settings.providers.find( ( item ) => item.id === id ) ??
		settings.providers[ 0 ]
	);
}

/**
 * Whether the provider's account ID can be edited here and was changed.
 *
 * @param form     Form.
 * @param provider Provider.
 */
export function accountChanged(
	form: ConnectionForm,
	provider: ProviderInfo
): boolean {
	return (
		provider.account.required &&
		! provider.account.constant_defined &&
		form.accounts[ provider.id ].trim().toLowerCase() !==
			( provider.account.account_id ?? '' )
	);
}

/**
 * Whether the typed account ID has the wrong shape.
 *
 * @param form     Form.
 * @param provider Provider.
 */
export function accountInvalid(
	form: ConnectionForm,
	provider: ProviderInfo
): boolean {
	const typed = form.accounts[ provider.id ].trim();
	return (
		provider.account.required &&
		! provider.account.constant_defined &&
		typed !== '' &&
		! isAccountId( typed )
	);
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

/**
 * The form after choosing a model: a model the gateway serves outside its
 * zero data retention routing turns that option off, as every request would
 * fail with it (the server refuses the pair too). The owner sees why under
 * the models before saving.
 *
 * @param form     Form.
 * @param provider Provider whose model changes.
 * @param model    New model.
 */
export function withModel(
	form: ConnectionForm,
	provider: ProviderInfo,
	model: string
): ConnectionForm {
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
 * Number of settings that a save would change. Only what is sent counts:
 * the model and the price of a provider looked at, then left, do not.
 *
 * @param form     Form.
 * @param settings Settings it was filled from.
 */
export function connectionChanges(
	form: ConnectionForm,
	settings: Settings
): number {
	const switched = form.provider !== settings.provider ? 1 : 0;
	if ( form.provider === CONNECTOR ) {
		return (
			switched +
			( form.actsAlone !== settings.connector.acts_alone ? 1 : 0 )
		);
	}
	const provider = formProvider( form, settings );
	if ( ! provider ) {
		return switched;
	}
	const model = form.models[ provider.id ];
	const saved = provider.models.find( ( item ) => item.id === model );
	const price = form.prices[ priceKey( provider.id, model ) ] ?? '';
	const changed = [
		model !== provider.model,
		saved !== undefined && parsePrice( price ) !== saved.price,
		accountChanged( form, provider ),
		form.apiKey.trim() !== '',
		...( Object.keys( form.privacy ) as Array< keyof Privacy > ).map(
			( name ) => form.privacy[ name ] !== settings.privacy[ name ]
		),
	];
	return switched + changed.filter( Boolean ).length;
}

/**
 * What to send to save the form.
 *
 * @param form     Form.
 * @param settings Settings it was filled from.
 */
export function connectionUpdate(
	form: ConnectionForm,
	settings: Settings
): SettingsUpdate {
	if ( form.provider === CONNECTOR ) {
		return {
			...( settings.provider !== CONNECTOR
				? { provider: CONNECTOR }
				: {} ),
			connector_acts_alone: form.actsAlone,
		};
	}
	const provider = formProvider( form, settings );
	const model = form.models[ form.provider ];
	const update: SettingsUpdate = {
		provider: form.provider,
		model,
		privacy: form.privacy,
	};
	const price = parsePrice(
		form.prices[ priceKey( form.provider, model ) ] ?? ''
	);
	const saved = provider?.models.find( ( item ) => item.id === model );
	if ( price !== null && price !== saved?.price ) {
		update.price = price;
	}
	if ( provider && accountChanged( form, provider ) ) {
		update.account_id = form.accounts[ provider.id ].trim().toLowerCase();
	}
	if ( form.apiKey.trim() !== '' ) {
		update.api_key = form.apiKey.trim();
	}
	return update;
}
