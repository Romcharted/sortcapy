/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { Privacy, ProviderInfo } from '@/api/settings';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';

type Option = {
	name: keyof Privacy;
	label: string;
	help: string;
};

function optionsFor( provider: ProviderInfo ): Option[] {
	if ( provider.id === 'openrouter' ) {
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
	if ( provider.id === 'vercel' ) {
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
	if ( provider.id === 'cloudflare' ) {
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

export function PrivacyOptions( {
	provider,
	value,
	onChange,
}: {
	provider: ProviderInfo;
	value: Privacy;
	onChange: ( name: keyof Privacy, enabled: boolean ) => void;
} ) {
	const options = optionsFor( provider );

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
				return (
					<div
						key={ option.name }
						className="sc:flex sc:items-start sc:gap-3"
					>
						<Switch
							id={ id }
							checked={ value[ option.name ] }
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
						</div>
					</div>
				);
			} ) }
			<a
				href={ provider.privacy_url }
				target="_blank"
				rel="noopener noreferrer"
				className="sc:w-fit sc:text-sm sc:text-primary sc:underline sc:underline-offset-4"
			>
				{ __( 'Provider data policy', 'sortcapy' ) }
			</a>
		</div>
	);
}
