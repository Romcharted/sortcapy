/**
 * External dependencies
 */
import { useEffect, useRef, useState } from 'react';
import { CircleAlert, Loader2, Sparkles } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type {
	EditorConfig,
	EditorStatus,
	Suggestion,
	SuggestResponse,
} from '@/api/editor';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { costOrBilledBy } from '@/lib/billing';
import { errorMessage } from '@/lib/errors';
import { formatCost, formatPercent } from '@/lib/format';
import { estimateNanos, hasText, signature, type DraftText } from './draft';

export interface SuggestPanelProps {
	config: EditorConfig;
	/** Content on screen. */
	draft: DraftText;
	/** Whether a suggested term is checked in the editor. */
	isChecked: ( suggestion: Suggestion ) => boolean;
	/** Checks (add) or unchecks a term in the editor; nothing is saved. */
	onToggle: ( suggestion: Suggestion, add: boolean ) => void;
	/** Sends the content on screen (src/Rest/EditorController.php). */
	request: ( signal: AbortSignal ) => Promise< SuggestResponse >;
	/** Current time in milliseconds (tests). */
	now?: () => number;
}

type Run =
	| { status: 'idle' }
	| { status: 'loading' }
	| { status: 'done'; result: SuggestResponse; basedOn: string }
	| { status: 'error'; message: string };

/** Error codes of the route that change what the panel can do. */
const BLOCKING: Record< string, EditorStatus > = {
	sortcapy_editor_off: 'off',
	sortcapy_demo_mode: 'demo',
	sortcapy_not_configured: 'no_key',
	sortcapy_circuit_open: 'paused',
	sortcapy_key_refused: 'key_refused',
};

/**
 * Reads an apiFetch rejection: its code and the time calls resume.
 *
 * @param error Rejection value.
 */
function readError( error: unknown ): { code: string; until: number | null } {
	const value = ( error ?? {} ) as {
		code?: unknown;
		data?: { until?: unknown };
	};
	return {
		code: typeof value.code === 'string' ? value.code : '',
		until: typeof value.data?.until === 'number' ? value.data.until : null,
	};
}

/**
 * Why the button is off, in a sentence, or null when it is on.
 *
 * @param status      Status.
 * @param pausedUntil Unix time the calls resume.
 * @param settingsUrl SortCapy > Settings, '' when the person cannot open it.
 */
function blockedMessage(
	status: EditorStatus,
	pausedUntil: number | null,
	settingsUrl: string
): string | null {
	switch ( status ) {
		case 'off':
			return __(
				'Suggestions in the editor are turned off in SortCapy > Sources.',
				'sortcapy'
			);
		case 'demo':
			return __(
				'SortCapy is in demo mode: it needs an API key to suggest terms.',
				'sortcapy'
			);
		case 'no_key':
			return settingsUrl !== ''
				? __(
						'SortCapy needs an API key to suggest terms.',
						'sortcapy'
					)
				: __(
						'SortCapy needs an API key to suggest terms: ask an administrator to add one in SortCapy > Settings.',
						'sortcapy'
					);
		case 'key_refused':
			return __(
				'The provider refused the API key, so SortCapy paused its requests. Check the key in SortCapy > Settings.',
				'sortcapy'
			);
		case 'paused':
			return pausedUntil !== null
				? sprintf(
						/* translators: %s: time, such as 14:32. */
						__(
							'The provider was failing, so SortCapy paused its requests until %s.',
							'sortcapy'
						),
						new Date( pausedUntil * 1000 ).toLocaleTimeString( [], {
							hour: '2-digit',
							minute: '2-digit',
						} )
					)
				: __(
						'The provider was failing, so SortCapy paused its requests for a few minutes.',
						'sortcapy'
					);
		default:
			return null;
	}
}

/**
 * The SortCapy panel of the block editor (lot 20.4): suggests terms for the
 * content on screen when the author asks, with their probability, and adds
 * one in a click. Nothing is automatic and nothing is saved by the panel.
 *
 * @param props Props.
 */
