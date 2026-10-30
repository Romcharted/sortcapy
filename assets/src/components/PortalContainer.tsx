/**
 * External dependencies
 */
import { createContext, useContext, useState, type ReactNode } from 'react';

/**
 * Element that receives the portals of the shadcn/ui overlays (Dialog,
 * Popover, DropdownMenu, Select, Tooltip, Sheet…). It sits inside
 * #sortcapy-root, so the scoped styles still apply to portalled content and
 * nothing is appended to wp-admin's <body>.
 *
 * `undefined` means "no provider", `null` means "provider not mounted yet".
 */
const PortalContainerContext = createContext< HTMLElement | null | undefined >(
	undefined
);

export function PortalContainer( { children }: { children: ReactNode } ) {
	const [ container, setContainer ] = useState< HTMLDivElement | null >(
		null
	);

	return (
		<PortalContainerContext.Provider value={ container }>
			{ children }
			<div ref={ setContainer } data-sortcapy-portal="" />
		</PortalContainerContext.Provider>
	);
}

/**
 * Returns the portal container, or `null` until it is mounted.
 *
 * @throws {Error} When used outside <PortalContainer>: portals would otherwise land in
 *         document.body, outside the styles' scope.
 */
export function usePortalContainer(): HTMLElement | null {
	const container = useContext( PortalContainerContext );
	if ( container === undefined ) {
		throw new Error(
			'SortCapy overlays must be rendered inside <PortalContainer>.'
		);
	}
	return container;
}
