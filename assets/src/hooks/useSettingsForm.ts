/**
 * External dependencies
 */
import {
	useEffect,
	useRef,
	useState,
	type Dispatch,
	type SetStateAction,
} from 'react';

/**
 * Internal dependencies
 */
import type { Settings } from '@/api/settings';
import { useLeaveWarning } from '@/hooks/useLeaveWarning';

/**
 * The form of one card of the Settings screen, filled from the settings and
 * again when they change. Each card saves on its own: what is typed in this
 * one stays when another card is saved.
 *
 * After its own save, a card fills its form from the answer itself. The
 * browser asks before the page is left with changes.
 *
 * @param settings  Settings from the server.
 * @param fill      Builds the form; receives the current one after the first time.
 * @param isChanged Whether a form differs from the settings it was filled from.
 */
export function useSettingsForm< Form >(
	settings: Settings,
	fill: ( settings: Settings, current?: Form ) => Form,
	isChanged: ( form: Form, settings: Settings ) => boolean
): [ Form, Dispatch< SetStateAction< Form > > ] {
	const [ form, setForm ] = useState< Form >( () => fill( settings ) );
	const filledFrom = useRef( settings );
	useLeaveWarning( isChanged( form, settings ) );

	useEffect( () => {
		const before = filledFrom.current;
		filledFrom.current = settings;
		setForm( ( current ) =>
			isChanged( current, before ) ? current : fill( settings, current )
		);
		// eslint-disable-next-line react-hooks/exhaustive-deps -- Pure functions of their arguments: only new settings fill the form again.
	}, [ settings ] );

	return [ form, setForm ];
}
