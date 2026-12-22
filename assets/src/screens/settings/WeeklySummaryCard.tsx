/**
 * External dependencies
 */
import { useEffect, useState } from 'react';
import { CircleAlert, Eye, Loader2, Send } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	fetchDigest,
	fetchDigestPreview,
	saveDigest,
	sendDigestTest,
	type DigestPreview,
	type DigestSettings,
} from '@/api/digest';
import { LoadError, Loading } from '@/components/Page';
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
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import {
	Select,
	SelectContent,
	SelectItem,
	SelectTrigger,
	SelectValue,
} from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { errorMessage } from '@/lib/errors';
import { formatDay } from '@/lib/format';
import { useSavePart } from './Saving';
import { sectionName } from './sections';

interface Form {
	enabled: boolean;
	day: number;
	recipients: number[];
}

/** Days of the week, ISO-8601 numbers (1 is Monday). */
function dayNames(): Array< { value: number; label: string } > {
	return [
		{ value: 1, label: __( 'Monday', 'sortcapy' ) },
		{ value: 2, label: __( 'Tuesday', 'sortcapy' ) },
		{ value: 3, label: __( 'Wednesday', 'sortcapy' ) },
		{ value: 4, label: __( 'Thursday', 'sortcapy' ) },
		{ value: 5, label: __( 'Friday', 'sortcapy' ) },
		{ value: 6, label: __( 'Saturday', 'sortcapy' ) },
		{ value: 7, label: __( 'Sunday', 'sortcapy' ) },
	];
}

/**
 * The form of a saved setting. Turning the summary on with nobody on the
 * list starts with the current user.
 *
 * @param settings Saved setting.
 */
export function digestForm( settings: DigestSettings ): Form {
	return {
		enabled: settings.enabled,
		day: settings.day,
		recipients: settings.recipients,
	};
}

/**
 * Number of settings that differ from the saved ones.
 *
 * @param form     Form.
 * @param settings Saved setting.
 */
export function digestChanges( form: Form, settings: DigestSettings ): number {
	const sorted = ( ids: number[] ) =>
		[ ...ids ].sort( ( a, b ) => a - b ).join( ',' );
	return [
		form.enabled !== settings.enabled,
		form.day !== settings.day,
		sorted( form.recipients ) !== sorted( settings.recipients ),
	].filter( Boolean ).length;
}

/**
 * The line about the last send.
 *
 * @param settings Saved setting.
 */
export function lastSendText( settings: DigestSettings ): string | null {
	const last = settings.last;
	if ( last === null || last.skipped === 'sending' ) {
		return null;
	}
	if ( last.skipped === 'late' ) {
		return sprintf(
			/* translators: %s: first day of the week. */
			__(
				'The summary of the week of %s was skipped: the site had no visit to send it on time.',
				'sortcapy'
			),
			formatDay( last.week )
		);
	}
	if ( last.skipped === 'demo' ) {
		return __(
			'No summary is sent while SortCapy is in demo mode.',
			'sortcapy'
		);
	}
	const sent = sprintf(
		/* translators: 1: date and time, 2: number of people. */
		_n(
			'Last sent %1$s to %2$s person.',
			'Last sent %1$s to %2$s people.',
			last.sent,
			'sortcapy'
		),
		last.sent_label,
		String( last.sent )
	);
	if ( last.failed === 0 ) {
		return sent;
	}
	return (
		sent +
		' ' +
		sprintf(
			/* translators: %s: number of e-mails. */
			_n(
				'%s e-mail could not be sent: check that the site can send e-mails.',
				'%s e-mails could not be sent: check that the site can send e-mails.',
				last.failed,
				'sortcapy'
			),
			String( last.failed )
		)
	);
}

/**
 * SortCapy > Settings > Weekly e-mail: loads the setting, which has a route
 * of its own.
 */
