/**
 * The SortCapy panel of the block editor (lot 20.4).
 *
 * Loaded by src/Admin/EditorAssets.php in the block editor of the post type
 * the posts Source files, only. This file is the thin glue to the editor's
 * stores; the panel itself (SuggestPanel) is a plain component, tested by
 * Vitest. Its styles are scoped to #sortcapy-root (editor.css), the element
 * the panel renders, so they cannot reach the editor.
 */

/**
 * External dependencies
 */
import { useCallback } from 'react';
import { Tags } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { useDispatch, useSelect } from '@wordpress/data';
import {
	PluginDocumentSettingPanel,
	store as editorStore,
	type EditorActions,
	type EditorSelectors,
} from '@wordpress/editor';
import { __ } from '@wordpress/i18n';
import { registerPlugin } from '@wordpress/plugins';

/**
 * Internal dependencies
 */
import { suggestTerms, type Suggestion } from '@/api/editor';
import { readConfig } from './draft';
import { SuggestPanel } from './SuggestPanel';
import './editor.css';

declare global {
	interface Window {
		sortcapyEditor?: unknown;
	}
}

const config = readConfig( window.sortcapyEditor );

/**
 * Term IDs of an attribute of the edited post.
 *
 * @param value Attribute value.
 */
function ids( value: unknown ): number[] {
	return Array.isArray( value )
		? value.filter( ( id ): id is number => typeof id === 'number' )
		: [];
}

/**
 * Reads what the editor shows and wires the panel to the editor's store.
 */
function EditorPanel() {
	const edited = useSelect( ( select ) => {
		const editor = select( editorStore ) as EditorSelectors;
		const values: Record< string, unknown > = {
			postId: editor.getCurrentPostId() ?? 0,
			title: editor.getEditedPostAttribute( 'title' ),
			excerpt: editor.getEditedPostAttribute( 'excerpt' ),
			content: editor.getEditedPostContent(),
			featuredMedia: editor.getEditedPostAttribute( 'featured_media' ),
		};
		// One entry per taxonomy, each the store's own array: useSelect
		// compares the result shallowly.
		for ( const taxonomy of config.taxonomies ) {
			values[ `terms:${ taxonomy.restBase }` ] =
				editor.getEditedPostAttribute( taxonomy.restBase );
		}
		return values;
	}, [] );
	const { editPost } = useDispatch( editorStore ) as EditorActions;

	const text = ( value: unknown ) =>
		typeof value === 'string' ? value : '';
	const draft = {
		title: text( edited.title ),
		excerpt: text( edited.excerpt ),
		content: text( edited.content ),
		featuredMedia:
			typeof edited.featuredMedia === 'number' ? edited.featuredMedia : 0,
	};
	const termsOf = ( restBase: string ) =>
		ids( edited[ `terms:${ restBase }` ] );

	const request = useCallback(
		( signal: AbortSignal ) =>
			suggestTerms(
				{
					post_id:
						typeof edited.postId === 'number' ? edited.postId : 0,
					title: draft.title,
					excerpt: draft.excerpt,
					content: draft.content,
					terms: config.taxonomies.flatMap( ( taxonomy ) =>
						termsOf( taxonomy.restBase )
					),
					featured_media: draft.featuredMedia,
				},
				signal
			),
		// eslint-disable-next-line react-hooks/exhaustive-deps -- `edited` holds everything the request reads.
		[ edited ]
	);

	const isChecked = ( suggestion: Suggestion ) =>
		termsOf( suggestion.rest_base ).includes( suggestion.term_id );

	const onToggle = ( suggestion: Suggestion, add: boolean ) => {
		const current = termsOf( suggestion.rest_base );
		editPost( {
			[ suggestion.rest_base ]: add
				? [ ...current, suggestion.term_id ]
				: current.filter( ( id ) => id !== suggestion.term_id ),
		} );
	};

	return (
		<PluginDocumentSettingPanel
			name="sortcapy-suggest"
			title={ __( 'SortCapy suggestions', 'sortcapy' ) }
			className="sortcapy-editor-panel"
		>
			<div id="sortcapy-root" className="sortcapy-editor">
				<SuggestPanel
					config={ config }
					draft={ draft }
					isChecked={ isChecked }
					onToggle={ onToggle }
					request={ request }
				/>
			</div>
		</PluginDocumentSettingPanel>
	);
}

if ( config.status !== 'off' ) {
	registerPlugin( 'sortcapy', {
		render: EditorPanel,
		icon: <Tags aria-hidden="true" />,
	} );
}
