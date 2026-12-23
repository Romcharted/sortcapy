/**
 * External dependencies
 */
import { useEffect, useId, useState } from 'react';
import { CircleAlert } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	fetchUsage,
	HEARD,
	saveUsage,
	type Heard,
	type UsageState,
} from '@/api/usage';
import { useToast } from '@/components/Toaster';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import {
	Dialog,
	DialogContent,
	DialogDescription,
	DialogHeader,
	DialogTitle,
	DialogTrigger,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import {
	Select,
	SelectContent,
	SelectItem,
	SelectTrigger,
	SelectValue,
} from '@/components/ui/select';
import { errorMessage } from '@/lib/errors';

/** Radix refuses an empty value: "no answer" needs one of its own. */
const NO_ANSWER = 'none';

function heardLabel( heard: Heard ): string {
	const labels: Record< Heard, string > = {
		wordpress_org: __( 'WordPress plugin directory', 'sortcapy' ),
		search: __( 'Search engine', 'sortcapy' ),
		ai_assistant: __( 'AI assistant', 'sortcapy' ),
		article: __( 'Article or blog', 'sortcapy' ),
		social: __( 'Social network', 'sortcapy' ),
		video: __( 'Video', 'sortcapy' ),
		friend: __( 'Friend or colleague', 'sortcapy' ),
		other: __( 'Other', 'sortcapy' ),
	};
	return labels[ heard ];
}

/**
 * The consent to share anonymous usage statistics: off until the box is
 * ticked, saved at once, with the exact content of a summary one click away.
 * Shows nothing while it loads or if it cannot load: it is never in the way.
 */
export function UsageStatistics() {
	const id = useId();
	const toast = useToast();
	const [ usage, setUsage ] = useState< UsageState | null >( null );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState< string | null >( null );

	useEffect( () => {
		let cancelled = false;
		fetchUsage()
			.then( ( state ) => ! cancelled && setUsage( state ) )
			.catch( () => undefined );
		return () => {
			cancelled = true;
		};
	}, [] );

	if ( ! usage ) {
		return null;
	}

	const save = async ( update: Parameters< typeof saveUsage >[ 0 ] ) => {
		setBusy( true );
		setError( null );
		try {
			setUsage( await saveUsage( update ) );
			toast( { title: __( 'Your choice is saved.', 'sortcapy' ) } );
		} catch ( caught ) {
			setError(
				errorMessage(
					caught,
					__( 'Your choice could not be saved.', 'sortcapy' )
				)
			);
		} finally {
			setBusy( false );
		}
	};

	return (
		<Card data-testid="sortcapy-usage">
			<CardContent className="sc:flex sc:flex-col sc:gap-3">
				<div className="sc:flex sc:flex-wrap sc:items-center sc:justify-between sc:gap-x-6 sc:gap-y-2">
					<div className="sc:flex sc:items-center sc:gap-3">
						<Checkbox
							id={ `${ id }-share` }
							checked={ usage.enabled }
							disabled={ busy }
							onCheckedChange={ ( checked ) =>
								void save( { enabled: checked === true } )
							}
							aria-describedby={ `${ id }-help` }
						/>
						<Label
							htmlFor={ `${ id }-share` }
							className="sc:font-semibold"
						>
							{ __(
								'Share anonymous usage statistics',
								'sortcapy'
							) }
						</Label>
					</div>
					<Dialog>
						<DialogTrigger asChild>
							<Button
								type="button"
								variant="ghost"
								size="sm"
								className="sc:max-sm:-ml-3 sc:max-sm:h-11"
							>
								{ __( 'See what is sent', 'sortcapy' ) }
							</Button>
						</DialogTrigger>
						<DialogContent>
							<DialogHeader>
								<DialogTitle>
									{ __( 'What is sent', 'sortcapy' ) }
								</DialogTitle>
								<DialogDescription>
									{ __(
										'Once a week, only if the box is ticked. This is the whole content of a summary sent today.',
										'sortcapy'
									) }
								</DialogDescription>
							</DialogHeader>
							<pre
								// A scrollable area must be reachable with the keyboard.

								tabIndex={ 0 }
								className="sc:m-0 sc:max-h-80 sc:overflow-auto sc:rounded-md sc:bg-muted sc:p-4 sc:text-xs"
							>
								{ `POST ${ usage.endpoint }\n\n${ JSON.stringify( usage.preview, null, 2 ) }` }
							</pre>
						</DialogContent>
					</Dialog>
				</div>
				<p
					id={ `${ id }-help` }
					className="sc:text-sm sc:text-muted-foreground"
				>
					{ __(
						'Versions, integrations turned on and rounded volumes. Never a message, an address or the name of the site. Off by default.',
						'sortcapy'
					) }
				</p>
				<div className="sc:flex sc:flex-wrap sc:items-center sc:gap-3">
					<Label htmlFor={ `${ id }-heard` }>
						{ __(
							'How did you hear about SortCapy? (optional)',
							'sortcapy'
						) }
					</Label>
					<Select
						value={ usage.heard || NO_ANSWER }
						onValueChange={ ( value ) =>
							void save( {
								heard:
									value === NO_ANSWER
										? ''
										: ( value as Heard ),
							} )
						}
						disabled={ busy }
					>
						<SelectTrigger
							id={ `${ id }-heard` }
							className="sc:w-64 sc:max-w-full sc:max-sm:data-[size=default]:h-11"
						>
							<SelectValue />
						</SelectTrigger>
						<SelectContent>
							<SelectItem value={ NO_ANSWER }>
								{ __( 'No answer', 'sortcapy' ) }
							</SelectItem>
							{ HEARD.map( ( heard ) => (
								<SelectItem key={ heard } value={ heard }>
									{ heardLabel( heard ) }
								</SelectItem>
							) ) }
						</SelectContent>
					</Select>
				</div>
				{ error && (
					<Alert variant="destructive">
						<CircleAlert aria-hidden="true" />
						<AlertDescription>{ error }</AlertDescription>
					</Alert>
				) }
			</CardContent>
		</Card>
	);
}
