/**
 * External dependencies
 */
import { useState } from 'react';
import { CircleAlert, ExternalLink, KeyRound, Lock } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { ProviderInfo } from '@/api/settings';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
	Dialog,
	DialogClose,
	DialogContent,
	DialogDescription,
	DialogFooter,
	DialogHeader,
	DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

/**
 * The key field. A saved key is never shown again, not even masked: only its
 * fingerprint. A key defined in wp-config.php makes the field read-only.
 * @param root0
 * @param root0.provider
 * @param root0.draft
 * @param root0.onDraftChange
 * @param root0.onRemove
 * @param root0.busy
 */
export function ApiKeyField( {
	provider,
	draft,
	onDraftChange,
	onRemove,
	busy,
}: {
	provider: ProviderInfo;
	draft: string;
	onDraftChange: ( value: string ) => void;
	onRemove: () => void;
	busy: boolean;
} ) {
	const [ confirmOpen, setConfirmOpen ] = useState( false );
	const { key } = provider;
	// The network key is a network administrator's: the site cannot remove
	// it, only replace it with a key of its own.
	const fromNetwork = key.source === 'network';
	const ownKey = key.has_key && ! fromNetwork;
	const inputId = 'sortcapy-api-key';
	const helpId = 'sortcapy-api-key-help';

	if ( key.source === 'constant' ) {
		return (
			<div className="sc:flex sc:flex-col sc:gap-2">
				<Label htmlFor={ inputId }>
					{ __( 'API key', 'sortcapy' ) }
				</Label>
				<div className="sc:flex sc:items-center sc:gap-2">
					<Input
						id={ inputId }
						value={ __( 'Defined in wp-config.php', 'sortcapy' ) }
						readOnly
						aria-readonly="true"
						aria-describedby={ helpId }
						className="sc:max-w-md sc:bg-muted"
						data-testid="sortcapy-key-readonly"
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
							'The key comes from the %s constant. To change it, edit wp-config.php.',
							'sortcapy'
						),
						key.constant_name
					) }
				</p>
				<Fingerprint value={ key.fingerprint } />
			</div>
		);
	}

	return (
		<div className="sc:flex sc:flex-col sc:gap-2">
			{ key.status === 'undecryptable' && (
				<Alert
					variant="destructive"
					data-testid="sortcapy-key-undecryptable"
				>
					<CircleAlert aria-hidden="true" />
					<AlertTitle>
						{ fromNetwork
							? __(
									'The network key cannot be decrypted',
									'sortcapy'
								)
							: __(
									'The saved key cannot be decrypted',
									'sortcapy'
								) }
					</AlertTitle>
					<AlertDescription>
						{ fromNetwork
							? __(
									'The security keys changed since a network administrator saved it. Ask them to enter it again in Network Admin > SortCapy, or save a key of your own.',
									'sortcapy'
								)
							: __(
									'The site’s security keys changed since the key was saved. Enter the key again.',
									'sortcapy'
								) }
					</AlertDescription>
				</Alert>
			) }

			{ fromNetwork && key.has_key && (
				<Badge
					variant="outline"
					className="sc:w-fit sc:gap-1.5"
					data-testid="sortcapy-key-network"
				>
					<KeyRound aria-hidden="true" />
					{ sprintf(
						/* translators: %s: 8 hexadecimal characters identifying the key. */
						__( 'Network key · fingerprint %s', 'sortcapy' ),
						key.fingerprint ?? ''
					) }
				</Badge>
			) }

			<Label htmlFor={ inputId }>
				{ ownKey && __( 'Replace the API key', 'sortcapy' ) }
				{ fromNetwork && __( 'API key of this site', 'sortcapy' ) }
				{ ! key.has_key &&
					! fromNetwork &&
					__( 'API key', 'sortcapy' ) }
			</Label>
			<Input
				id={ inputId }
				type="password"
				value={ draft }
				onChange={ ( event ) => onDraftChange( event.target.value ) }
				placeholder={
					ownKey
						? __( 'Leave empty to keep the saved key', 'sortcapy' )
						: __( 'Paste your key', 'sortcapy' )
				}
				autoComplete="new-password"
				spellCheck={ false }
				autoCapitalize="off"
				autoCorrect="off"
				aria-describedby={ helpId }
				className="sc:max-w-md sc:max-sm:h-11"
				data-testid="sortcapy-key-input"
			/>
			<div
				id={ helpId }
				className="sc:flex sc:flex-col sc:gap-1 sc:text-sm sc:text-muted-foreground"
			>
				<p>
					{ __(
						'The key is encrypted before it is saved and is never displayed again.',
						'sortcapy'
					) }{ ' ' }
					<a
						href={ provider.key_url }
						target="_blank"
						rel="noopener noreferrer"
						className="sc:inline-flex sc:min-h-6 sc:items-center sc:gap-1 sc:text-primary sc:underline sc:underline-offset-4"
					>
						{ sprintf(
							/* translators: %s: provider name. */
							__( 'Create a key on %s', 'sortcapy' ),
							provider.label
						) }
						<ExternalLink
							className="sc:size-3"
							aria-hidden="true"
						/>
						<span className="sc:sr-only">
							{ __( '(opens in a new tab)', 'sortcapy' ) }
						</span>
					</a>
				</p>
				{ provider.id === 'cloudflare' && (
					<p data-testid="sortcapy-key-cloudflare-hint">
						{ __(
							'For Cloudflare, create an API token with the Account › Workers AI › Read permission, limited to this account.',
							'sortcapy'
						) }
					</p>
				) }
				<p>
					{ __(
						'More secure: define the key in wp-config.php, and it never touches the database:',
						'sortcapy'
					) }{ ' ' }
					<code className="sc:rounded sc:bg-muted sc:px-1 sc:py-0.5 sc:font-mono sc:text-xs">
						{ `define( '${ key.constant_name }', '…' );` }
					</code>
				</p>
			</div>

			{ ownKey && (
				<div className="sc:flex sc:flex-wrap sc:items-center sc:gap-2">
					<Fingerprint value={ key.fingerprint } />
					<Dialog
						open={ confirmOpen }
						onOpenChange={ setConfirmOpen }
					>
						<Button
							type="button"
							variant="ghost"
							size="sm"
							className="sc:max-sm:h-11"
							disabled={ busy }
							onClick={ () => setConfirmOpen( true ) }
						>
							{ __( 'Remove key', 'sortcapy' ) }
						</Button>
						<DialogContent data-testid="sortcapy-remove-key-dialog">
							<DialogHeader>
								<DialogTitle>
									{ __(
										'Remove the saved key?',
										'sortcapy'
									) }
								</DialogTitle>
								<DialogDescription>
									{ sprintf(
										/* translators: %s: provider name. */
										__(
											'SortCapy will stop calling %s until you enter a key again.',
											'sortcapy'
										),
										provider.label
									) }
								</DialogDescription>
							</DialogHeader>
							<DialogFooter>
								<DialogClose asChild>
									<Button variant="outline">
										{ __( 'Cancel', 'sortcapy' ) }
									</Button>
								</DialogClose>
								<Button
									variant="destructive"
									onClick={ () => {
										setConfirmOpen( false );
										onRemove();
									} }
								>
									{ __( 'Remove key', 'sortcapy' ) }
								</Button>
							</DialogFooter>
						</DialogContent>
					</Dialog>
				</div>
			) }
		</div>
	);
}

function Fingerprint( { value }: { value: string | null } ) {
	if ( ! value ) {
		return null;
	}
	return (
		<Badge
			variant="outline"
			className="sc:w-fit sc:gap-1.5"
			data-testid="sortcapy-key-fingerprint"
		>
			<KeyRound aria-hidden="true" />
			{ sprintf(
				/* translators: %s: 8 hexadecimal characters identifying the key. */
				__( 'Key saved · fingerprint %s', 'sortcapy' ),
				value
			) }
		</Badge>
	);
}
