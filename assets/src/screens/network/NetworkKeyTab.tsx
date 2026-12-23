/**
 * External dependencies
 */
import { useEffect, useState } from 'react';
import { CircleAlert, CircleCheck, Loader2 } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	deleteNetworkKey,
	fetchNetworkSettings,
	saveNetworkSettings,
	testNetworkKey,
	type NetworkSettings,
} from '@/api/network';
import type { KeyTestResult, ProviderId } from '@/api/settings';
import { LoadError, Loading } from '@/components/Page';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
	Card,
	CardContent,
	CardDescription,
	CardHeader,
	CardTitle,
} from '@/components/ui/card';
import { errorMessage } from '@/lib/errors';
import { AccountField } from '@/screens/settings/AccountField';
import { ApiKeyField } from '@/screens/settings/ApiKeyField';
import { ModelPicker } from '@/screens/settings/ModelPicker';
import { zeroDataRetentionOption } from '@/screens/settings/PrivacyOptions';
import { ProviderPicker } from '@/screens/settings/ProviderPicker';
import { TestResult } from '@/screens/settings/TestResult';

type Form = {
	provider: ProviderId;
	apiKey: string;
	models: Partial< Record< ProviderId, string > >;
	accounts: Partial< Record< ProviderId, string > >;
};

function formFrom( settings: NetworkSettings ): Form {
	const models: Form[ 'models' ] = {};
	const accounts: Form[ 'accounts' ] = {};
	for ( const provider of settings.providers ) {
		models[ provider.id ] = provider.model;
		accounts[ provider.id ] = provider.account.account_id ?? '';
	}
	return { provider: settings.provider, apiKey: '', models, accounts };
}

/**
 * The network key: entered once by a super admin, encrypted, and used by
 * every site that has no key of its own, with the provider and model chosen
 * here. A site's own key always wins over it.
 */