export function SuggestPanel( props: SuggestPanelProps ) {
	const { config, draft, isChecked, onToggle, request } = props;
	const now = props.now ?? Date.now;
	const [ run, setRun ] = useState< Run >( { status: 'idle' } );
	const [ status, setStatus ] = useState< EditorStatus >( config.status );
	const [ pausedUntil, setPausedUntil ] = useState( config.pausedUntil );
	const [ , setTick ] = useState( 0 );
	const controller = useRef< AbortController | null >( null );

	useEffect( () => () => controller.current?.abort(), [] );

	// A pause ends on its own: check again every 15 seconds while it lasts.
	const pauseOver =
		status === 'paused' &&
		pausedUntil !== null &&
		pausedUntil * 1000 <= now();
	useEffect( () => {
		if ( status !== 'paused' || pauseOver ) {
			return undefined;
		}
		const timer = window.setInterval(
			() => setTick( ( tick ) => tick + 1 ),
			15000
		);
		return () => window.clearInterval( timer );
	}, [ status, pauseOver ] );

	const effective: EditorStatus = pauseOver ? 'ready' : status;
	const blocked = blockedMessage(
		effective,
		pausedUntil,
		config.settingsUrl
	);
	const writable = hasText( draft );
	const loading = run.status === 'loading';
	const stale = run.status === 'done' && run.basedOn !== signature( draft );

	const suggest = async () => {
		controller.current?.abort();
		const current = new AbortController();
		controller.current = current;
		const basedOn = signature( draft );
		setRun( { status: 'loading' } );
		try {
			const result = await request( current.signal );
			if ( ! current.signal.aborted ) {
				setStatus( 'ready' );
				setRun( { status: 'done', result, basedOn } );
			}
		} catch ( error ) {
			if ( current.signal.aborted ) {
				return;
			}
			const { code, until } = readError( error );
			const next = BLOCKING[ code ];
			if ( next ) {
				setStatus( next );
				setPausedUntil( until );
			}
			setRun( {
				status: 'error',
				message: errorMessage(
					error,
					__( 'SortCapy could not suggest terms.', 'sortcapy' )
				),
			} );
		}
	};

	const estimate = estimateNanos( draft, config );
	let costLine: string;
	if ( config.billedBy !== '' ) {
		costLine = sprintf(
			/* translators: %s: provider name, such as OpenAI. */
			__( 'Each suggestion is one request, billed by %s.', 'sortcapy' ),
			config.billedBy
		);
	} else if ( estimate === null ) {
		costLine = __(
			'Each suggestion is one request to the model.',
			'sortcapy'
		);
	} else {
		costLine = sprintf(
			/* translators: %s: cost in US dollars, such as $0.00002. */
			__( 'About %s per suggestion.', 'sortcapy' ),
			formatCost( estimate )
		);
	}

	let announcement = '';
	if ( run.status === 'loading' ) {
		announcement = __( 'Asking SortCapy…', 'sortcapy' );
	} else if ( run.status === 'done' ) {
		const count = run.result.suggestions.length;
		announcement =
			count === 0
				? __( 'No term fits this content well yet.', 'sortcapy' )
				: sprintf(
						/* translators: %d: number of terms. */
						_n(
							'%d term suggested.',
							'%d terms suggested.',
							count,
							'sortcapy'
						),
						count
					);
	}

	return (
		<div className="sc:flex sc:flex-col sc:gap-3">
			<p className="sc:text-muted-foreground">
				{ __(
					'SortCapy suggests terms for what you are writing. Nothing changes until you add a term and save.',
					'sortcapy'
				) }
			</p>

			{ blocked !== null && (
				<Alert>
					<CircleAlert aria-hidden="true" />
					<AlertDescription>
						<p>{ blocked }</p>
						{ ( effective === 'no_key' ||
							effective === 'key_refused' ||
							effective === 'demo' ) &&
							config.settingsUrl !== '' && (
								<a
									href={ config.settingsUrl }
									className="sc:font-medium sc:text-primary sc:underline"
								>
									{ __(
										'Open SortCapy settings',
										'sortcapy'
									) }
								</a>
							) }
					</AlertDescription>
				</Alert>
			) }

			<div className="sc:flex sc:flex-col sc:gap-1">
				<Button
					type="button"
					onClick={ suggest }
					disabled={ blocked !== null || ! writable || loading }
					aria-busy={ loading }
					aria-describedby="sortcapy-suggest-help"
					className="sc:w-full"
				>
					{ loading ? (
						<Loader2
							aria-hidden="true"
							className="sc:animate-spin sc:motion-reduce:animate-none"
						/>
					) : (
						<Sparkles aria-hidden="true" />
					) }
					{ loading && __( 'Suggesting…', 'sortcapy' ) }
					{ ! loading &&
						( stale
							? __( 'Suggest again', 'sortcapy' )
							: __( 'Suggest terms', 'sortcapy' ) ) }
				</Button>
				<p
					id="sortcapy-suggest-help"
					className="sc:text-xs sc:text-muted-foreground"
				>
					{ writable
						? costLine
						: __(
								'Write a title or a few sentences first.',
								'sortcapy'
							) }
					{ writable &&
						config.images &&
						draft.featuredMedia > 0 &&
						' ' +
							__(
								'The featured image goes with it.',
								'sortcapy'
							) }
				</p>
			</div>

			<p role="status" className="sc:text-sm sc:font-medium">
				{ announcement }
			</p>

			{ run.status === 'error' && (
				<Alert variant="destructive">
					<CircleAlert aria-hidden="true" />
					<AlertDescription>{ run.message }</AlertDescription>
				</Alert>
			) }

			{ run.status === 'done' && (
				<Results
					result={ run.result }
					stale={ stale }
					many={ config.taxonomies.length > 1 }
					billedBy={ config.billedBy }
					isChecked={ isChecked }
					onToggle={ onToggle }
				/>
			) }
		</div>
	);
}

