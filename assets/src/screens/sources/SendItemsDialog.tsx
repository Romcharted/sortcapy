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
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';

const TRIGGER = 'sc:cursor-pointer sc:bg-transparent sc:px-3';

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
 * an ability.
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
							'The answer gives the category, the confidence and what to do: accept, reject or review. The integration must be on.',
							'sortcapy'
						) }
					</DialogDescription>
				</DialogHeader>

				<Tabs defaultValue="ability" className="sc:min-w-0 sc:gap-4">
					<TabsList className="sc:max-sm:w-full sc:max-sm:group-data-[orientation=horizontal]/tabs:h-11">
						<TabsTrigger value="ability" className={ TRIGGER }>
							{ __( 'Zapier, Make, n8n', 'sortcapy' ) }
						</TabsTrigger>
						<TabsTrigger value="rest" className={ TRIGGER }>
							{ __( 'REST API', 'sortcapy' ) }
						</TabsTrigger>
						<TabsTrigger value="php" className={ TRIGGER }>
							{ __( 'PHP', 'sortcapy' ) }
						</TabsTrigger>
					</TabsList>
					<TabsContent
						value="ability"
						className="sc:flex sc:min-w-0 sc:flex-col sc:gap-4"
					>
						<Snippet
							id="sortcapy-snippet-ability-url"
							title={ __( 'Address (POST)', 'sortcapy' ) }
							help={ __(
								'Sign in with an application password (Basic Auth). An AI agent can call the same ability, sortcapy/submit.',
								'sortcapy'
							) }
							code={ code.abilityUrl }
						/>
						<Snippet
							id="sortcapy-snippet-ability"
							title={ __( 'Body (JSON)', 'sortcapy' ) }
							help={ __(
								'Replace the text and the reference with the fields of your tool.',
								'sortcapy'
							) }
							code={ code.ability }
						/>
					</TabsContent>
					<TabsContent value="rest" className="sc:min-w-0">
						<Snippet
							id="sortcapy-snippet-rest"
							title={ __( 'Command', 'sortcapy' ) }
							help={ __(
								'"async" answers 202 with the item number; GET the same address followed by /{item number} for the result. A user reads only the results of the items it sent.',
								'sortcapy'
							) }
							code={ code.rest }
						/>
					</TabsContent>
					<TabsContent value="php" className="sc:min-w-0">
						<Snippet
							id="sortcapy-snippet-php"
							title={ __( 'In a theme or a plugin', 'sortcapy' ) }
							help={ __(
								'Call it on init or later. "sync" answers within 3 seconds; "async" answers at once and the decision reaches the webhook.',
								'sortcapy'
							) }
							code={ code.php }
						/>
					</TabsContent>
				</Tabs>

				<div className="sc:flex sc:flex-col sc:gap-1 sc:text-xs sc:text-muted-foreground">
					<p className="sc:m-0">
						{ __(
							'Use the application password of a dedicated user with the "SortCapy integration" role, who may send items and nothing else.',
							'sortcapy'
						) }
					</p>
					<p className="sc:m-0">
						{ __(
							'E-mail addresses and phone numbers are masked before anything is sent to the model, names are not: leave them out, or mask them in PHP with the sortcapy/custom/masked_text filter.',
							'sortcapy'
						) }
					</p>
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
