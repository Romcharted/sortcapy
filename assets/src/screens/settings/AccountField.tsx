/**
 * External dependencies
 */
import { Lock } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { isAccountId, type ProviderInfo } from '@/api/settings';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

/**
 * Account ID of a provider that puts one in its URL (Cloudflare). It is not
 * a secret, so it is shown back as it is.
 *
 * @param root0
 * @param root0.provider
 * @param root0.value
 * @param root0.onChange
 */
export function AccountField( {
	provider,
	value,
	onChange,
}: {
	provider: ProviderInfo;
	value: string;
	onChange: ( value: string ) => void;
} ) {
	const { account } = provider;
	const inputId = 'sortcapy-account-id';
	const helpId = 'sortcapy-account-id-help';
	const invalid = value.trim() !== '' && ! isAccountId( value );

	if ( account.constant_defined ) {
		return (
			<div className="sc:flex sc:flex-col sc:gap-2">
				<Label htmlFor={ inputId }>
					{ __( 'Account ID', 'sortcapy' ) }
				</Label>
				<div className="sc:flex sc:items-center sc:gap-2">
					<Input
						id={ inputId }
						value={ account.account_id ?? '' }
						readOnly
						aria-readonly="true"
						aria-describedby={ helpId }
						className="sc:max-w-md sc:bg-muted sc:font-mono"
						data-testid="sortcapy-account-readonly"
					/>
					<Lock
						className="sc:size-4 sc:text-muted-foreground"
						aria-hidden="true"
					/>
				</div>
				<p
					id={ helpId }
					className="sc:text-sm sc:text-muted-foreground"
				>
					{ sprintf(
						/* translators: %s: PHP constant name. */
						__(
							'The account ID comes from the %s constant. To change it, edit wp-config.php.',
							'sortcapy'
						),
						account.constant_name ?? ''
					) }
				</p>
			</div>
		);
	}

	return (
		<div className="sc:flex sc:flex-col sc:gap-2">
			<Label htmlFor={ inputId }>
				{ __( 'Account ID', 'sortcapy' ) }
			</Label>
			<Input
				id={ inputId }
				value={ value }
				onChange={ ( event ) => onChange( event.target.value ) }
				placeholder="0123456789abcdef0123456789abcdef"
				autoComplete="off"
				spellCheck={ false }
				autoCapitalize="off"
				autoCorrect="off"
				aria-invalid={ invalid }
				aria-describedby={ helpId }
				className="sc:max-w-md sc:font-mono sc:max-sm:h-11"
				data-testid="sortcapy-account-input"
			/>
			<p id={ helpId } className="sc:text-sm sc:text-muted-foreground">
				{ __(
					'The 32 characters shown in the Cloudflare dashboard, under Account home or in the address bar. It is not a secret.',
					'sortcapy'
				) }
			</p>
			{ invalid && (
				<p className="sc:text-sm sc:text-destructive">
					{ __(
						'An account ID has 32 characters, digits and letters a to f.',
						'sortcapy'
					) }
				</p>
			) }
		</div>
	);
}