export function WeeklySummaryCard() {
	const [ settings, setSettings ] = useState< DigestSettings | null >( null );
	const [ loadError, setLoadError ] = useState< string | null >( null );
	const [ attempt, setAttempt ] = useState( 0 );

	useEffect( () => {
		let active = true;
		setLoadError( null );
		fetchDigest()
			.then( ( data ) => {
				if ( active ) {
					setSettings( data );
				}
			} )
			.catch( ( error: unknown ) => {
				if ( active ) {
					setLoadError(
						errorMessage(
							error,
							__(
								'The weekly summary setting could not be loaded.',
								'sortcapy'
							)
						)
					);
				}
			} );
		return () => {
			active = false;
		};
	}, [ attempt ] );

	if ( loadError !== null ) {
		return (
			<LoadError
				title={ __(
					'The weekly e-mail could not be loaded',
					'sortcapy'
				) }
				message={ loadError }
				onRetry={ () => setAttempt( ( value ) => value + 1 ) }
			/>
		);
	}
	if ( settings === null ) {
		return (
			<Loading
				label={ __( 'Loading the weekly summary…', 'sortcapy' ) }
				rows={ 1 }
				className="sc:h-72"
			/>
		);
	}
	return <DigestForm settings={ settings } onSaved={ setSettings } />;
}

