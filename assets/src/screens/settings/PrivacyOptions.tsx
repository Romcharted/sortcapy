/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type {
	ModelInfo,
	Privacy,
	ProviderId,
	ProviderInfo,
} from '@/api/settings';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';

type Option = {
	name: keyof Privacy;
	label: string;
	help: string;
};

/**
 * The gateway options that route requests to zero data retention endpoints
 * only: a model the gateway serves outside that routing cannot use them.
 */
export const ZERO_DATA_RETENTION_OPTIONS: ReadonlyArray< keyof Privacy > = [
	'openrouter_zdr',
	'vercel_zero_data_retention',
];

/**
 * The option that keeps a gateway's requests on zero data retention
 * endpoints, for the providers that have one.
 *
 * @param provider Provider.
 */
export function zeroDataRetentionOption(
	provider: ProviderId
): keyof Privacy | null {
	if ( provider === 'openrouter' ) {
		return 'openrouter_zdr';
	}
	if ( provider === 'vercel' ) {
		return 'vercel_zero_data_retention';
	}
	return null;
}

function optionsFor( provider: ProviderId ): Option[] {
	if ( provider === 'openrouter' ) {
		return [
			{
				name: 'openrouter_zdr',
				label: __( 'Zero data retention only', 'sortcapy' ),
				help: __(
					'Route requests only to endpoints that do not keep prompts.',
					'sortcapy'
				),
			},
			{
				name: 'openrouter_deny_data_collection',
				label: __( 'Deny data collection', 'sortcapy' ),
				help: __(
					'Use only providers that do not store or train on your data.',
					'sortcapy'
				),
			},
		];
	}
	if ( provider === 'vercel' ) {
		return [
			{
				name: 'vercel_disallow_prompt_training',
				label: __( 'Disallow prompt training', 'sortcapy' ),
				help: __(
					'Use only providers that do not train on your prompts. Free on every plan.',
					'sortcapy'
				),
			},
			{
				name: 'vercel_zero_data_retention',
				label: __( 'Zero data retention', 'sortcapy' ),
				help: __(
					'Use only providers with zero data retention. Needs a paid Vercel plan or purchased gateway credit, otherwise requests fail.',
					'sortcapy'
				),
			},
		];
	}
	if ( provider === 'cloudflare' ) {
		return [
			{
				name: 'cloudflare_skip_payload_logs',
				label: __( 'Keep content out of gateway logs', 'sortcapy' ),
				help: __(
					'AI Gateway logs only the metadata of each request (model, tokens, status, duration), not the text sent or the answers. Clef models are hosted by Cloudflare with zero data retention.',
					'sortcapy'
				),
			},
		];
	}
	return [];
}

/**
 * Names of the options a provider has.
 *
 * @param provider Provider.
 */
export function privacyOptionNames(
	provider: ProviderId
): Array< keyof Privacy > {
	return optionsFor( provider ).map( ( option ) => option.name );
}

export function PrivacyOptions( {
	provider,
	model,
	value,
	onChange,
}: {
	provider: ProviderInfo;
	/** Selected model: one outside the ZDR routing locks that option off. */
	model?: ModelInfo;
	value: Privacy;
	onChange: ( name: keyof Privacy, enabled: boolean ) => void;
} ) {
	const options = optionsFor( provider.id );
	const outsideZdr = model !== undefined && ! model.zero_data_retention;

	if ( provider.id === 'google' ) {
		return (
			<div className="sc:flex sc:flex-col sc:gap-2 sc:text-sm sc:text-muted-foreground">
				<p data-testid="sortcapy-google-data-use">
					{ __(
						'Google has no per-request privacy option. With billing turned on (paid tier), Google does not use the texts to improve its products and keeps them for a limited time to detect abuse. On the free tier, Google uses the texts to improve its products and people may read them: do not use it for a site with personal data, and never for a site used in the EEA, Switzerland or the United Kingdom, where Google allows only the paid tier.',
						'sortcapy'
					) }
				</p>
				<a
					href={ provider.privacy_url }
					target="_blank"
					rel="noopener noreferrer"
					className="sc:w-fit sc:text-primary sc:underline sc:underline-offset-4"
				>
					{ __( 'Gemini API terms', 'sortcapy' ) }
				</a>
			</div>
		);
	}

	if ( options.length === 0 ) {
		return (
			<p className="sc:text-sm sc:text-muted-foreground">
				{ __(
					'TypeSafe has no per-request privacy option: its data processing agreement applies. TypeSafe states that Jev is not trained on customer requests.',
					'sortcapy'
				) }{ ' ' }
				<a
					href={ provider.privacy_url }
					target="_blank"
					rel="noopener noreferrer"
					className="sc:text-primary sc:underline sc:underline-offset-4"
				>
					{ __( 'Privacy policy', 'sortcapy' ) }
				</a>
			</p>
		);
	}

	return (
		<div className="sc:flex sc:flex-col sc:gap-4">
			{ options.map( ( option ) => {
				const id = `sortcapy-privacy-${ option.name }`;
				const locked =
					outsideZdr &&
					ZERO_DATA_RETENTION_OPTIONS.includes( option.name );
				return (
					<div
						key={ option.name }
						className="sc:flex sc:items-start sc:gap-3"
					>
						<Switch
							id={ id }
							checked={ locked ? false : value[ option.name ] }
							disabled={ locked }
							onCheckedChange={ ( checked ) =>
								onChange( option.name, checked )
							}
							aria-describedby={ `${ id }-help` }
							className="sc:mt-0.5"
						/>
						<div className="sc:flex sc:flex-col sc:gap-1">
							<Label htmlFor={ id }>{ option.label }</Label>
							<p
								id={ `${ id }-help` }
								className="sc:text-sm sc:text-muted-foreground"
							>
								{ option.help }
							</p>
							{ locked && model && (
								<p
									className="sc:text-sm sc:text-muted-foreground"
									data-testid={ `${ id }-locked` }
								>
									{ sprintf(
										/* translators: 1: model name, 2: provider name. */
										__(
											'Off for %1$s: %2$s serves it from Google AI Studio, outside its zero data retention routing, so every request would fail. Google does not train on these requests and keeps them for a limited time to detect abuse. Choose a Jev model to turn it back on.',
											'sortcapy'
										),
										model.label,
										provider.label
									) }
								</p>
							) }
						</div>
					</div>
				);
			} ) }
			<a
				href={ provider.privacy_url }
				target="_blank"
				rel="noopener noreferrer"
				className="sc:inline-flex sc:min-h-6 sc:w-fit sc:items-center sc:text-sm sc:text-primary sc:max-sm:min-h-11 sc:underline sc:underline-offset-4"
			>
				{ __( 'Provider data policy', 'sortcapy' ) }
			</a>
		</div>
	);
}
