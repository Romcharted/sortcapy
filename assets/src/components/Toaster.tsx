/**
 * External dependencies
 */
import {
	createContext,
	useCallback,
	useContext,
	useMemo,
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
import {
	Toast,
	ToastClose,
	ToastDescription,
	ToastProvider,
	ToastTitle,
	ToastViewport,
} from '@/components/ui/toast';

/** How long a message stays; it waits while hovered or focused. */
export const TOAST_DURATION = 6000;

export interface ToastMessage {
	title: string;
	detail?: string;
}

const ToasterContext = createContext< ( message: ToastMessage ) => void >(
	() => undefined
);

/**
 * Short messages at the bottom of the screen: they confirm an action without
 * moving the page. A new message replaces the previous one. An error that
 * needs reading stays in the page, in an Alert.
 *
 * @param root0
 * @param root0.children
 */
export function Toaster( { children }: { children: ReactNode } ) {
	const nextId = useRef( 0 );
	const [ current, setCurrent ] = useState<
		( ToastMessage & { id: number } ) | null
	>( null );
	const show = useCallback( ( message: ToastMessage ) => {
		nextId.current += 1;
		setCurrent( { ...message, id: nextId.current } );
	}, [] );
	const label = useMemo( () => __( 'Notification', 'sortcapy' ), [] );

	return (
		<ToasterContext.Provider value={ show }>
			<ToastProvider duration={ TOAST_DURATION } label={ label }>
				{ children }
				{ current && (
					<Toast
						key={ current.id }
						data-testid="sortcapy-toast"
						onOpenChange={ ( open ) => {
							if ( ! open ) {
								setCurrent( null );
							}
						} }
					>
						<div className="sc:flex sc:min-w-0 sc:flex-col">
							<ToastTitle>{ current.title }</ToastTitle>
							{ current.detail && (
								<ToastDescription>
									{ current.detail }
								</ToastDescription>
							) }
						</div>
						<ToastClose />
					</Toast>
				) }
				<ToastViewport
					label={
						/* translators: {hotkey} is replaced by a keyboard shortcut, such as F8. Keep it as is. */
						__( 'Notifications ({hotkey})', 'sortcapy' )
					}
				/>
			</ToastProvider>
		</ToasterContext.Provider>
	);
}

/** Shows a short message at the bottom of the screen. */
export function useToast(): ( message: ToastMessage ) => void {
	return useContext( ToasterContext );
}
