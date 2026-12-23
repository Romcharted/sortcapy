/**
 * External dependencies
 */
import {
	useEffect,
	useMemo,
	useRef,
	useState,
	type MutableRefObject,
} from 'react';
import { ArrowLeft, CircleAlert } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { resetSource, updateSource, type SourceInfo } from '@/api/sources';
import { Page } from '@/components/Page';
import { useToast } from '@/components/Toaster';
import { SaveBar } from '@/components/SaveBar';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useDiscardGuard } from '@/hooks/useDiscardGuard';
import { useLeaveWarning } from '@/hooks/useLeaveWarning';
import { errorMessage } from '@/lib/errors';
import { formatNumber } from '@/lib/format';
import { SOURCES_URL } from '../catalog/links';
import { AdvancedTab } from './AdvancedTab';
import { CategoriesTab } from './CategoriesTab';
import { CustomMenu } from './CustomMenu';
import {
	countChanges,
	draftFrom,
	firstProblem,
	updateFrom,
	type Draft,
	type Tab,
} from './draft';
import { focusTitle } from './focusTitle';
import { followInPage } from './IntegrationItem';
import { installUrl, statusOf } from './integrations';
import { LabelsTab } from './LabelsTab';
import { SensitivityTab } from './SensitivityTab';
import { EVERY, hasEvery } from './SourceFields';
import type { Blocker } from './useRoute';
import { useSorting } from './useSorting';

/** Same tabs as the page To review. */
const TRIGGER =
	'sc:h-full sc:flex-none sc:cursor-pointer sc:bg-transparent sc:px-3 sc:max-sm:px-2 sc:after:bg-primary sc:group-data-[orientation=horizontal]/tabs:after:bottom-[-1px]';

/**
 * The page of one integration: its switch, and its settings in four tabs.
 * One draft holds the four; it is saved as a whole.
 *
 * @param props            Props.
 * @param props.source     Integration.
 * @param props.tab        Tab named in the address.
 * @param props.moved      Whether the page was opened from the list.
 * @param props.canInstall Whether the user may install plugins.
 * @param props.blocker    Asks before the page is left.
 * @param props.onTab      Called with the tab chosen.
 * @param props.onBack     Goes back to the list.
 * @param props.onChange   Called with the integration once saved.
 * @param props.onDeleted  Called once a custom integration is deleted.
 */
