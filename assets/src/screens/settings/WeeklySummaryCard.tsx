/**
 * External dependencies
 */
import { useEffect, useState } from 'react';
import { CircleAlert, CircleCheck, Eye, Loader2, Send } from 'lucide-react';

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
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
	Card,
	CardContent,
	CardDescription,
	CardHeader,
	CardTitle,
} from '@/components/ui/card';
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
import { useLeaveWarning } from '@/hooks/useLeaveWarning';
import { errorMessage } from '@/lib/errors';
import { formatDay } from '@/lib/format';

type Notice = { kind: 'success' | 'error'; message: string } | null;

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
 * Whether the form differs from the saved setting.
 *
 * @param form     Form.
 * @param settings Saved setting.
 */
export function digestDirty( form: Form, settings: DigestSettings ): boolean {
	const sorted = ( ids: number[] ) => [ ...ids ].sort( ( a, b ) => a - b );
	return (
		form.enabled !== settings.enabled ||
		form.day !== settings.day ||
		sorted( form.recipients ).join( ',' ) !==
			sorted( settings.recipients ).join( ',' )
	);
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
 * SortCapy > Settings: the weekly summary e-mail.
 */
export function WeeklySummaryCard() {
	const [ settings, setSettings ] = useState< DigestSettings | null >( null );
	const [ loadError, setLoadError ] = useState< string | null >( null );
	const [ form, setForm ] = useState< Form | null >( null );
	const [ busy, setBusy ] = useState< 'save' | 'test' | 'preview' | null >(
		null
	);
	const [ notice, setNotice ] = useState< Notice >( null );
	const [ preview, setPreview ] = useState< DigestPreview | null >( null );
	useLeaveWarning(
		settings !== null && form !== null && digestDirty( form, settings )
	);

	useEffect( () => {
		let active = true;
		fetchDigest()
			.then( ( data ) => {
				if ( active ) {
					setSettings( data );
					setForm( digestForm( data ) );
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
	}, [] );

	if ( loadError !== null ) {
		return (
			<Alert variant="destructive">
				<CircleAlert aria-hidden="true" />
				<AlertDescription>{ loadError }</AlertDescription>
			</Alert>
		);
	}
	if ( settings === null || form === null ) {
		return (
			<p className="sc:flex sc:items-center sc:gap-2 sc:py-4 sc:text-muted-foreground">
				<Loader2
					className="sc:size-4 sc:animate-spin"
					aria-hidden="true"
				/>
				{ __( 'Loading the weekly summary…', 'sortcapy' ) }
			</p>
		);
	}

	const dirty = digestDirty( form, settings );
	const tooMany = form.recipients.length > settings.max;
	const nobody = form.enabled && form.recipients.length === 0;
	const days = dayNames();
	const last = lastSendText( settings );

	const save = async () => {
		setBusy( 'save' );
		setNotice( null );
		try {
			const saved = await saveDigest( form );
			setSettings( saved );
			setForm( digestForm( saved ) );
			setNotice( {
				kind: 'success',
				message: __( 'Weekly summary saved.', 'sortcapy' ),
			} );
		} catch ( error ) {
			setNotice( {
				kind: 'error',
				message: errorMessage(
					error,
					__( 'The weekly summary could not be saved.', 'sortcapy' )
				),
			} );
		}
		setBusy( null );
	};

	const test = async () => {
		setBusy( 'test' );
		setNotice( null );
		try {
			const result = await sendDigestTest();
			setNotice( {
				kind: 'success',
				message: sprintf(
					/* translators: %s: e-mail address. */
					__( 'Test e-mail sent to %s.', 'sortcapy' ),
					result.to
				),
			} );
		} catch ( error ) {
			setNotice( {
				kind: 'error',
				message: errorMessage(
					error,
					__( 'The test e-mail could not be sent.', 'sortcapy' )
				),
			} );
		}
		setBusy( null );
	};

	const showPreview = async () => {
		setBusy( 'preview' );
		setNotice( null );
		try {
			setPreview( await fetchDigestPreview() );
		} catch ( error ) {
			setNotice( {
				kind: 'error',
				message: errorMessage(
					error,
					__( 'The preview could not be built.', 'sortcapy' )
				),
			} );
		}
		setBusy( null );
	};

	const toggleRecipient = ( id: number, checked: boolean ) =>
		setForm( ( current ) =>
			current === null
				? current
				: {
						...current,
						recipients: checked
							? [ ...current.recipients, id ]
							: current.recipients.filter(
									( item ) => item !== id
								),
					}
		);

	const setEnabled = ( enabled: boolean ) =>
		setForm( ( current ) => {
			if ( current === null ) {
				return current;
			}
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
			<CardHeader>
				<CardTitle>{ __( 'Weekly summary', 'sortcapy' ) }</CardTitle>
				<CardDescription>
					{ __(
						'An e-mail every week with the spam stopped, the items waiting for review, the accuracy, the cost and anything that needs your attention. It holds counts only: no content of the items and nobody’s personal data.',
						'sortcapy'
					) }
				</CardDescription>
			</CardHeader>
			<CardContent className="sc:flex sc:flex-col sc:gap-5">
				<div className="sc:flex sc:items-center sc:gap-3">
					<Switch
						id="sortcapy-digest-enabled"
						checked={ form.enabled }
						onCheckedChange={ ( checked ) =>
							setEnabled( checked === true )
						}
					/>
					<Label htmlFor="sortcapy-digest-enabled">
						{ __( 'Send the weekly summary', 'sortcapy' ) }
					</Label>
				</div>

				<div className="sc:flex sc:flex-col sc:gap-1.5">
					<Label htmlFor="sortcapy-digest-day">
						{ __( 'Day', 'sortcapy' ) }
					</Label>
					<Select
						value={ String( form.day ) }
						onValueChange={ ( value ) =>
							setForm( ( current ) =>
								current === null
									? current
									: { ...current, day: Number( value ) }
							)
						}
					>
						<SelectTrigger
							id="sortcapy-digest-day"
							className="sc:w-48"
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
									className="sc:flex sc:items-center sc:gap-2"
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
										className="sc:font-normal"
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

				<div className="sc:flex sc:flex-wrap sc:items-center sc:gap-3">
					<Button
						type="button"
						disabled={
							busy !== null || ! dirty || nobody || tooMany
						}
						onClick={ () => void save() }
					>
						{ busy === 'save' && (
							<Loader2
								className="sc:animate-spin"
								aria-hidden="true"
							/>
						) }
						{ __( 'Save the weekly summary', 'sortcapy' ) }
					</Button>
					<Button
						type="button"
						variant="outline"
						disabled={ busy !== null }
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
						disabled={ busy !== null || settings.demo }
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
					{ settings.demo && (
						<span
							id="sortcapy-digest-test-help"
							className="sc:text-sm sc:text-muted-foreground"
						>
							{ __(
								'No e-mail is sent in demo mode.',
								'sortcapy'
							) }
						</span>
					) }
				</div>

				<div aria-live="polite">
					{ notice && (
						<Alert
							variant={
								notice.kind === 'error'
									? 'destructive'
									: 'default'
							}
							data-testid="sortcapy-digest-notice"
						>
							{ notice.kind === 'error' ? (
								<CircleAlert aria-hidden="true" />
							) : (
								<CircleCheck aria-hidden="true" />
							) }
							<AlertDescription>
								{ notice.message }
							</AlertDescription>
						</Alert>
					) }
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
