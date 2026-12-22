/**
 * External dependencies
 */
import {
	useCallback,
	useEffect,
	useRef,
	useState,
	type ReactNode,
} from 'react';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { Settings } from '@/api/settings';
import { LoadError, Loading, Page } from '@/components/Page';
import { useSettings } from '@/hooks/useSettings';
import { setUrlParams } from '@/lib/url';
import { ConnectionSection } from './settings/ConnectionSection';
import { DataSection } from './settings/DataSection';
import {
	SaveForm,
	SavingProvider,
	useChangedSections,
} from './settings/Saving';
import { SectionNav } from './settings/SectionNav';
import {
	requestedSection,
	SECTIONS,
	sectionName,
	type SectionId,
} from './settings/sections';
import { SystemSection } from './settings/SystemSection';
import { WeeklySummaryCard } from './settings/WeeklySummaryCard';

/**
 * SortCapy > Settings: four sections, one shown at a time and named in the
 * address, and one bar that saves them all.
 */
export function SettingsScreen() {
	return (
		<Page
			title={ __( 'Settings', 'sortcapy' ) }
			description={ __(
				'Who reads your content, what SortCapy sends you and what it keeps.',
				'sortcapy'
			) }
		>
			<SavingProvider>
				<Sections />
			</SavingProvider>
		</Page>
	);
}

function Sections() {
	const { state, reload, replace } = useSettings();
	const [ { section: first, field } ] = useState( requestedSection );
	const [ section, setSection ] = useState< SectionId >( first );
	// A section loads when it is first opened, then stays: what is typed in
	// it is still there after a look at another one.
	const [ opened, setOpened ] = useState< SectionId[] >( [ first ] );
	const changed = useChangedSections();
	const heading = useRef< HTMLHeadingElement >( null );

	const open = useCallback( ( id: SectionId ) => {
		setSection( id );
		setOpened( ( current ) =>
			current.includes( id ) ? current : [ ...current, id ]
		);
		setUrlParams( { section: id } );
	}, [] );

	const loaded = state.status !== 'loading';
	useEffect( () => {
		if ( loaded && field ) {
			document
				.getElementById( field )
				?.scrollIntoView( { block: 'center' } );
		}
	}, [ loaded, field ] );

	const focusHeading = useCallback(
		// After the dialog that asked, if any, has given the focus back.
		() => window.setTimeout( () => heading.current?.focus(), 50 ),
		[]
	);

	const withSettings = ( content: ( settings: Settings ) => ReactNode ) => {
		if ( state.status === 'loading' ) {
			return <Loading label={ __( 'Loading settings…', 'sortcapy' ) } />;
		}
		if ( state.status === 'error' ) {
			return (
				<LoadError
					title={ __(
						'The settings could not be loaded',
						'sortcapy'
					) }
					message={ state.message }
					onRetry={ reload }
				/>
			);
		}
		return content( state.settings );
	};

	const content: Record< SectionId, () => ReactNode > = {
		connection: () =>
			withSettings( ( settings ) => (
				<ConnectionSection
					settings={ settings }
					onSaved={ replace }
					field={ field }
				/>
			) ),
		email: () => <WeeklySummaryCard />,
		data: () =>
			withSettings( ( settings ) => (
				<DataSection settings={ settings } onSaved={ replace } />
			) ),
		system: () => (
			<SystemSection
				settings={ state.status === 'success' ? state.settings : null }
				onSaved={ replace }
			/>
		),
	};

	return (
		<SaveForm section={ section } onOpen={ open } onDone={ focusHeading }>
			<div className="sc:grid sc:items-start sc:gap-6 sc:lg:grid-cols-[13rem_minmax(0,1fr)]">
				<SectionNav
					current={ section }
					changed={ changed }
					onOpen={ open }
				/>
				<div className="sc:min-w-0">
					{ SECTIONS.filter( ( id ) => opened.includes( id ) ).map(
						( id ) => (
							<section
								key={ id }
								hidden={ id !== section }
								aria-labelledby={ `sortcapy-section-${ id }` }
							>
								<div className="sc:flex sc:flex-col sc:gap-4">
									<h2
										id={ `sortcapy-section-${ id }` }
										ref={
											id === section ? heading : undefined
										}
										tabIndex={ -1 }
										className="sc:m-0 sc:text-lg sc:font-semibold sc:outline-none"
									>
										{ sectionName( id ) }
									</h2>
									{ content[ id ]() }
								</div>
							</section>
						)
					) }
				</div>
			</div>
		</SaveForm>
	);
}
