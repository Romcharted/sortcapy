/**
 * External dependencies
 */
import type { ReactNode } from 'react';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	CONNECTOR,
	type ProviderId,
	type ProviderInfo,
	type SelectedProvider,
} from '@/api/settings';
import { Badge } from '@/components/ui/badge';
import { Label } from '@/components/ui/label';
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';
import { cn } from '@/lib/utils';
import { providerDescription } from './providerText';

/**
 * The providers side by side. Where the site can use it, the AI connector of
 * WordPress is one more choice.
 *
 * @param root0
 * @param root0.providers
 * @param root0.value
 * @param root0.onChange
 * @param root0.connector Whether to offer the connector.
 * @param root0.className
 */
export function ProviderPicker< Value extends SelectedProvider = ProviderId >( {
	providers,
	value,
	onChange,
	connector = false,
	className,
}: {
	providers: ProviderInfo[];
	value: Value;
	onChange: ( id: Value ) => void;
	connector?: boolean;
	className?: string;
} ) {
	return (
		<RadioGroup
			value={ value }
			onValueChange={ ( id ) => onChange( id as Value ) }
			aria-label={ __( 'Provider', 'sortcapy' ) }
			className={ cn(
				'sc:grid-cols-1 sc:md:grid-cols-2 sc:xl:grid-cols-4',
				className
			) }
		>
			{ providers.map( ( provider ) => (
				<Choice
					key={ provider.id }
					id={ provider.id }
					label={ provider.label }
					description={ providerDescription( provider.id ) }
					selected={ value === provider.id }
				>
					{ provider.key.has_key && (
						<Badge variant="secondary" className="sc:ml-auto">
							{ provider.key.source === 'constant' &&
								__( 'wp-config.php', 'sortcapy' ) }
							{ provider.key.source === 'database' &&
								__( 'Key saved', 'sortcapy' ) }
							{ provider.key.source === 'network' &&
								__( 'Network key', 'sortcapy' ) }
						</Badge>
					) }
				</Choice>
			) ) }
			{ connector && (
				<Choice
					id={ CONNECTOR }
					label={ __( 'WordPress AI connector', 'sortcapy' ) }
					description={ __(
						'The AI provider already set up in WordPress, under Settings > Connectors. No SortCapy key.',
						'sortcapy'
					) }
					selected={ value === CONNECTOR }
				/>
			) }
		</RadioGroup>
	);
}

function Choice( {
	id,
	label,
	description,
	selected,
	children,
}: {
	id: SelectedProvider;
	label: string;
	description: string;
	selected: boolean;
	children?: ReactNode;
} ) {
	const inputId = `sortcapy-provider-${ id }`;
	return (
		<Label
			htmlFor={ inputId }
			className={ cn(
				'sc:flex sc:cursor-pointer sc:flex-col sc:items-start sc:gap-2 sc:rounded-lg sc:border sc:p-4 sc:leading-normal sc:font-normal sc:transition-colors sc:hover:bg-accent/50',
				selected && 'sc:border-primary sc:bg-accent/40'
			) }
		>
			<span className="sc:flex sc:w-full sc:items-center sc:gap-2">
				<RadioGroupItem id={ inputId } value={ id } />
				<span className="sc:font-semibold">{ label }</span>
				{ children }
			</span>
			<span className="sc:text-sm sc:text-muted-foreground">
				{ description }
			</span>
		</Label>
	);
}