function DigestForm( {
	settings,
	onSaved,
}: {
	settings: DigestSettings;
	onSaved: ( settings: DigestSettings ) => void;
} ) {
	const toast = useToast();
	const [ form, setForm ] = useState< Form >( () => digestForm( settings ) );
	const [ busy, setBusy ] = useState< 'test' | 'preview' | null >( null );
	const [ error, setError ] = useState< string | null >( null );
	const [ preview, setPreview ] = useState< DigestPreview | null >( null );

	const tooMany = form.recipients.length > settings.max;
	const nobody = form.enabled && form.recipients.length === 0;
	const days = dayNames();
	const last = lastSendText( settings );

	let problem: string | null = null;
	if ( nobody ) {
		problem = __( 'choose at least one person.', 'sortcapy' );
	} else if ( tooMany ) {
		problem = __( 'too many people.', 'sortcapy' );
	}

	useSavePart( 'email', {
		name: sectionName( 'email' ),
		section: 'email',
		changes: digestChanges( form, settings ),
		problem,
		save: async () => {
			const saved = await saveDigest( form );
			setForm( digestForm( saved ) );
			onSaved( saved );
		},
		reset: () => setForm( digestForm( settings ) ),
	} );

	const run = async (
		kind: 'test' | 'preview',
		action: () => Promise< void >,
		fallback: string
	) => {
		if ( busy !== null ) {
			return;
		}
		setBusy( kind );
		setError( null );
		try {
			await action();
		} catch ( caught ) {
			setError( errorMessage( caught, fallback ) );
		}
		setBusy( null );
	};

	const test = () =>
		run(
			'test',
			async () => {
				const result = await sendDigestTest();
				toast( {
					title: sprintf(
						/* translators: %s: e-mail address. */
						__( 'Test e-mail sent to %s.', 'sortcapy' ),
						result.to
					),
				} );
			},
			__( 'The test e-mail could not be sent.', 'sortcapy' )
		);

	const showPreview = () =>
		run(
			'preview',
			async () => setPreview( await fetchDigestPreview() ),
			__( 'The preview could not be built.', 'sortcapy' )
		);

	const toggleRecipient = ( id: number, checked: boolean ) =>
		setForm( ( current ) => ( {
			...current,
			recipients: checked
				? [ ...current.recipients, id ]
				: current.recipients.filter( ( item ) => item !== id ),
		} ) );

	const setEnabled = ( enabled: boolean ) =>
		setForm( ( current ) => {
			const me = settings.candidates.find( ( user ) => user.current );
			// Turning it on with nobody on the list: start with yourself.
			const recipients =
				enabled && current.recipients.length === 0 && me
					? [ me.id ]
					: current.recipients;
			return { ...current, enabled, recipients };
		} );

	return (
		<Card data-testid="sortcapy-weekly-summary">
			<CardContent className="sc:flex sc:flex-col sc:gap-5">
				<div className="sc:flex sc:flex-wrap sc:items-start sc:justify-between sc:gap-3">
					<div className="sc:flex sc:min-w-0 sc:flex-1 sc:basis-72 sc:items-start sc:gap-3">
						<Switch
							id="sortcapy-digest-enabled"
							className="sc:mt-0.5"
							checked={ form.enabled }
							onCheckedChange={ ( checked ) =>
								setEnabled( checked === true )
							}
							aria-describedby="sortcapy-digest-help"
						/>
						<div className="sc:flex sc:flex-col sc:gap-1">
							<Label htmlFor="sortcapy-digest-enabled">
								{ __( 'Send the weekly summary', 'sortcapy' ) }
							</Label>
							<p
								id="sortcapy-digest-help"
								className="sc:m-0 sc:text-sm sc:text-muted-foreground"
							>
								{ __(
									'The spam stopped, the items waiting for review, the accuracy, the cost and what needs your attention. Counts only: no content and nobody’s personal data.',
									'sortcapy'
								) }
							</p>
						</div>
					</div>
					<div className="sc:flex sc:flex-wrap sc:items-center sc:gap-2">
						<Button
							type="button"
							variant="outline"
							className="sc:max-sm:h-11"
							aria-disabled={ busy !== null }
							onClick={ () => void showPreview() }
						>
							{ busy === 'preview' ? (
								<Loader2
									className="sc:animate-spin"
									aria-hidden="true"
								/>
							) : (
								<Eye aria-hidden="true" />
							) }
							{ __( 'Preview', 'sortcapy' ) }
						</Button>
						<Button
							type="button"
							variant="outline"
							className="sc:max-sm:h-11"
							aria-disabled={ busy !== null }
							disabled={ settings.demo }
							aria-describedby={
								settings.demo
									? 'sortcapy-digest-test-help'
									: undefined
							}
							onClick={ () => void test() }
						>
							{ busy === 'test' ? (
								<Loader2
									className="sc:animate-spin"
									aria-hidden="true"
								/>
							) : (
								<Send aria-hidden="true" />
							) }
							{ __( 'Send me a test', 'sortcapy' ) }
						</Button>
					</div>
				</div>
				{ settings.demo && (
					<p
						id="sortcapy-digest-test-help"
						className="sc:m-0 sc:text-sm sc:text-muted-foreground"
					>
						{ __( 'No e-mail is sent in demo mode.', 'sortcapy' ) }
					</p>
				) }
				<div aria-live="polite" className="sc:empty:hidden">
					{ error && (
						<Alert
							variant="destructive"
							data-testid="sortcapy-digest-notice"
						>
							<CircleAlert aria-hidden="true" />
							<AlertDescription>{ error }</AlertDescription>
						</Alert>
					) }
				</div>

				<div className="sc:flex sc:flex-col sc:gap-1.5">
					<Label htmlFor="sortcapy-digest-day">
						{ __( 'Day', 'sortcapy' ) }
					</Label>
					<Select
						value={ String( form.day ) }
						onValueChange={ ( value ) =>
							setForm( ( current ) => ( {
								...current,
								day: Number( value ),
							} ) )
						}
					>
						<SelectTrigger
							id="sortcapy-digest-day"
							className="sc:w-48 sc:max-sm:data-[size=default]:h-11"
							aria-describedby="sortcapy-digest-day-help"
						>
							<SelectValue />
						</SelectTrigger>
						<SelectContent>
							{ days.map( ( day ) => (
								<SelectItem
									key={ day.value }
									value={ String( day.value ) }
								>
									{ day.label }
								</SelectItem>
							) ) }
						</SelectContent>
					</Select>
					<p
						id="sortcapy-digest-day-help"
						className="sc:text-sm sc:text-muted-foreground"
					>
						{ sprintf(
							/* translators: %s: hour of the day, e.g. 8:00. */
							__(
								'Sent around %s, site time, with the figures of the seven days before.',
								'sortcapy'
							),
							`${ settings.hour }:00`
						) }
					</p>
				</div>

				<fieldset className="sc:m-0 sc:flex sc:flex-col sc:gap-2 sc:border-0 sc:p-0">
					<legend className="sc:mb-1.5 sc:p-0 sc:text-sm sc:font-medium">
						{ __( 'Recipients', 'sortcapy' ) }
					</legend>
					<p className="sc:m-0 sc:text-sm sc:text-muted-foreground">
						{ sprintf(
							/* translators: %s: most recipients. */
							__(
								'Accounts of this site that can review SortCapy decisions, %s at most. Each person gets the e-mail in their language, with a link to unsubscribe.',
								'sortcapy'
							),
							String( settings.max )
						) }
					</p>
					<div className="sc:flex sc:flex-col sc:gap-2">
						{ settings.candidates.map( ( user ) => {
							const id = `sortcapy-digest-user-${ user.id }`;
							return (
								<div
									key={ user.id }
									className="sc:flex sc:min-h-6 sc:items-center sc:gap-2 sc:max-sm:min-h-11"
								>
									<Checkbox
										id={ id }
										checked={ form.recipients.includes(
											user.id
										) }
										onCheckedChange={ ( checked ) =>
											toggleRecipient(
												user.id,
												checked === true
											)
										}
									/>
									<Label
										htmlFor={ id }
										className="sc:min-h-6 sc:font-normal sc:max-sm:min-h-11"
									>
										{ user.current
											? sprintf(
													/* translators: %s: display name. */
													__(
														'%s (you)',
														'sortcapy'
													),
													user.name
												)
											: user.name }
									</Label>
								</div>
							);
						} ) }
					</div>
					{ nobody && (
						<p className="sc:m-0 sc:text-sm sc:text-destructive">
							{ __( 'Choose at least one person.', 'sortcapy' ) }
						</p>
					) }
					{ tooMany && (
						<p className="sc:m-0 sc:text-sm sc:text-destructive">
							{ sprintf(
								/* translators: %s: most recipients. */
								__( 'Choose %s people at most.', 'sortcapy' ),
								String( settings.max )
							) }
						</p>
					) }
				</fieldset>

				<div
					className="sc:flex sc:flex-col sc:gap-1 sc:text-sm sc:text-muted-foreground"
					data-testid="sortcapy-digest-status"
				>
					{ settings.enabled && settings.next_label !== null && (
						<p className="sc:m-0">
							{ sprintf(
								/* translators: %s: date and time, in the site's time zone. */
								__(
									'Next summary: %s (site time).',
									'sortcapy'
								),
								settings.next_label
							) }
						</p>
					) }
					{ last !== null && <p className="sc:m-0">{ last }</p> }
				</div>
			</CardContent>
			{ preview !== null && (
				<PreviewDialog
					preview={ preview }
					onClose={ () => setPreview( null ) }
				/>
			) }
		</Card>
	);
}

