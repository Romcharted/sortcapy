/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { ProviderId, ProviderInfo } from '@/api/settings';
import { Badge } from '@/components/ui/badge';
import { Label } from '@/components/ui/label';
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';
import { cn } from '@/lib/utils';
import { providerDescription } from './providerText';

export function ProviderPicker( {
	providers,
	value,
	onChange,
}: {
	providers: ProviderInfo[];
	value: ProviderId;
	onChange: ( id: ProviderId ) => void;
} ) {
	return (
		<RadioGroup
			value={ value }
			onValueChange={ ( id ) => onChange( id as ProviderId ) }
			aria-label={ __( 'Provider', 'sortcapy' ) }
			className="sc:grid-cols-1 sc:md:grid-cols-2 sc:xl:grid-cols-4"
		>
			{ providers.map( ( provider ) => {
				const id = `sortcapy-provider-${ provider.id }`;
				return (
					<Label
						key={ provider.id }
						htmlFor={ id }
						className={ cn(
							'sc:flex sc:cursor-pointer sc:flex-col sc:items-start sc:gap-2 sc:rounded-lg sc:border sc:p-4 sc:leading-normal sc:font-normal sc:transition-colors sc:hover:bg-accent/50',
							value === provider.id &&
								'sc:border-primary sc:bg-accent/40'
						) }
					>
						<span className="sc:flex sc:w-full sc:items-center sc:gap-2">
							<RadioGroupItem id={ id } value={ provider.id } />
							<span className="sc:font-semibold">
								{ provider.label }
							</span>
							{ provider.key.has_key && (
								<Badge
									variant="secondary"
									className="sc:ml-auto"
								>
									{ provider.key.source === 'constant' &&
										__( 'wp-config.php', 'sortcapy' ) }
									{ provider.key.source === 'database' &&
										__( 'Key saved', 'sortcapy' ) }
									{ provider.key.source === 'network' &&
										__( 'Network key', 'sortcapy' ) }
								</Badge>
							) }
						</span>
						<span className="sc:text-sm sc:text-muted-foreground">
							{ providerDescription( provider.id ) }
						</span>
					</Label>
				);
			} ) }
		</RadioGroup>
	);
}
