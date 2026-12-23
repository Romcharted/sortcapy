/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { saveSettings, type Retention, type Settings } from '@/api/settings';
import { UsageStatistics } from '@/components/UsageStatistics';
import {
	Card,
	CardContent,
	CardDescription,
	CardHeader,
	CardTitle,
} from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import {
	Select,
	SelectContent,
	SelectItem,
	SelectTrigger,
	SelectValue,
} from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { useSettingsForm } from '@/hooks/useSettingsForm';
import { useSavePart } from './Saving';
import { sectionName } from './sections';

type Form = { retention: Retention; erase: boolean };

const PERIODS = [ 15, 30, 90, 365 ];

/**
 * The periods to choose from. A saved period that is not one of them (set by
 * code, or typed before the list existed) stays a choice.
 *
 * @param saved     Saved number of days, 0 for no limit.
 * @param unlimited Whether the data can be kept without limit.
 */
export function periodChoices( saved: number, unlimited: boolean ): number[] {
	const days = [ ...new Set( [ ...PERIODS, saved ] ) ]
		.filter( ( value ) => value > 0 )
		.sort( ( a, b ) => a - b );
	return unlimited || saved === 0 ? [ ...days, 0 ] : days;
}

/**
 * Name of a period.
 *
 * @param days Number of days, 0 for no limit.
 */
export function periodName( days: number ): string {
	if ( days === 0 ) {
		return __( 'No limit', 'sortcapy' );
	}
	if ( days === 365 ) {
		return __( '1 year', 'sortcapy' );
	}
	return sprintf(
		/* translators: %d: number of days. */
		_n( '%d day', '%d days', days, 'sortcapy' ),
		days
	);
}

function formFrom( settings: Settings ): Form {
	return {
		retention: { ...settings.retention },
		erase: settings.erase_on_uninstall,
	};
}

function dataChanges( form: Form, settings: Settings ): number {
	return (
		( Object.keys( form.retention ) as Array< keyof Retention > ).filter(
			( name ) => form.retention[ name ] !== settings.retention[ name ]
		).length + ( form.erase !== settings.erase_on_uninstall ? 1 : 0 )
	);
}

/**
 * SortCapy > Settings > Data and privacy. The consent to share statistics is
 * saved at once, without the save bar.
 *
 * @param root0
 * @param root0.settings Settings from the server.
 * @param root0.onSaved  Called with the settings returned after a save.
 */
export function DataSection( {
	settings,
	onSaved,
}: {
	settings: Settings;
	onSaved: ( settings: Settings ) => void;
} ) {
	return (
		<>
			<KeptDataCard settings={ settings } onSaved={ onSaved } />
			<UsageStatistics />
			<PersonalDataLinks />
		</>
	);
}

/**
 * What SortCapy keeps, for how long, and what deleting the plugin erases.
 *
 * @param root0
 * @param root0.settings
 * @param root0.onSaved
 */
function KeptDataCard( {
	settings,
	onSaved,
}: {
	settings: Settings;
	onSaved: ( settings: Settings ) => void;
} ) {
	const [ form, setForm ] = useSettingsForm< Form >(
		settings,
		formFrom,
		( current, saved ) => dataChanges( current, saved ) > 0
	);

	useSavePart( 'data', {
		name: sectionName( 'data' ),
		section: 'data',
		changes: dataChanges( form, settings ),
		problem: null,
		save: async () => {
			const saved = await saveSettings( {
				retention: form.retention,
				erase_on_uninstall: form.erase,
			} );
			setForm( formFrom( saved ) );
			onSaved( saved );
		},
		reset: () => setForm( formFrom( settings ) ),
	} );

	const period = ( name: keyof Retention, label: string, help: string ) => {
		const id = `sortcapy-${ name }`;
		return (
			<div className="sc:flex sc:min-w-0 sc:flex-col sc:gap-1.5">
				<Label htmlFor={ id }>{ label }</Label>
				<Select
					value={ String( form.retention[ name ] ) }
					onValueChange={ ( value ) =>
						setForm( ( current ) => ( {
							...current,
							retention: {
								...current.retention,
								[ name ]: Number( value ),
							},
						} ) )
					}
				>
					<SelectTrigger
						id={ id }
						className="sc:w-full sc:max-sm:data-[size=default]:h-11"
						aria-describedby={ `${ id }-help` }
					>
						<SelectValue />
					</SelectTrigger>
					<SelectContent>
						{ periodChoices(
							settings.retention[ name ],
							name === 'feedback_days'
						).map( ( days ) => (
							<SelectItem key={ days } value={ String( days ) }>
								{ periodName( days ) }
							</SelectItem>
						) ) }
					</SelectContent>
				</Select>
				<p
					id={ `${ id }-help` }
					className="sc:text-sm sc:text-muted-foreground"
				>
					{ help }
				</p>
			</div>
		);
	};

	return (
		<Card data-testid="sortcapy-data-card">
			<CardHeader>
				<CardTitle>
					{ __( 'How long data is kept', 'sortcapy' ) }
				</CardTitle>
				<CardDescription>
					{ __(
						'SortCapy never stores the text it sends: only the decision, its confidence and the model that answered. Older data is purged every day.',
						'sortcapy'
					) }
				</CardDescription>
			</CardHeader>
			<CardContent className="sc:flex sc:flex-col sc:gap-6">
				<div className="sc:grid sc:gap-5 sc:md:grid-cols-3">
					{ period(
						'raw_days',
						__( 'Detailed answers', 'sortcapy' ),
						__(
							'The full answer of the model, kept to explain a decision.',
							'sortcapy'
						)
					) }
					{ period(
						'decision_days',
						__( 'History', 'sortcapy' ),
						__(
							'Decisions and finished jobs. Items still waiting for a review are kept.',
							'sortcapy'
						)
					) }
					{ period(
						'feedback_days',
						__( 'Your reviews', 'sortcapy' ),
						__(
							'Confirmations and corrections, used to tune the thresholds.',
							'sortcapy'
						)
					) }
				</div>

				<div className="sc:flex sc:items-start sc:gap-3 sc:border-t sc:pt-5">
					<Switch
						id="sortcapy-erase"
						className="sc:mt-0.5"
						checked={ form.erase }
						onCheckedChange={ ( erase ) =>
							setForm( ( current ) => ( { ...current, erase } ) )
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
			</CardContent>
		</Card>
	);
}

/** The privacy tools of WordPress, which cover the data of SortCapy. */
function PersonalDataLinks() {
	const links = [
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
			label: __( 'Suggested privacy policy text', 'sortcapy' ),
		},
	];
	return (
		<Card>
			<CardHeader>
				<CardTitle>
					{ __( 'Privacy tools of WordPress', 'sortcapy' ) }
				</CardTitle>
				<CardDescription>
					{ __( 'They include the data of SortCapy.', 'sortcapy' ) }
				</CardDescription>
			</CardHeader>
			<CardContent>
				<ul className="sc:m-0 sc:flex sc:list-none sc:flex-wrap sc:gap-x-6 sc:gap-y-1 sc:p-0 sc:text-sm">
					{ links.map( ( link ) => (
						<li key={ link.url } className="sc:m-0">
							<a
								href={ link.url }
								className="sc:inline-flex sc:min-h-6 sc:items-center sc:text-primary sc:underline sc:underline-offset-4 sc:max-sm:min-h-11"
							>
								{ link.label }
							</a>
						</li>
					) ) }
				</ul>
			</CardContent>
		</Card>
	);
}
