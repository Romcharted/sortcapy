/*
 * The few block editor APIs the SortCapy panel uses (lot 20.4).
 *
 * @wordpress/plugins, @wordpress/editor and @wordpress/data are provided by
 * WordPress at run time (wp.plugins, wp.editor, wp.data: webpack externals of
 * @wordpress/scripts) and are not npm dependencies of SortCapy. These
 * declarations cover only what assets/src/editor/index.tsx calls; the E2E
 * test (tests/e2e/lot20-4-editor.spec.ts) checks them against the real editor.
 */

declare module '@wordpress/plugins' {
	import type { ComponentType, ReactElement } from 'react';

	export function registerPlugin(
		name: string,
		settings: { render: ComponentType; icon?: ReactElement | string }
	): unknown;
}

declare module '@wordpress/editor' {
	import type { ReactElement, ReactNode } from 'react';

	/** Selectors of the core/editor store used by the panel. */
	export interface EditorSelectors {
		getCurrentPostId: () => number | null;
		getEditedPostAttribute: ( attribute: string ) => unknown;
		getEditedPostContent: () => string;
	}

	/** Actions of the core/editor store used by the panel. */
	export interface EditorActions {
		editPost: ( edits: Record< string, unknown > ) => void;
	}

	export const store: { readonly name: 'core/editor' };

	export function PluginDocumentSettingPanel( props: {
		name: string;
		title: string;
		className?: string;
		icon?: ReactElement | string;
		children?: ReactNode;
	} ): ReactElement | null;
}

declare module '@wordpress/data' {
	export function useSelect< T >(
		mapSelect: ( select: ( store: unknown ) => unknown ) => T,
		deps?: unknown[]
	): T;

	export function useDispatch( store: unknown ): unknown;
}