/**
 * The suggested terms, then what the request cost.
 *
 * @param root0           Props.
 * @param root0.result    Answer of the route.
 * @param root0.stale     The text changed since.
 * @param root0.many      Several taxonomies are offered (name them).
 * @param root0.billedBy  Who bills the requests, '' with a SortCapy key.
 * @param root0.isChecked Whether a term is checked in the editor.
 * @param root0.onToggle  Checks or unchecks a term.
 */
function Results( {
	result,
	stale,
	many,
	billedBy,
	isChecked,
	onToggle,
}: {
	result: SuggestResponse;
	stale: boolean;
	many: boolean;
	billedBy: string;
	isChecked: SuggestPanelProps[ 'isChecked' ];
	onToggle: SuggestPanelProps[ 'onToggle' ];
} ) {
	return (
		<div className="sc:flex sc:flex-col sc:gap-2">
			{ stale && (
				<p className="sc:text-xs sc:text-muted-foreground">
					{ __(
						'The text changed since these suggestions.',
						'sortcapy'
					) }
				</p>
			) }
			{ result.none && (
				<p className="sc:text-muted-foreground">
					{ __(
						'The model found that none of the terms fits well.',
						'sortcapy'
					) }
				</p>
			) }
			{ result.suggestions.length > 0 && (
				<ul
					className="sc:flex sc:flex-col sc:gap-2"
					aria-label={ __( 'Suggested terms', 'sortcapy' ) }
				>
					{ result.suggestions.map( ( suggestion ) => {
						const checked = isChecked( suggestion );
						return (
							<li
								key={ `${ suggestion.taxonomy }:${ suggestion.term_id }` }
								className="sc:flex sc:flex-col sc:gap-1 sc:rounded-md sc:border sc:p-2"
							>
								<div className="sc:flex sc:items-center sc:justify-between sc:gap-2">
									<span className="sc:min-w-0 sc:break-words sc:font-medium">
										{ suggestion.path }
									</span>
									<Button
										type="button"
										size="xs"
										variant={
											checked ? 'secondary' : 'outline'
										}
										onClick={ () =>
											onToggle( suggestion, ! checked )
										}
										aria-label={
											checked
												? sprintf(
														/* translators: 1: term name, 2: taxonomy, such as Category. */
														__(
															'Remove “%1$s” (%2$s)',
															'sortcapy'
														),
														suggestion.path,
														suggestion.taxonomy_label
													)
												: sprintf(
														/* translators: 1: term name, 2: taxonomy, such as Category. */
														__(
															'Add “%1$s” (%2$s)',
															'sortcapy'
														),
														suggestion.path,
														suggestion.taxonomy_label
													)
										}
									>
										{ checked
											? __( 'Remove', 'sortcapy' )
											: __( 'Add', 'sortcapy' ) }
									</Button>
								</div>
								<div className="sc:flex sc:flex-wrap sc:items-center sc:gap-1">
									<span className="sc:text-xs sc:tabular-nums">
										{ formatPercent(
											suggestion.probability
										) }
									</span>
									{ suggestion.best && (
										<Badge variant="secondary">
											{ __( 'Best match', 'sortcapy' ) }
										</Badge>
									) }
									{ many && (
										<Badge variant="outline">
											{ suggestion.taxonomy_label }
										</Badge>
									) }
									{ checked && (
										<Badge variant="outline">
											{ __( 'Added', 'sortcapy' ) }
										</Badge>
									) }
								</div>
								<div
									aria-hidden="true"
									className="sc:h-1 sc:w-full sc:overflow-hidden sc:rounded-full sc:bg-muted"
								>
									<div
										className="sc:h-full sc:rounded-full sc:bg-primary"
										style={ {
											width: `${ Math.round(
												suggestion.probability * 100
											) }%`,
										} }
									/>
								</div>
							</li>
						);
					} ) }
				</ul>
			) }
			<p className="sc:text-xs sc:text-muted-foreground">
				{ result.cached
					? __(
							'Same content as a moment ago: no new request.',
							'sortcapy'
						)
					: sprintf(
							/* translators: 1: cost, such as $0.00002, 2: model name. */
							__( 'Cost: %1$s, %2$s.', 'sortcapy' ),
							costOrBilledBy( result.cost_nanos, billedBy ),
							result.model
						) }
				{ result.images_sent > 0 &&
					' ' + __( 'Read with the featured image.', 'sortcapy' ) }
			</p>
		</div>
	);
}