/**
 * The e-mail as it will look, in a sandboxed frame: no script runs in it,
 * and neither the admin's styles nor its own leak across.
 *
 * @param props         Props.
 * @param props.preview The e-mail.
 * @param props.onClose Closes the dialog.
 */
export function PreviewDialog( {
	preview,
	onClose,
}: {
	preview: DigestPreview;
	onClose: () => void;
} ) {
	const [ part, setPart ] = useState< 'html' | 'text' >( 'html' );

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
				className="sc:sm:max-w-3xl"
				data-testid="sortcapy-digest-preview"
			>
				<DialogHeader>
					<DialogTitle>{ preview.subject }</DialogTitle>
					<DialogDescription>
						{ preview.sample
							? __(
									'Sample figures: SortCapy is in demo mode.',
									'sortcapy'
								)
							: __(
									'The figures of last week, as you would get them.',
									'sortcapy'
								) }
					</DialogDescription>
				</DialogHeader>
				<div
					className="sc:flex sc:gap-2"
					role="group"
					aria-label={ __( 'Part of the e-mail', 'sortcapy' ) }
				>
					<Button
						type="button"
						size="sm"
						variant={ part === 'html' ? 'secondary' : 'ghost' }
						aria-pressed={ part === 'html' }
						onClick={ () => setPart( 'html' ) }
					>
						{ __( 'HTML', 'sortcapy' ) }
					</Button>
					<Button
						type="button"
						size="sm"
						variant={ part === 'text' ? 'secondary' : 'ghost' }
						aria-pressed={ part === 'text' }
						onClick={ () => setPart( 'text' ) }
					>
						{ __( 'Plain text', 'sortcapy' ) }
					</Button>
				</div>
				{ part === 'html' ? (
					<iframe
						title={ __(
							'Preview of the weekly summary',
							'sortcapy'
						) }
						sandbox=""
						srcDoc={ preview.html }
						className="sc:h-[65vh] sc:w-full sc:rounded-md sc:border sc:bg-white"
					/>
				) : (
					<pre
						className="sc:m-0 sc:h-[65vh] sc:overflow-auto sc:rounded-md sc:border sc:bg-card sc:p-4 sc:text-sm sc:whitespace-pre-wrap"
						data-testid="sortcapy-digest-text"
					>
						{ preview.text }
					</pre>
				) }
			</DialogContent>
		</Dialog>
	);
}