export function NetworkKeyTab() {
	const [ settings, setSettings ] = useState< NetworkSettings | null >(
		null
	);
	const [ loadError, setLoadError ] = useState< string | null >( null );
	const [ form, setForm ] = useState< Form | null >( null );
	const [ busy, setBusy ] = useState< 'save' | 'test' | 'remove' | null >(
		null
	);
	const [ notice, setNotice ] = useState< {
		kind: 'success' | 'error';
		text: string;
	} | null >( null );
	const [ result, setResult ] = useState< KeyTestResult | null >( null );

	const [ version, setVersion ] = useState( 0 );

	useEffect( () => {
		let cancelled = false;
		fetchNetworkSettings()
			.then( ( data ) => {
				if ( ! cancelled ) {
					setSettings( data );
					setForm( formFrom( data ) );
				}
			} )
			.catch( ( error: unknown ) => {
				if ( ! cancelled ) {
					setLoadError(
						errorMessage(
							error,
							__(
								'The network key could not be loaded.',
								'sortcapy'
							)
						)
					);
				}
			} );
		return () => {
			cancelled = true;
		};
	}, [ version ] );

	if ( loadError ) {
		return (
			<LoadError
				title={ __( 'The shared key could not be loaded', 'sortcapy' ) }
				message={ loadError }
				onRetry={ () => {
					setLoadError( null );
					setVersion( ( v ) => v + 1 );
				} }
			/>
		);
	}
	if ( ! settings || ! form ) {
		return (
			<Loading
				label={ __( 'Loading the shared key…', 'sortcapy' ) }
				rows={ 1 }
				className="sc:h-64"
			/>
		);
	}

	const provider =
		settings.providers.find( ( item ) => item.id === form.provider ) ??
		settings.providers[ 0 ];
	if ( ! provider ) {
		return null;
	}
	const model = form.models[ provider.id ] ?? provider.default_model;
	const modelInfo = provider.models.find( ( item ) => item.id === model );
	const outsideZdr =
		zeroDataRetentionOption( provider.id ) !== null &&
		modelInfo !== undefined &&
		! modelInfo.zero_data_retention;
	const account = form.accounts[ provider.id ] ?? '';

	const apply = ( data: NetworkSettings, text: string ) => {
		setSettings( data );
		setForm( { ...formFrom( data ), provider: form.provider } );
		setNotice( { kind: 'success', text } );
	};

	const save = async () => {
		setBusy( 'save' );
		setNotice( null );
		setResult( null );
		try {
			const data = await saveNetworkSettings( {
				provider: provider.id,
				model,
				...( form.apiKey.trim() !== ''
					? { api_key: form.apiKey.trim() }
					: {} ),
				...( provider.account.required &&
				! provider.account.constant_defined
					? { account_id: account.trim() }
					: {} ),
			} );
			setSettings( data );
			setForm( formFrom( data ) );
			setNotice( {
				kind: 'success',
				text: __( 'Network key settings saved.', 'sortcapy' ),
			} );
		} catch ( error ) {
			setNotice( {
				kind: 'error',
				text: errorMessage(
					error,
					__( 'The network key could not be saved.', 'sortcapy' )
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
			apply(
				await deleteNetworkKey( provider.id ),
				__( 'Network key removed.', 'sortcapy' )
			);
		} catch ( error ) {
			setNotice( {
				kind: 'error',
				text: errorMessage(
					error,
					__( 'The network key could not be removed.', 'sortcapy' )
				),
			} );
		} finally {
			setBusy( null );
		}
	};

	const test = async () => {
		setBusy( 'test' );
		setNotice( null );
		setResult( null );
		try {
			setResult(
				await testNetworkKey( {
					provider: provider.id,
					model,
					...( form.apiKey.trim() !== ''
						? { api_key: form.apiKey.trim() }
						: {} ),
					...( account.trim() !== ''
						? { account_id: account.trim() }
						: {} ),
				} )
			);
		} catch ( error ) {
			setNotice( {
				kind: 'error',
				text: errorMessage(
					error,
					__( 'The connection test failed.', 'sortcapy' )
				),
			} );
		} finally {
			setBusy( null );
		}
	};

	const active = settings.providers.find(
		( item ) => item.id === settings.provider
	);

	return (
		<div className="sc:flex sc:max-w-5xl sc:flex-col sc:gap-6">
			<Alert data-testid="sortcapy-network-key-state">
				{ settings.active ? (
					<CircleCheck aria-hidden="true" />
				) : (
					<CircleAlert aria-hidden="true" />
				) }
				<AlertTitle>
					{ settings.active && active
						? sprintf(
								/* translators: %s: provider name. */
								__(
									'Sites without a key of their own use the network key for %s',
									'sortcapy'
								),
								active.label
							)
						: __( 'No network key yet', 'sortcapy' ) }
				</AlertTitle>
				<AlertDescription>
					{ __(
						'The key is encrypted and never shown again. A site that saves a key of its own uses it instead; each site keeps its own integrations, privacy options and data, and its spending shows on the Sites tab.',
						'sortcapy'
					) }
				</AlertDescription>
			</Alert>

			<Card>
				<CardHeader>
					<CardTitle>{ __( 'Provider', 'sortcapy' ) }</CardTitle>
					<CardDescription>
						{ __(
							'The provider whose key the network pays for. The WordPress AI connector is chosen on each site.',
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
							setForm( { ...form, provider: id, apiKey: '' } );
						} }
					/>
				</CardContent>
			</Card>

			<Card>
				<CardHeader>
					<CardTitle>
						{ __( 'Network key and model', 'sortcapy' ) }
					</CardTitle>
				</CardHeader>
				<CardContent className="sc:flex sc:flex-col sc:gap-6">
					{ provider.account.required && (
						<AccountField
							provider={ provider }
							value={ account }
							onChange={ ( value ) =>
								setForm( {
									...form,
									accounts: {
										...form.accounts,
										[ provider.id ]: value,
									},
								} )
							}
						/>
					) }
					<ApiKeyField
						provider={ provider }
						draft={ form.apiKey }
						busy={ busy !== null }
						onDraftChange={ ( apiKey ) =>
							setForm( { ...form, apiKey } )
						}
						onRemove={ () => void remove() }
					/>
					<ModelPicker
						provider={ provider }
						value={ model }
						idPrefix="sortcapy-network-model"
						// The price used for estimates is each site's setting.
						showNotes={ false }
						onChange={ ( value ) =>
							setForm( {
								...form,
								models: {
									...form.models,
									[ provider.id ]: value,
								},
							} )
						}
					/>
					{ outsideZdr && modelInfo && (
						<Alert data-testid="sortcapy-network-zdr">
							<CircleAlert aria-hidden="true" />
							<AlertDescription>
								{ sprintf(
									/* translators: 1: model name, 2: provider name. */
									__(
										'%2$s serves %1$s outside its zero data retention routing: sites that use the network key send it without that option, whatever their privacy settings say.',
										'sortcapy'
									),
									modelInfo.label,
									provider.label
								) }
							</AlertDescription>
						</Alert>
					) }

					<div className="sc:flex sc:flex-wrap sc:items-center sc:gap-2">
						<Button
							onClick={ () => void save() }
							disabled={ busy !== null }
						>
							{ busy === 'save' && (
								<Loader2
									aria-hidden="true"
									className="sc:animate-spin"
								/>
							) }
							{ __( 'Save', 'sortcapy' ) }
						</Button>
						<Button
							variant="outline"
							onClick={ () => void test() }
							disabled={ busy !== null }
						>
							{ busy === 'test' && (
								<Loader2
									aria-hidden="true"
									className="sc:animate-spin"
								/>
							) }
							{ __( 'Test connection', 'sortcapy' ) }
						</Button>
					</div>

					{ notice && (
						<Alert
							variant={
								notice.kind === 'error'
									? 'destructive'
									: 'default'
							}
							role={
								notice.kind === 'error' ? 'alert' : 'status'
							}
						>
							{ notice.kind === 'error' ? (
								<CircleAlert aria-hidden="true" />
							) : (
								<CircleCheck aria-hidden="true" />
							) }
							<AlertDescription>{ notice.text }</AlertDescription>
						</Alert>
					) }
					{ result && <TestResult result={ result } /> }
				</CardContent>
			</Card>
		</div>
	);
}