export function IntegrationPage( {
	source,
	tab,
	moved,
	canInstall,
	blocker,
	onTab,
	onBack,
	onChange,
	onDeleted,
}: {
	source: SourceInfo;
	tab: string;
	moved: boolean;
	canInstall: boolean;
	blocker: MutableRefObject< Blocker | null >;
	onTab: ( tab: string ) => void;
	onBack: () => void;
	onChange: ( source: SourceInfo ) => void;
	onDeleted: ( id: string ) => void;
} ) {
	const toast = useToast();
	const saved = useMemo(
		() => draftFrom( source.settings ),
		[ source.settings ]
	);
	const [ draft, setDraft ] = useState< Draft >( saved );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState< string | null >( null );
	const sorting = useSorting( source, onChange );
	const changes = countChanges( saved, draft );
	const dirty = changes > 0;
	const missing = statusOf( source ) === 'missing';
	const problem = firstProblem( source, draft );

	useLeaveWarning( dirty );
	const leave = useRef< () => void >( () => undefined );
	const { close, question } = useDiscardGuard( dirty, () => leave.current() );
	useEffect( () => {
		blocker.current = dirty
			? ( go ) => {
					leave.current = go;
					close();
				}
			: null;
		return () => {
			blocker.current = null;
		};
	} );

	useEffect( () => {
		const title = document.title;
		document.title = `${ source.label } - ${ title }`;
		return () => {
			document.title = title;
		};
	}, [ source.label ] );
	useEffect( () => {
		if ( moved ) {
			document.documentElement.scrollTop = 0;
			focusTitle();
		}
	}, [ moved, source.id ] );

	const change = ( values: Partial< Draft > ) =>
		setDraft( ( before ) => ( { ...before, ...values } ) );
	const send = async (
		request: () => Promise< SourceInfo >,
		message: string,
		failed: string
	) => {
		setBusy( true );
		setError( null );
		try {
			const answer = await request();
			onChange( answer );
			// What was typed during the request stays to be saved.
			setDraft( ( current ) =>
				current === draft ? draftFrom( answer.settings ) : current
			);
			toast( { title: message, detail: source.label } );
		} catch ( failure ) {
			setError( errorMessage( failure, failed ) );
		} finally {
			setBusy( false );
		}
	};

	const labels = ( source.max_flags ?? 0 ) > 0;
	const tabs: Array< { id: Tab; name: string; count?: number } > = [
		{ id: 'categories', name: __( 'Categories', 'sortcapy' ) },
		{ id: 'sensitivity', name: __( 'Sensitivity', 'sortcapy' ) },
		...( labels
			? [
					{
						id: 'labels' as const,
						name: __( 'Labels', 'sortcapy' ),
						count: draft.flags.length,
					},
				]
			: [] ),
		{ id: 'advanced', name: __( 'Advanced', 'sortcapy' ) },
	];
	const current =
		tabs.find( ( item ) => item.id === tab )?.id ?? 'categories';

	return (
		<div className="sc:flex sc:flex-col">
			<BackLink onBack={ onBack } />
			<Page
				title={ source.label }
				description={
					<>
						{ source.description }
						{ ! missing && (
							<Scope
								source={ source }
								draft={ draft }
								onChoose={ () => onTab( 'advanced' ) }
							/>
						) }
					</>
				}
				actions={
					( ! missing || source.custom ) && (
						<div className="sc:flex sc:min-h-9 sc:items-center sc:gap-3">
							{ ! missing && (
								<div className="sc:flex sc:items-center sc:gap-2 sc:max-sm:min-h-11">
									<Switch
										id="sortcapy-sorting"
										checked={ source.enabled }
										disabled={ sorting.busy }
										aria-busy={ sorting.busy }
										className="sc:relative sc:max-sm:after:absolute sc:max-sm:after:-inset-2.5 sc:max-sm:after:content-['']"
										onCheckedChange={ sorting.toggle }
									/>
									<Label htmlFor="sortcapy-sorting">
										{ __( 'Sort new items', 'sortcapy' ) }
									</Label>
								</div>
							) }
							{ source.custom && (
								<CustomMenu
									source={ source }
									onChange={ onChange }
									onDeleted={ onDeleted }
								/>
							) }
						</div>
					)
				}
			>
				{ sorting.error && (
					<Alert variant="destructive">
						<CircleAlert aria-hidden="true" />
						<AlertDescription>{ sorting.error }</AlertDescription>
					</Alert>
				) }
				{ missing ? (
					<MissingPlugin
						source={ source }
						canInstall={ canInstall }
					/>
				) : (
					<Tabs
						value={ current }
						onValueChange={ onTab }
						className="sc:gap-5"
					>
						<TabsList
							variant="line"
							className="sc:w-full sc:justify-start sc:border-b sc:p-0 sc:max-sm:gap-0 sc:group-data-[orientation=horizontal]/tabs:h-11"
						>
							{ tabs.map( ( { id, name, count } ) => (
								<TabsTrigger
									key={ id }
									value={ id }
									className={ TRIGGER }
								>
									{ name }
									{ !! count && (
										<span className="sc:text-muted-foreground">
											{ formatNumber( count ) }
										</span>
									) }
								</TabsTrigger>
							) ) }
						</TabsList>
						<TabsContent value="categories">
							<CategoriesTab
								source={ source }
								draft={ draft }
								onChange={ change }
							/>
						</TabsContent>
						<TabsContent value="sensitivity">
							<SensitivityTab
								source={ source }
								draft={ draft }
								onChange={ change }
							/>
						</TabsContent>
						{ labels && (
							<TabsContent value="labels">
								<LabelsTab
									source={ source }
									draft={ draft }
									onChange={ change }
								/>
							</TabsContent>
						) }
						<TabsContent value="advanced">
							<AdvancedTab
								source={ source }
								draft={ draft }
								busy={ busy }
								onChange={ change }
								onReset={ () =>
									void send(
										() => resetSource( source.id ),
										__( 'Defaults restored', 'sortcapy' ),
										__(
											'The defaults could not be restored.',
											'sortcapy'
										)
									)
								}
							/>
						</TabsContent>
					</Tabs>
				) }
				{ ! missing && ! dirty && error && (
					<Alert variant="destructive">
						<CircleAlert aria-hidden="true" />
						<AlertDescription>{ error }</AlertDescription>
					</Alert>
				) }
				{ ! missing && (
					<SaveBar
						changes={ changes }
						problem={ problem?.message ?? null }
						onFix={
							problem && problem.tab !== current
								? () => onTab( problem.tab )
								: undefined
						}
						error={
							error && (
								<Alert variant="destructive">
									<CircleAlert aria-hidden="true" />
									<AlertDescription>
										{ error }
									</AlertDescription>
								</Alert>
							)
						}
						busy={ busy }
						onDiscard={ () => {
							setDraft( saved );
							setError( null );
						} }
						onSave={ () =>
							void send(
								() =>
									updateSource(
										source.id,
										updateFrom( source, draft )
									),
								__( 'Changes saved', 'sortcapy' ),
								__(
									'The changes could not be saved.',
									'sortcapy'
								)
							)
						}
					/>
				) }
			</Page>
			{ question }
		</div>
	);
}

