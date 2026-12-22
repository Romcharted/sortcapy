/**
 * External dependencies
 */
import { useState } from 'react';
import { CircleAlert, CircleCheck, Loader2 } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { saveSettings, type Retention, type Settings } from '@/api/settings';
import { Illustration } from '@/components/brand/Illustration';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
	Card,
	CardContent,
	CardDescription,
	CardHeader,
	CardTitle,
} from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import { useSettingsForm } from '@/hooks/useSettingsForm';
import { errorMessage } from '@/lib/errors';
import { page } from '@/lib/page';

const MAX_DAYS = 3650;

type Notice = { kind: 'success' | 'error'; message: string } | null;
type Days = Record< keyof Retention, string >;
type Form = { days: Days; erase: boolean };

/**
 * A typed number of days, if valid.
 *
 * @param value Typed value.
 * @param min   Smallest value accepted.
 */
export function parseDays( value: string, min: number ): number | null {
	if ( ! /^\d+$/.test( value.trim() ) ) {
		return null;
	}
	const days = Number( value.trim() );
	return days >= min && days <= MAX_DAYS ? days : null;
}

const MINIMUM: Record< keyof Retention, number > = {
	raw_days: 1,
	decision_days: 1,
	feedback_days: 0,
};

function daysFrom( retention: Retention ): Days {
	return {
		raw_days: String( retention.raw_days ),
		decision_days: String( retention.decision_days ),
		feedback_days: String( retention.feedback_days ),
	};
}

function formFrom( settings: Settings ): Form {
	return {
		days: daysFrom( settings.retention ),
		erase: settings.erase_on_uninstall,
	};
}

/**
 * Whether a form differs from the saved settings.
 *
 * @param form     Form.
 * @param settings Settings it was filled from.
 */
function isEdited( form: Form, settings: Settings ): boolean {
	const saved = formFrom( settings );
	return (
		form.erase !== saved.erase ||
		( Object.keys( saved.days ) as Array< keyof Days > ).some(
			( name ) => form.days[ name ] !== saved.days[ name ]
		)
	);
}

/**
 * The demo mode switch, then what SortCapy keeps and for how long, and what
 * deleting the plugin erases. Saved on their own, apart from the provider
 * form above.
 *
 * @param root0          Props.
 * @param root0.settings Settings from the server.
 * @param root0.onSaved  Called with the settings returned after a save.
 */
