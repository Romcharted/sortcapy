/**
 * External dependencies
 */
import { useState } from 'react';
import { Check, Copy } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { SourceInfo } from '@/api/sources';
import { Button } from '@/components/ui/button';
import {
	Dialog,
	DialogContent,
	DialogDescription,
	DialogFooter,
	DialogHeader,
	DialogTitle,
} from '@/components/ui/dialog';

/** Where a user creates an application password. */
export const APPLICATION_PASSWORDS_URL =
	'profile.php#application-passwords-section';

/**
 * The three ways to send items to a custom Source, ready to copy.
 *
 * @param source Custom Source.
 */
export function snippets( source: SourceInfo ): {
	php: string;
	rest: string;
	ability: string;
	abilityUrl: string;
} {
	const itemsUrl = source.custom?.items_url ?? '';
	const ability = source.custom?.ability ?? 'sortcapy/submit';
	const base = itemsUrl.split( '/sortcapy/v1/' )[ 0 ] ?? '';
	const abilityUrl = `${ base }/wp-abilities/v1/abilities/${ ability }/run`;
	return {
		php: [
			`$result = sortcapy_classify(`,
			`\t'${ source.id }',`,
			`\t$text,`,
			`\tarray( 'channel' => 'chat' ),        // Context, optional.`,
			`\tarray( 'reference' => 'ticket-1234' ) // Options: reference, mode.`,
			`);`,
			`if ( ! is_wp_error( $result ) && 'reject' === $result['action'] ) {`,
			`\t// Drop the item.`,
			`}`,
		].join( '\n' ),
		rest: [
			`curl -X POST '${ itemsUrl }' \\`,
			`  -u 'USERNAME:APPLICATION PASSWORD' \\`,
			`  -H 'Content-Type: application/json' \\`,
			`  -d '{"text": "My invoice is wrong.", "reference": "ticket-1234", "mode": "sync"}'`,
		].join( '\n' ),
		ability: JSON.stringify(
			{
				input: {
					source: source.id,
					text: 'My invoice is wrong.',
					reference: 'ticket-1234',
				},
			},
			null,
			2
		),
		abilityUrl,
	};
}

function Snippet( {
	id,
	title,
	help,
	code,
}: {
	id: string;
	title: string;
	help: string;
	code: string;
} ) {
	const [ copied, setCopied ] = useState( false );
	const copy = async () => {
		try {
			await window.navigator.clipboard.writeText( code );
			setCopied( true );
			window.setTimeout( () => setCopied( false ), 2000 );
		} catch {
			// The browser refused (no permission): the text stays selectable.
		}
	};
	return (
		<section
			className="sc:flex sc:flex-col sc:gap-2"
			aria-labelledby={ `${ id }-title` }
			data-testid={ id }
		>
			<div className="sc:flex sc:items-center sc:justify-between sc:gap-2">
				<h3
					id={ `${ id }-title` }
					className="sc:m-0 sc:text-sm sc:font-semibold"
				>
					{ title }
				</h3>
				<Button
					type="button"
					variant="outline"
					size="sm"
					onClick={ () => void copy() }
				>
					{ copied ? (
						<Check aria-hidden="true" />
					) : (
						<Copy aria-hidden="true" />
					) }
					{ copied
						? __( 'Copied', 'sortcapy' )
						: __( 'Copy', 'sortcapy' ) }
				</Button>
			</div>
			<p className="sc:m-0 sc:text-xs sc:text-muted-foreground">
				{ help }
			</p>
			{ /* Wrapped for reading; Copy takes the text as written. */ }
			<pre className="sc:m-0 sc:rounded-md sc:bg-muted sc:p-3 sc:text-xs sc:leading-relaxed sc:break-all sc:whitespace-pre-wrap sc:[tab-size:4]">
				<code>{ code }</code>
			</pre>
		</section>
	);
}

/**
 * "How to send items" of a custom Source: a PHP function, a REST route and
 * an ability (lot 18 bis).
 *
 * @param props         Props.
 * @param props.source  Custom Source.
 * @param props.onClose Called when the dialog closes.
 */
export function SendItemsDialog( {
	source,
	onClose,
}: {
	source: SourceInfo;
	onClose: () => void;
} ) {
	const code = snippets( source );
	return (
		<Dialog
			open
			onOpenChange={ ( open ) => {
				if ( ! open ) {
					onClose();
				}
			} }
		>
			<DialogContent
				className="sc:max-h-[85vh] sc:overflow-y-auto sc:sm:max-w-2xl"
				data-testid="sortcapy-send-items-dialog"
			>
				<DialogHeader>
					<DialogTitle>
						{ __( 'How to send items', 'sortcapy' ) }
					</DialogTitle>
					<DialogDescription>
						{ __(
							"Each item is classified into this source's categories; the answer gives the category, the confidence, the action to take (accept, reject or review) and what SortCapy did. E-mail addresses and phone numbers are masked first, names are not: leave them out, or mask them in PHP with the sortcapy/custom/masked_text filter. The source must be on.",
							'sortcapy'
						) }
					</DialogDescription>
				</DialogHeader>

				<div className="sc:flex sc:min-w-0 sc:flex-col sc:gap-5">
					<Snippet
						id="sortcapy-snippet-php"
						title={ __(
							'From PHP (a theme or a plugin)',
							'sortcapy'
						) }
						help={ __(
							'Call it on init or later. "sync" answers within 3 seconds; "async" answers at once and the decision reaches the webhook.',
							'sortcapy'
						) }
						code={ code.php }
					/>
					<Snippet
						id="sortcapy-snippet-rest"
						title={ __( 'Through the REST API', 'sortcapy' ) }
						help={ __(
							'Sign in with an application password of a dedicated user with the "SortCapy integration" role, who may send items and nothing else (an administrator works too). "async" answers 202 with the item number; GET the same address followed by /{item number} for the result. Such a user reads only the results of the items it sent.',
							'sortcapy'
						) }
						code={ code.rest }
					/>
					<Snippet
						id="sortcapy-snippet-ability"
						title={ __(
							'From Zapier, Make, n8n or an AI agent',
							'sortcapy'
						) }
						help={ `${ __(
							'POST this body to the sortcapy/submit ability, with the same application password:',
							'sortcapy'
						) } ${ code.abilityUrl }` }
						code={ code.ability }
					/>
				</div>

				<DialogFooter className="sc:sm:justify-between">
					<a
						href={ APPLICATION_PASSWORDS_URL }
						className="sc:self-center sc:text-sm sc:font-medium sc:underline"
					>
						{ __( 'Create an application password', 'sortcapy' ) }
					</a>
					<Button type="button" onClick={ onClose }>
						{ __( 'Close', 'sortcapy' ) }
					</Button>
				</DialogFooter>
			</DialogContent>
		</Dialog>
	);
}