export function BackLink( { onBack }: { onBack: () => void } ) {
	return (
		<a
			href={ SOURCES_URL }
			className="sc:-mb-2 sc:inline-flex sc:min-h-6 sc:w-fit sc:items-center sc:gap-1 sc:pt-3 sc:text-sm sc:font-medium sc:text-primary sc:max-sm:min-h-11"
			onClick={ ( event ) => followInPage( event, onBack ) }
		>
			<ArrowLeft className="sc:size-4" aria-hidden="true" />
			{ __( 'All integrations', 'sortcapy' ) }
		</a>
	);
}

/**
 * Which forms are sorted, for the integrations that let one choose.
 *
 * @param props          Props.
 * @param props.source   Integration.
 * @param props.draft    Draft.
 * @param props.onChoose Opens the setting.
 */
function Scope( {
	source,
	draft,
	onChoose,
}: {
	source: SourceInfo;
	draft: Draft;
	onChoose: () => void;
} ) {
	const field = source.fields.find( hasEvery );
	const value = field && draft.options[ field.id ];
	if ( ! field || ! Array.isArray( value ) ) {
		return null;
	}
	return (
		<>
			{ ' ' }
			{ value.includes( EVERY )
				? __( 'All its forms are sorted.', 'sortcapy' )
				: sprintf(
						/* translators: %d: number of forms. */
						_n(
							'%d form is sorted.',
							'%d forms are sorted.',
							value.length,
							'sortcapy'
						),
						value.length
					) }{ ' ' }
			<button
				type="button"
				className="sc:inline sc:cursor-pointer sc:border-0 sc:bg-transparent sc:p-0 sc:text-primary sc:underline sc:underline-offset-4"
				onClick={ onChoose }
			>
				{ __( 'Choose the forms', 'sortcapy' ) }
			</button>
		</>
	);
}

/**
 * The plugin an integration needs is not there: say which, nothing to set.
 *
 * @param props            Props.
 * @param props.source     Integration.
 * @param props.canInstall Whether the user may install plugins.
 */
function MissingPlugin( {
	source,
	canInstall,
}: {
	source: SourceInfo;
	canInstall: boolean;
} ) {
	return (
		<Alert data-testid="sortcapy-integration-missing">
			<CircleAlert aria-hidden="true" />
			<AlertTitle>
				{ __( 'This integration cannot run yet', 'sortcapy' ) }
			</AlertTitle>
			<AlertDescription>
				{ source.missing.map( ( item ) => (
					<div
						key={ item.plugin }
						className="sc:flex sc:flex-wrap sc:items-center sc:gap-3"
					>
						<p className="sc:m-0">{ item.message }</p>
						{ canInstall && (
							<Button
								asChild
								size="sm"
								variant="outline"
								className="sc:max-sm:h-11"
							>
								<a href={ installUrl( item.plugin ) }>
									{ sprintf(
										/* translators: %s: name of a plugin. */
										__( 'Install %s', 'sortcapy' ),
										item.plugin
									) }
								</a>
							</Button>
						) }
					</div>
				) ) }
			</AlertDescription>
		</Alert>
	);
}