export function DataSettings( {
	settings,
	onSaved,
}: {
	settings: Settings;
	onSaved: ( settings: Settings ) => void;
} ) {
	const [ { days, erase }, setForm ] = useSettingsForm< Form >(
		settings,
		formFrom,
		isEdited
	);
	const [ busy, setBusy ] = useState< 'data' | 'demo' | null >( null );
	const [ notice, setNotice ] = useState< Notice >( null );

	const parsed = ( Object.keys( MINIMUM ) as Array< keyof Retention > ).map(
		( name ) =>
			[ name, parseDays( days[ name ], MINIMUM[ name ] ) ] as const
	);
	const valid = parsed.every( ( [ , value ] ) => value !== null );
	const dirty =
		erase !== settings.erase_on_uninstall ||
		parsed.some(
			( [ name, value ] ) => value !== settings.retention[ name ]
		);

	const save = async () => {
		if ( ! valid ) {
			return;
		}
		setBusy( 'data' );
		setNotice( null );
		const retention = Object.fromEntries( parsed ) as unknown as Retention;
		try {
			const saved = await saveSettings( {
				retention,
				erase_on_uninstall: erase,
			} );
			setForm( formFrom( saved ) );
			onSaved( saved );
			setNotice( {
				kind: 'success',
				message: __( 'Data settings saved.', 'sortcapy' ),
			} );
		} catch ( error ) {
			setNotice( {
				kind: 'error',
				message: errorMessage(
					error,
					__( 'The settings could not be saved.', 'sortcapy' )
				),
			} );
		} finally {
			setBusy( null );
		}
	};

	const toggleDemo = async ( demo: boolean ) => {
		setBusy( 'demo' );
		setNotice( null );
		try {
			await saveSettings( { demo } );
			// The demo answers are installed when the screen loads.
			page.reload();
		} catch ( error ) {
			setNotice( {
				kind: 'error',
				message: errorMessage(
					error,
					__( 'The demo mode could not be changed.', 'sortcapy' )
				),
			} );
			setBusy( null );
		}
	};

	const field = ( name: keyof Retention, label: string, help: string ) => (
		<div className="sc:flex sc:flex-col sc:gap-1.5">
			<Label htmlFor={ `sortcapy-${ name }` }>{ label }</Label>
			<Input
				id={ `sortcapy-${ name }` }
				type="number"
				inputMode="numeric"
				min={ MINIMUM[ name ] }
				max={ MAX_DAYS }
				step={ 1 }
				className="sc:w-32"
				value={ days[ name ] }
				aria-invalid={
					parseDays( days[ name ], MINIMUM[ name ] ) === null
				}
				aria-describedby={ `sortcapy-${ name }-help` }
				onChange={ ( event ) => {
					const value = event.target.value;
					setForm( ( current ) => ( {
						...current,
						days: { ...current.days, [ name ]: value },
					} ) );
				} }
			/>
			<p
				id={ `sortcapy-${ name }-help` }
				className="sc:text-sm sc:text-muted-foreground"
			>
				{ help }
			</p>
		</div>
	);

	return (
		<div className="sc:flex sc:max-w-4xl sc:flex-col sc:gap-6 sc:pb-4">
			<Card data-testid="sortcapy-demo-card">
				<CardHeader>
					<CardTitle>{ __( 'Demo mode', 'sortcapy' ) }</CardTitle>
					<CardDescription>
						{ __(
							'Explore the dashboard, the review queue and bulk jobs with sample data and pre-computed results. Nothing is sent to a provider and nothing on your site changes.',
							'sortcapy'
						) }
					</CardDescription>
				</CardHeader>
				<CardContent className="sc:flex sc:items-center sc:gap-6">
					<div className="sc:flex sc:flex-col sc:gap-2">
						<div className="sc:flex sc:items-center sc:gap-3">
							<Switch
								id="sortcapy-demo"
								checked={ settings.demo }
								disabled={
									busy !== null ||
									( ! settings.demo &&
										! settings.demo_available )
								}
								onCheckedChange={ ( checked ) =>
									void toggleDemo( checked )
								}
								aria-describedby="sortcapy-demo-help"
							/>
							<Label htmlFor="sortcapy-demo">
								{ __( 'Show sample data', 'sortcapy' ) }
							</Label>
							{ busy === 'demo' && (
								<Loader2
									className="sc:size-4 sc:animate-spin"
									aria-hidden="true"
								/>
							) }
						</div>
						<p
							id="sortcapy-demo-help"
							className="sc:text-sm sc:text-muted-foreground"
						>
							{ settings.demo_available || settings.demo
								? __(
										'Available while no API key is set. Saving a key turns it off.',
										'sortcapy'
									)
								: __(
										'Not available: an API key is set, so SortCapy shows real results only.',
										'sortcapy'
									) }
						</p>
					</div>
					<Illustration
						name="demo"
						className="sc:hidden sc:size-20 sc:shrink-0 sc:sm:block"
					/>
				</CardContent>
			</Card>

			<Card data-testid="sortcapy-data-card">
				<CardHeader>
					<CardTitle>
						{ __( 'Data and privacy', 'sortcapy' ) }
					</CardTitle>
					<CardDescription>
						{ __(
							'SortCapy never stores the text it sends: only the decision, its confidence and the model that answered. Older data is purged every day.',
							'sortcapy'
						) }
					</CardDescription>
				</CardHeader>
				<CardContent className="sc:flex sc:flex-col sc:gap-5">
					<div className="sc:grid sc:gap-5 sc:sm:grid-cols-3">
						{ field(
							'raw_days',
							__( 'Detailed answers (days)', 'sortcapy' ),
							__(
								'The full answer of the model, kept to explain a decision.',
								'sortcapy'
							)
						) }
						{ field(
							'decision_days',
							__( 'Decisions (days)', 'sortcapy' ),
							__(
								'Decisions and finished bulk jobs. Items still waiting for a review are kept.',
								'sortcapy'
							)
						) }
						{ field(
							'feedback_days',
							__( 'Reviews (days)', 'sortcapy' ),
							__(
								'Confirmations and corrections, used to tune the thresholds. 0 keeps them without limit.',
								'sortcapy'
							)
						) }
					</div>

					<div className="sc:flex sc:items-start sc:gap-3">
						<Switch
							id="sortcapy-erase"
							checked={ erase }
							onCheckedChange={ ( checked ) =>
								setForm( ( current ) => ( {
									...current,
									erase: checked,
								} ) )
							}
							aria-describedby="sortcapy-erase-help"
						/>
						<div className="sc:flex sc:flex-col sc:gap-1">
							<Label htmlFor="sortcapy-erase">
								{ __(
									'Delete all SortCapy data when the plugin is deleted',
									'sortcapy'
								) }
							</Label>
							<p
								id="sortcapy-erase-help"
								className="sc:text-sm sc:text-muted-foreground"
							>
								{ __(
									'Tables, settings, encrypted keys and the marks on your comments, posts and accounts. Turn it off to keep them for a later reinstall.',
									'sortcapy'
								) }
							</p>
						</div>
					</div>

					<ul className="sc:flex sc:flex-col sc:gap-1 sc:text-sm">
						{ [
							{
								url: 'tools.php?page=export_personal_data',
								label: __( 'Export personal data', 'sortcapy' ),
							},
							{
								url: 'tools.php?page=remove_personal_data',
								label: __( 'Erase personal data', 'sortcapy' ),
							},
							{
								url: 'options-privacy.php?tab=policyguide',
								label: __(
									'Suggested privacy policy text',
									'sortcapy'
								),
							},
							{
								url: 'admin.php?page=sortcapy&setup=1',
								label: __(
									'Run the setup assistant again',
									'sortcapy'
								),
							},
						].map( ( link ) => (
							<li key={ link.url }>
								<a
									href={ link.url }
									className="sc:inline-flex sc:items-center sc:gap-1 sc:text-primary sc:underline sc:underline-offset-4"
								>
									{ link.label }
								</a>
							</li>
						) ) }
					</ul>

					<div className="sc:flex sc:items-center sc:gap-3">
						<Button
							type="button"
							disabled={ busy !== null || ! dirty || ! valid }
							onClick={ () => void save() }
							data-testid="sortcapy-data-save"
						>
							{ busy === 'data' && (
								<Loader2
									className="sc:animate-spin"
									aria-hidden="true"
								/>
							) }
							{ __( 'Save data settings', 'sortcapy' ) }
						</Button>
						{ ! valid && (
							<span className="sc:text-sm sc:text-destructive">
								{ __(
									'Enter whole numbers of days, up to 3650.',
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
								data-testid="sortcapy-data-notice"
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
			</Card>
		</div>
	);
}
